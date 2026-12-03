<?php

namespace Tests\Feature;

use App\Enums\Identity;
use App\Enums\TodoStatus;
use App\Enums\TodoType;
use App\Models\DutyLog;
use App\Models\Schedule;
use App\Models\Shift;
use App\Models\Todo;
use App\Models\TodoAssignee;
use App\Models\User;
use App\Services\HandoverService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 值班日志接力交接（需求 §3.2.2）：
 *  - 首次交接派给日志当天值班人（值班班次 22:00–08:00 跨夜，排班日期为开始日）
 *  - 值班人自己填写的日志不能派给自己，顺延到次日值班人（下一班）
 *  - 接收人可继续交接（循环转交），旧待办软删、首次时间不重置
 *  - 三级兜底：无值班排班 → 有 dutylog 权限的主管/管理员 → 全部管理员
 *  - 详情接口时间线 / 5 天超时提醒幂等
 */
class DutyLogHandoverTest extends TestCase
{
    use RefreshDatabase;

    private function makeLog(User $creator, string $date): DutyLog
    {
        return DutyLog::create([
            'log_date' => $date,
            'category' => 'reception',
            'creator_id' => $creator->id,
            'status' => 'pending',
            'detail' => ['visitor' => '测试来访', 'consult_type' => '电话接听',
                'matter_type' => '咨询类', 'matter' => '测试内容', 'need_transfer' => false, 'done' => false],
        ]);
    }

    /** 给某天安排值班人（班次类型=值班）；值班班次全局复用一个，避免 name 唯一约束冲突 */
    private function dutyOn(User $user, string $date): void
    {
        $shift = Shift::withTrashed()->where('type', 'duty')->first();
        if (! $shift) {
            $shift = Shift::factory()->duty()->create();
        }
        Schedule::factory()->create(['user_id' => $user->id, 'date' => $date, 'shift_id' => $shift->id]);
    }

    /** 首次交接：派给日志当天值班人（当晚 22:00 接班） */
    public function test_first_handover_assigns_same_day_duty_user(): void
    {
        $creator = $this->grantMenus(User::factory()->create(['username' => '创建人']), 'dutylog');
        $dutyUser = User::factory()->create(['username' => '当日值班']);
        $today = now()->toDateString();
        $this->dutyOn($dutyUser, $today);
        $log = $this->makeLog($creator, $today);

        $res = $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover");
        $res->assertOk()->assertJsonPath('code', 0);

        $log->refresh();
        $this->assertTrue($log->handoff_done);
        $this->assertSame('pending', $log->status); // 交接 ≠ 完成

        $todo = Todo::where('type', TodoType::HANDOVER)->where('source_id', $log->id)->first();
        $this->assertNotNull($todo);
        $this->assertNotNull($todo->first_handover_at);
        $this->assertTrue($todo->assignees->contains('user_id', $dutyUser->id));
        $this->assertFalse($todo->assignees->contains('user_id', $creator->id));
    }

    /** 值班人自己填写的日志：不能派给自己，顺延到次日值班人（下一班） */
    public function test_duty_user_filling_log_hands_over_to_next_day(): void
    {
        $dutyUser = $this->grantMenus(User::factory()->create(['username' => '当晚值班']), 'dutylog');
        $nextDuty = User::factory()->create(['username' => '次日值班']);
        $today = now()->toDateString();
        $this->dutyOn($dutyUser, $today);
        $this->dutyOn($nextDuty, now()->addDay()->toDateString());
        $log = $this->makeLog($dutyUser, $today);

        $res = $this->actingAs($dutyUser)->postJson("/api/duty-logs/{$log->id}/handover");
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertStringContainsString('次日值班人员', $res->json('message'));

        $todo = Todo::where('type', TodoType::HANDOVER)->where('source_id', $log->id)->first();
        $this->assertTrue($todo->assignees->contains('user_id', $nextDuty->id));
        $this->assertFalse($todo->assignees->contains('user_id', $dutyUser->id));
    }

    /** 当天多人值班：填写人本身也是值班人时，不派给同班其他人，直接顺延下一班 */
    public function test_duty_user_filling_log_skips_same_shift_teammates(): void
    {
        $creator = $this->grantMenus(User::factory()->create(['username' => '值班甲']), 'dutylog');
        $teammate = User::factory()->create(['username' => '值班乙']);
        $nextDuty = User::factory()->create(['username' => '次日值班']);
        $today = now()->toDateString();
        $this->dutyOn($creator, $today);
        $this->dutyOn($teammate, $today);
        $this->dutyOn($nextDuty, now()->addDay()->toDateString());
        $log = $this->makeLog($creator, $today);

        $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover")->assertOk();

        $todo = Todo::where('type', TodoType::HANDOVER)->where('source_id', $log->id)->first();
        $this->assertTrue($todo->assignees->contains('user_id', $nextDuty->id));
        $this->assertFalse($todo->assignees->contains('user_id', $teammate->id), '同班其他人不应接收');
        $this->assertFalse($todo->assignees->contains('user_id', $creator->id));
    }

    /**
     * 22:00–24:00 提交：日志日 = 当天，顺延到次日值班人。
     */
    public function test_handover_before_midnight_goes_to_next_day(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-12-02 23:30:00');
        try {
            $duty = $this->grantMenus(User::factory()->create(['username' => '当日值班甲']), 'dutylog');
            $teammate = User::factory()->create(['username' => '当日值班乙']);
            $nextDuty = User::factory()->create(['username' => '次日值班']);
            $dayAfter = User::factory()->create(['username' => '后天值班']);
            $this->dutyOn($duty, '2026-12-02');
            $this->dutyOn($teammate, '2026-12-02');
            $this->dutyOn($nextDuty, '2026-12-03');
            $this->dutyOn($dayAfter, '2026-12-04');
            $log = $this->makeLog($duty, '2026-12-02');

            $this->actingAs($duty)->postJson("/api/duty-logs/{$log->id}/handover")->assertOk();

            $todo = Todo::where('type', TodoType::HANDOVER)->where('source_id', $log->id)->first();
            $this->assertTrue($todo->assignees->contains('user_id', $nextDuty->id), '应派次日值班人');
            $this->assertFalse($todo->assignees->contains('user_id', $teammate->id));
            $this->assertFalse($todo->assignees->contains('user_id', $dayAfter->id));
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    /**
     * 00:00–08:00 提交：已经跨天，但填写人仍在昨晚班内，
     * 「下一班」是系统当日值班人，不能算成明天。
     * 前端凌晨新建日志默认日期是当天，这里刻意传当天日期验证后端会自动回退到昨日班次。
     */
    public function test_handover_after_midnight_goes_to_current_day_not_tomorrow(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-12-03 01:20:00');
        try {
            $duty = $this->grantMenus(User::factory()->create(['username' => '昨晚值班']), 'dutylog');
            $todayDuty = User::factory()->create(['username' => '今日值班']);
            $tomorrowDuty = User::factory()->create(['username' => '明日值班']);
            $this->dutyOn($duty, '2026-12-02');
            $this->dutyOn($todayDuty, '2026-12-03');
            $this->dutyOn($tomorrowDuty, '2026-12-04');
            $log = $this->makeLog($duty, '2026-12-03'); // 前端凌晨默认记成当天

            $this->actingAs($duty)->postJson("/api/duty-logs/{$log->id}/handover")->assertOk();

            $todo = Todo::where('type', TodoType::HANDOVER)->where('source_id', $log->id)->first();
            $this->assertTrue($todo->assignees->contains('user_id', $todayDuty->id), '跨天后应派当日值班人');
            $this->assertFalse($todo->assignees->contains('user_id', $tomorrowDuty->id), '不应跳到明日');
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    /** 非值班人代填：派该班当班人员，不触发「顺延下一班」 */
    public function test_non_duty_creator_hands_over_to_same_day_duty_user(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-12-02 15:00:00');
        try {
            $admin = $this->grantMenus(
                User::factory()->create(['username' => '代填管理员', 'identity' => Identity::Admin]),
                'dutylog'
            );
            $duty = User::factory()->create(['username' => '当日值班']);
            $this->dutyOn($duty, '2026-12-02');
            $log = $this->makeLog($admin, '2026-12-02');

            $this->actingAs($admin)->postJson("/api/duty-logs/{$log->id}/handover")->assertOk();

            $todo = Todo::where('type', TodoType::HANDOVER)->where('source_id', $log->id)->first();
            $this->assertTrue($todo->assignees->contains('user_id', $duty->id));
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    /** 补填历史日志：下一班已过，按今天在岗的值班人派单 */
    public function test_backfill_old_log_goes_to_today_duty_user(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-12-05 10:00:00');
        try {
            $duty = $this->grantMenus(User::factory()->create(['username' => '旧日志值班']), 'dutylog');
            $todayDuty = User::factory()->create(['username' => '今日在岗']);
            $this->dutyOn($duty, '2026-12-02');
            $this->dutyOn($todayDuty, '2026-12-05');
            $log = $this->makeLog($duty, '2026-12-02');

            $this->actingAs($duty)->postJson("/api/duty-logs/{$log->id}/handover")->assertOk();

            $todo = Todo::where('type', TodoType::HANDOVER)->where('source_id', $log->id)->first();
            $this->assertTrue($todo->assignees->contains('user_id', $todayDuty->id), '补填应派今天在岗的人');
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    /** 接收人继续交接：旧待办软删、新建待办、首次时间不变、日志仍未完成 */
    public function test_receiver_can_continue_handover_without_reset_first_time(): void
    {
        $creator = $this->grantMenus(User::factory()->create(['username' => '创建人']), 'dutylog');
        $receiver = $this->grantMenus(User::factory()->create(['username' => '接收人']), 'dutylog');
        $nextDuty = User::factory()->create(['username' => '再下一天']);
        $today = now()->toDateString();
        $this->dutyOn($receiver, $today); // 首次交接派给当天值班的接收人
        $log = $this->makeLog($creator, $today);

        $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover")->assertOk();
        $firstTodo = Todo::where('type', TodoType::HANDOVER)->where('source_id', $log->id)->first();
        $firstAt = $firstTodo->first_handover_at->copy();

        // 模拟到了第二天：第二天另有人值班，接收人继续交接
        \Illuminate\Support\Carbon::setTestNow(now()->addDay());
        try {
            $this->dutyOn($nextDuty, now()->toDateString());
            $res = $this->actingAs($receiver)->postJson("/api/duty-logs/{$log->id}/continue-handover");
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
        $res->assertOk()->assertJsonPath('code', 0);

        // 旧待办被软删，未标记完成（否则会把日志置 done）
        $this->assertSoftDeleted('todos', ['id' => $firstTodo->id]);
        $this->assertNull(Todo::find($firstTodo->id));
        $log->refresh();
        $this->assertSame('pending', $log->status);

        // 新待办派给再下一天，首次时间继承
        $newTodo = Todo::where('type', TodoType::HANDOVER)->where('source_id', $log->id)->latest('id')->first();
        $this->assertNotNull($newTodo);
        $this->assertNotSame($firstTodo->id, $newTodo->id);
        $this->assertTrue($newTodo->assignees->contains('user_id', $nextDuty->id));
        $this->assertTrue($firstAt->equalTo($newTodo->first_handover_at));
    }

    /** 凌晨提交的跨夜日志：交接权限按「所属班次日」判定，同班同事可操作，次日值班人不可 */
    public function test_after_midnight_log_permission_uses_shift_date(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-12-03 01:30:00');
        try {
            $dutyA = $this->grantMenus(User::factory()->create(['username' => '昨晚值班甲']), 'dutylog');
            $dutyB = $this->grantMenus(User::factory()->create(['username' => '昨晚值班乙']), 'dutylog');
            $todayDuty = $this->grantMenus(User::factory()->create(['username' => '今日值班丙']), 'dutylog');
            $this->dutyOn($dutyA, '2026-12-02');
            $this->dutyOn($dutyB, '2026-12-02');
            $this->dutyOn($todayDuty, '2026-12-03');
            $log = $this->makeLog($dutyA, '2026-12-03'); // 凌晨提交，日期记当天

            $sameShift = $this->actingAs($dutyB)->getJson("/api/duty-logs/{$log->id}/detail");
            $sameShift->assertOk()->assertJsonPath('code', 0);
            $this->assertTrue($sameShift->json('data.can_handover'), '同班同事应可交接');

            $nextShift = $this->actingAs($todayDuty)->getJson("/api/duty-logs/{$log->id}/detail");
            $this->assertFalse($nextShift->json('data.can_handover'), '次日值班人不属于该班次');
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    /** 接力：接收人当天还有同班同事时，仍顺延下一班，不转给同班 */
    public function test_continue_handover_skips_same_shift_teammates(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-12-02 22:30:00');
        try {
            $creator = $this->grantMenus(User::factory()->create(['username' => '白班创建人']), 'dutylog');
            $receiver = $this->grantMenus(User::factory()->create(['username' => '值班甲']), 'dutylog');
            $teammate = User::factory()->create(['username' => '值班乙']);
            $nextDuty = User::factory()->create(['username' => '次日值班']);
            $this->dutyOn($receiver, '2026-12-02');
            $this->dutyOn($teammate, '2026-12-02');
            $this->dutyOn($nextDuty, '2026-12-03');
            $log = $this->makeLog($creator, '2026-12-02');

            $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover")->assertOk();

            \Illuminate\Support\Carbon::setTestNow('2026-12-02 23:30:00');
            $res = $this->actingAs($receiver)->postJson("/api/duty-logs/{$log->id}/continue-handover");
            $res->assertOk()->assertJsonPath('code', 0);

            $newTodo = Todo::where('type', TodoType::HANDOVER)->where('source_id', $log->id)->latest('id')->first();
            $this->assertTrue($newTodo->assignees->contains('user_id', $nextDuty->id));
            $this->assertFalse($newTodo->assignees->contains('user_id', $teammate->id), '接力不应转给同班同事');
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    /** 接力跨天：凌晨仍在昨晚班内，顺延到今日值班人而不是明日 */
    public function test_continue_handover_after_midnight_goes_to_current_day(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-12-02 22:30:00');
        try {
            $creator = $this->grantMenus(User::factory()->create(['username' => '白班创建人']), 'dutylog');
            $receiver = $this->grantMenus(User::factory()->create(['username' => '昨晚值班']), 'dutylog');
            $todayDuty = User::factory()->create(['username' => '今日值班']);
            $tomorrowDuty = User::factory()->create(['username' => '明日值班']);
            $this->dutyOn($receiver, '2026-12-02');
            $this->dutyOn($todayDuty, '2026-12-03');
            $this->dutyOn($tomorrowDuty, '2026-12-04');
            $log = $this->makeLog($creator, '2026-12-02');

            $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover")->assertOk();

            \Illuminate\Support\Carbon::setTestNow('2026-12-03 01:10:00');
            $this->actingAs($receiver)->postJson("/api/duty-logs/{$log->id}/continue-handover")
                ->assertOk()->assertJsonPath('code', 0);

            $newTodo = Todo::where('type', TodoType::HANDOVER)->where('source_id', $log->id)->latest('id')->first();
            $this->assertTrue($newTodo->assignees->contains('user_id', $todayDuty->id), '跨天接力应转今日值班');
            $this->assertFalse($newTodo->assignees->contains('user_id', $tomorrowDuty->id));
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    /** 非接收人不能继续交接 */
    public function test_non_receiver_cannot_continue_handover(): void
    {
        $creator = $this->grantMenus(User::factory()->create(['username' => '创建人']), 'dutylog');
        $receiver = $this->grantMenus(User::factory()->create(['username' => '接收人']), 'dutylog');
        $outsider = $this->grantMenus(User::factory()->create(['username' => '无关人']), 'dutylog');
        $this->dutyOn($receiver, now()->toDateString());
        $log = $this->makeLog($creator, now()->toDateString());

        $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover")->assertOk();
        $this->actingAs($outsider)->postJson("/api/duty-logs/{$log->id}/continue-handover")
            ->assertOk()->assertJsonPath('code', 1002);
    }

    /** 兜底②：次日无人 → 有 dutylog 权限的主管/管理员 */
    public function test_fallback_to_permitted_manager_when_no_duty(): void
    {
        $creator = $this->grantMenus(User::factory()->create(['username' => '创建人']), 'dutylog');
        $manager = $this->grantMenus(
            User::factory()->create(['username' => '有权限主管', 'identity' => Identity::Supervisor]),
            'dutylog'
        );
        // 另一个管理员没勾 dutylog，不应进入②级
        User::factory()->create(['username' => '无权限管理员', 'identity' => Identity::Admin]);
        $log = $this->makeLog($creator, now()->toDateString());

        $res = $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover");
        $res->assertOk();
        $this->assertStringContainsString('无值班人员，转交值班日志主管', $res->json('message'));

        $todo = Todo::where('type', TodoType::HANDOVER)->where('source_id', $log->id)->first();
        $this->assertStringContainsString('（无值班人员）', $todo->title, '待办标题应标注兜底');
        $this->assertTrue($todo->assignees->contains('user_id', $manager->id));
        $this->assertFalse($todo->assignees->contains('username', '无权限管理员'));
    }

    /** 兜底③：次日无人且没有有权限的主管/管理员 → 全部管理员 */
    public function test_fallback_to_all_admins_when_no_permitted_manager(): void
    {
        $creator = $this->grantMenus(User::factory()->create(['username' => '创建人']), 'dutylog');
        $admin = User::factory()->create(['username' => '普通管理员', 'identity' => Identity::Admin]);
        $log = $this->makeLog($creator, now()->toDateString());

        $res = $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover");
        $res->assertOk();
        $this->assertStringContainsString('无值班人员且无值班日志主管，转交系统管理员', $res->json('message'));

        $todo = Todo::where('type', TodoType::HANDOVER)->where('source_id', $log->id)->first();
        $this->assertStringContainsString('（无值班人员）', $todo->title);
        $this->assertTrue($todo->assignees->contains('user_id', $admin->id));
    }

    /** 详情接口：返回交接时间线、首次时间、超时标记、动作权限 */
    public function test_detail_returns_timeline_and_actions(): void
    {
        $creator = $this->grantMenus(User::factory()->create(['username' => '创建人']), 'dutylog');
        $receiver = $this->grantMenus(User::factory()->create(['username' => '接收人']), 'dutylog');
        $this->dutyOn($receiver, now()->toDateString());
        $log = $this->makeLog($creator, now()->toDateString());

        $res = $this->actingAs($receiver)->getJson("/api/duty-logs/{$log->id}/detail");
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertArrayHasKey('timeline', $res->json('data'));
        $this->assertArrayHasKey('can_continue', $res->json('data'));
        $this->assertArrayHasKey('first_handover_at', $res->json('data'));
    }

    /** 详情返回处理时限（5 天 + 截止时间），交接待办正文也写明时限 */
    public function test_detail_exposes_overdue_deadline_and_todo_mentions_limit(): void
    {
        $creator = $this->grantMenus(User::factory()->create(['username' => '创建人']), 'dutylog');
        $receiver = $this->grantMenus(User::factory()->create(['username' => '接收人']), 'dutylog');
        $this->dutyOn($receiver, now()->toDateString());
        $log = $this->makeLog($creator, now()->toDateString());

        $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover")->assertOk();

        $todo = Todo::where('type', TodoType::HANDOVER)->where('source_id', $log->id)->first();
        $this->assertStringContainsString('处理时限：5 天', $todo->content);

        $res = $this->actingAs($receiver)->getJson("/api/duty-logs/{$log->id}/detail");
        $res->assertOk();
        $this->assertSame(HandoverService::OVERDUE_DAYS, $res->json('data.overdue_days'));
        $this->assertFalse($res->json('data.is_overdue'));

        $first = \Carbon\Carbon::parse($res->json('data.first_handover_at'));
        $this->assertSame(
            $first->copy()->addDays(HandoverService::OVERDUE_DAYS)->format('Y-m-d H:i'),
            $res->json('data.overdue_deadline')
        );
    }

    /** 历史待办正文没有派单依据时：详情按接收人身份补「无值班人员」说明 */
    public function test_detail_infers_reason_for_legacy_todo(): void
    {
        $creator = $this->grantMenus(User::factory()->create(['username' => '创建人']), 'dutylog');
        $manager = $this->grantMenus(
            User::factory()->create(['username' => '值班主管', 'identity' => Identity::Supervisor]),
            'dutylog'
        );
        $log = $this->makeLog($creator, now()->toDateString());

        $todo = Todo::create([
            'type' => TodoType::HANDOVER,
            'title' => '值班日志交接',
            'content' => "日志编号：#{$log->id}\n创建人：创建人",
            'status' => TodoStatus::PENDING,
            'source_type' => DutyLog::class,
            'source_id' => $log->id,
            'created_by' => $creator->id,
        ]);
        TodoAssignee::create(['todo_id' => $todo->id, 'user_id' => $manager->id]);
        $log->update(['handoff_done' => true]);

        $res = $this->actingAs($creator)->getJson("/api/duty-logs/{$log->id}/detail");
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertStringContainsString('无值班人员', $res->json('data.timeline.0.note'));
    }

    /** 超时提醒：首次交接满 5 天未完成 → 生成一次，重复检查幂等 */
    public function test_overdue_reminder_generated_once(): void
    {
        $creator = $this->grantMenus(User::factory()->create(['username' => '创建人']), 'dutylog');
        // 管理员需勾 dutylog 才能进②级兜底
        $admin = $this->grantMenus($this->adminUser(), 'dutylog');
        $log = $this->makeLog($creator, now()->subDays(10)->toDateString());

        // 造一条 6 天前的首次交接待办（未完成），日志已交接
        $todo = Todo::create([
            'type' => TodoType::HANDOVER,
            'title' => '交接',
            'content' => '交接',
            'status' => TodoStatus::PENDING,
            'source_type' => DutyLog::class,
            'source_id' => $log->id,
            'created_by' => $creator->id,
            'first_handover_at' => now()->subDays(6),
            'created_at' => now()->subDays(6),
        ]);
        TodoAssignee::create(['todo_id' => $todo->id, 'user_id' => $admin->id]);
        $log->update(['handoff_done' => true]);

        $service = app(HandoverService::class);
        $this->assertSame(1, $service->runOverdueCheck());
        $this->assertSame(0, $service->runOverdueCheck()); // 幂等

        $reminder = Todo::where('type', TodoType::HANDOVER_OVERDUE)
            ->where('source_id', $log->id)->first();
        $this->assertNotNull($reminder);
        $this->assertTrue($reminder->assignees->contains('user_id', $admin->id));
        // 文案要说清：超时多少天、时限与截止、当前卡在谁手里
        $this->assertStringContainsString('超时 6 天未完成（时限 5 天）', $reminder->title);
        $this->assertStringContainsString('处理时限：5 天', $reminder->content);
        $this->assertStringContainsString('应于', $reminder->content);
        $this->assertStringContainsString('当前接收人：'.$admin->username, $reminder->content);
        $this->assertStringContainsString('仅通知一次', $reminder->content);
    }

    /** 多次接力后超时提醒应点名「最新一棒」接收人，而不是已被软删的第一棒 */
    public function test_overdue_reminder_points_to_latest_receiver_after_rehandover(): void
    {
        $creator = $this->grantMenus(User::factory()->create(['username' => '创建人']), 'dutylog');
        $this->grantMenus($this->adminUser(), 'dutylog'); // 兜底管理员
        $first = $this->grantMenus(User::factory()->create(['username' => '第一棒']), 'dutylog');
        $latest = User::factory()->create(['username' => '最新一棒']);

        // 6 天前首次交接给第一棒（用真实接口走 handover，确保 first_handover_at 是 6 天前）
        \Illuminate\Support\Carbon::setTestNow(now()->subDays(6));
        try {
            $today = now()->toDateString();
            $this->dutyOn($first, $today);
            $log = $this->makeLog($creator, $today);
            $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover")->assertOk();
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }

        // 今天第一棒接力给最新一棒（旧待办软删，新待办继承首次时间）
        $today = now()->toDateString();
        $this->dutyOn($latest, $today);
        $this->actingAs($first)->postJson("/api/duty-logs/{$log->id}/continue-handover")
            ->assertOk()->assertJsonPath('code', 0);

        // 触发超时检查：首次时间仍是 6 天前 → 生成提醒
        $this->assertSame(1, app(HandoverService::class)->runOverdueCheck());

        $reminder = Todo::where('type', TodoType::HANDOVER_OVERDUE)
            ->where('source_id', $log->id)->firstOrFail();
        // 点名的是最新一棒，且不含第一棒
        $this->assertStringContainsString('当前接收人：最新一棒', $reminder->content);
        $this->assertStringNotContainsString('当前接收人：第一棒', $reminder->content);
    }

    /** 值班日志 dashboard：今日 + 交接过来的（跨天），工作人员也看得到别人交接给自己的 */
    public function test_dashboard_includes_incoming_handover_logs(): void
    {
        $creator = $this->grantMenus(User::factory()->create(['username' => '创建人']), 'dutylog');
        $receiver = $this->grantMenus(
            User::factory()->create(['username' => '接收人', 'identity' => Identity::Staff]),
            'dutylog'
        );
        $oldLog = $this->makeLog($creator, now()->subDay()->toDateString()); // 昨天的日志

        // 造一条派给接收人的未完成交接待办
        $todo = Todo::create([
            'type' => TodoType::HANDOVER,
            'title' => '交接', 'content' => '交接',
            'status' => TodoStatus::PENDING,
            'source_type' => DutyLog::class, 'source_id' => $oldLog->id,
            'created_by' => $creator->id,
        ]);
        TodoAssignee::create(['todo_id' => $todo->id, 'user_id' => $receiver->id]);

        $res = $this->actingAs($receiver)->getJson('/api/duty-logs?view=dashboard');
        $res->assertOk()->assertJsonPath('data.total', 1);
        $this->assertSame($oldLog->id, $res->json('data.list.0.id'));
    }

    /** 列表返回 can_continue：接收人能在列表直接点「交接」，不再只是灰按钮 */
    public function test_dashboard_list_exposes_can_continue_for_receiver(): void
    {
        $creator = $this->grantMenus(User::factory()->create(['username' => '创建人']), 'dutylog');
        $receiver = $this->grantMenus(
            User::factory()->create(['username' => '接收人', 'identity' => Identity::Staff]),
            'dutylog'
        );
        $oldLog = $this->makeLog($creator, now()->subDay()->toDateString());
        $oldLog->update(['handoff_done' => true]);

        $todo = Todo::create([
            'type' => TodoType::HANDOVER,
            'title' => '交接', 'content' => '交接',
            'status' => TodoStatus::PENDING,
            'source_type' => DutyLog::class, 'source_id' => $oldLog->id,
            'created_by' => $creator->id,
        ]);
        TodoAssignee::create(['todo_id' => $todo->id, 'user_id' => $receiver->id]);

        $res = $this->actingAs($receiver)->getJson('/api/duty-logs?view=dashboard');
        $res->assertOk()
            ->assertJsonPath('data.list.0.can_continue', true);
    }

    /** 主管/管理员看全部数据（含昨天的交接日志）；无关工作人员仍只看今日+交接给自己 */
    public function test_dashboard_pending_handovers_visible_to_managers_only(): void
    {
        $creator = $this->grantMenus(User::factory()->create(['username' => '创建人']), 'dutylog');
        $receiver = $this->grantMenus(
            User::factory()->create(['username' => '接收人', 'identity' => Identity::Staff]),
            'dutylog'
        );
        $other = $this->grantMenus(
            User::factory()->create(['username' => '无关员工', 'identity' => Identity::Staff]),
            'dutylog'
        );
        $oldLog = $this->makeLog($creator, now()->subDay()->toDateString());
        $oldLog->update(['handoff_done' => true]);

        $todo = Todo::create([
            'type' => TodoType::HANDOVER,
            'title' => '交接', 'content' => '交接',
            'status' => TodoStatus::PENDING,
            'source_type' => DutyLog::class, 'source_id' => $oldLog->id,
            'created_by' => $creator->id,
        ]);
        TodoAssignee::create(['todo_id' => $todo->id, 'user_id' => $receiver->id]);

        // 无关员工：看不到他人在办的交接
        $this->actingAs($other)->getJson('/api/duty-logs?view=dashboard')
            ->assertOk()->assertJsonPath('data.total', 0);

        // 主管、管理员：看全部活跃交接（昨天的未完成交接也看得到），但非接收人不能交接
        foreach ([Identity::Supervisor, Identity::Admin] as $identity) {
            $manager = $this->grantMenus(User::factory()->create(['identity' => $identity]), 'dutylog');
            $this->actingAs($manager)->getJson('/api/duty-logs?view=dashboard')
                ->assertOk()
                ->assertJsonPath('data.total', 1)
                ->assertJsonPath('data.list.0.can_continue', false);
        }
    }
}
