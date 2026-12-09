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
 * 值班日志接力交接（2026-12-09 口径）：
 *  - 按点交接的人当天班次决定接收人：早班→当天晚班、晚班→次日早班（首次与继续同一逻辑）
 *  - 接收人可继续交接（循环转交），旧待办软删、首次时间不重置
 *  - 目标班次无人 → 有 dutylog 权限的主管/管理员 → 全部管理员（兜底）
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

    /** 给某天安排排班（班次名含「早」/「晚」决定交接方向）；班次按名称全局复用，避免 name 唯一约束冲突 */
    private function scheduleOn(User $user, string $date, string $shiftName = '早班'): void
    {
        $shift = Shift::withTrashed()->where('name', $shiftName)->first();
        if (! $shift) {
            $in = str_contains($shiftName, '晚') ? '18:00:00' : '08:00:00';
            $out = str_contains($shiftName, '晚') ? '22:00:00' : '17:00:00';
            $shift = Shift::factory()->create([
                'name' => $shiftName,
                'check_in_time' => $in,
                'check_out_time' => $out,
            ]);
        }
        Schedule::factory()->create(['user_id' => $user->id, 'date' => $date, 'shift_id' => $shift->id]);
    }

    /** 接收人继续交接：旧待办软删、新建待办、首次时间不变、日志仍未完成、新待办派次日排班人 */
    public function test_receiver_can_continue_handover_without_reset_first_time(): void
    {
        $creator = $this->grantMenus(User::factory()->create(['username' => '创建人']), 'dutylog');
        $receiver = $this->grantMenus(User::factory()->create(['username' => '接收人']), 'dutylog');
        $nextReceiver = User::factory()->create(['username' => '再下一棒']);
        $today = now()->toDateString();

        // 创建人当天早班 → 派给当天晚班的接收人
        $this->scheduleOn($creator, $today, '早班');
        $this->scheduleOn($receiver, $today, '晚班');
        $log = $this->makeLog($creator, $today);

        $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover")->assertOk();
        $firstTodo = Todo::where('type', TodoType::HANDOVER)->where('source_id', $log->id)->first();
        $firstAt = $firstTodo->first_handover_at->copy();

        // 接收人接力（模拟到了明天）：他当天晚班 → 派给次日早班的人
        \Illuminate\Support\Carbon::setTestNow(now()->addDay());
        try {
            $this->scheduleOn($receiver, now()->toDateString(), '晚班');
            $this->scheduleOn($nextReceiver, now()->addDay()->toDateString(), '早班');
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

        // 新待办派给次日早班的人（接力发生在明天），首次时间继承
        $newTodo = Todo::where('type', TodoType::HANDOVER)->where('source_id', $log->id)->latest('id')->first();
        $this->assertNotNull($newTodo);
        $this->assertNotSame($firstTodo->id, $newTodo->id);
        $this->assertTrue($newTodo->assignees->contains('user_id', $nextReceiver->id));
        $this->assertTrue($firstAt->equalTo($newTodo->first_handover_at));
    }

    /** 非接收人不能继续交接 */
    public function test_non_receiver_cannot_continue_handover(): void
    {
        $creator = $this->grantMenus(User::factory()->create(['username' => '创建人']), 'dutylog');
        $receiver = $this->grantMenus(User::factory()->create(['username' => '接收人']), 'dutylog');
        $outsider = $this->grantMenus(User::factory()->create(['username' => '无关人']), 'dutylog');
        $this->scheduleOn($creator, now()->toDateString(), '早班');
        $this->scheduleOn($receiver, now()->toDateString(), '晚班');
        $log = $this->makeLog($creator, now()->toDateString());

        $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover")->assertOk();
        $this->actingAs($outsider)->postJson("/api/duty-logs/{$log->id}/continue-handover")
            ->assertOk()->assertJsonPath('code', 1002);
    }

    /** 兜底②：次日无人排班 → 有 dutylog 权限的主管/管理员 */
    public function test_fallback_to_permitted_manager_when_no_duty(): void
    {
        $creator = $this->grantMenus(User::factory()->create(['username' => '创建人']), 'dutylog');
        $manager = $this->grantMenus(
            User::factory()->create(['username' => '有权限主管', 'identity' => Identity::Supervisor]),
            'dutylog'
        );
        // 另一个管理员没勾 dutylog，不应进入②级
        User::factory()->create(['username' => '无权限管理员', 'identity' => Identity::Admin]);
        $this->scheduleOn($creator, now()->toDateString(), '早班'); // 早班→找当天晚班，无人→兜底
        $log = $this->makeLog($creator, now()->toDateString());

        $res = $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover");
        $res->assertOk();
        $this->assertStringContainsString('无排班人员（晚班），转交主管', $res->json('message'));

        $todo = Todo::where('type', TodoType::HANDOVER)->where('source_id', $log->id)->first();
        $this->assertStringContainsString('（无排班人员）', $todo->title, '待办标题应标注兜底');
        $this->assertTrue($todo->assignees->contains('user_id', $manager->id));
        $this->assertFalse($todo->assignees->contains('username', '无权限管理员'));
    }

    /** 兜底③：次日无人排班且没有有权限的主管/管理员 → 全部管理员 */
    public function test_fallback_to_all_admins_when_no_permitted_manager(): void
    {
        $creator = $this->grantMenus(User::factory()->create(['username' => '创建人']), 'dutylog');
        $admin = User::factory()->create(['username' => '普通管理员', 'identity' => Identity::Admin]);
        $this->scheduleOn($creator, now()->toDateString(), '早班');
        $log = $this->makeLog($creator, now()->toDateString());

        $res = $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover");
        $res->assertOk();
        $this->assertStringContainsString('无排班人员（晚班）且无主管，转交系统管理员', $res->json('message'));

        $todo = Todo::where('type', TodoType::HANDOVER)->where('source_id', $log->id)->first();
        $this->assertStringContainsString('（无排班人员）', $todo->title);
        $this->assertTrue($todo->assignees->contains('user_id', $admin->id));
    }

    /** 详情接口：返回交接时间线、首次时间、超时标记、动作权限 */
    public function test_detail_returns_timeline_and_actions(): void
    {
        $creator = $this->grantMenus(User::factory()->create(['username' => '创建人']), 'dutylog');
        $receiver = $this->grantMenus(User::factory()->create(['username' => '接收人']), 'dutylog');
        $this->scheduleOn($creator, now()->toDateString(), '早班');
        $this->scheduleOn($receiver, now()->toDateString(), '晚班');
        $log = $this->makeLog($creator, now()->toDateString());

        $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover")->assertOk();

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
        $this->scheduleOn($creator, now()->toDateString(), '早班');
        $this->scheduleOn($receiver, now()->toDateString(), '晚班');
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

    /** 历史待办正文没有派单依据时：详情按接收人身份补「无排班人员」说明 */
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
        $this->assertStringContainsString('无排班人员', $res->json('data.timeline.0.note'));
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

        // 6 天前首次交接给第一棒：creator 当天早班 → 当天晚班的第一棒
        \Illuminate\Support\Carbon::setTestNow(now()->subDays(6));
        try {
            $logDate = now()->toDateString();
            $this->scheduleOn($creator, $logDate, '早班');
            $this->scheduleOn($first, $logDate, '晚班');
            $log = $this->makeLog($creator, $logDate);
            $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover")->assertOk();
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }

        // 今天第一棒接力给最新一棒：first 今天晚班 → 次日早班的 latest
        $this->scheduleOn($first, now()->toDateString(), '晚班');
        $this->scheduleOn($latest, now()->addDay()->toDateString(), '早班');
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
