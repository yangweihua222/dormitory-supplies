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

    /** 当天多人值班：填写人本身也是值班人时，派给其他值班人而不是自己 */
    public function test_handover_skips_creator_when_other_duty_users_exist(): void
    {
        $creator = $this->grantMenus(User::factory()->create(['username' => '值班甲']), 'dutylog');
        $other = User::factory()->create(['username' => '值班乙']);
        $today = now()->toDateString();
        $this->dutyOn($creator, $today);
        $this->dutyOn($other, $today);
        $log = $this->makeLog($creator, $today);

        $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover")->assertOk();

        $todo = Todo::where('type', TodoType::HANDOVER)->where('source_id', $log->id)->first();
        $this->assertTrue($todo->assignees->contains('user_id', $other->id));
        $this->assertFalse($todo->assignees->contains('user_id', $creator->id));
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
        $this->assertStringContainsString('有值班日志权限', $res->json('message'));

        $todo = Todo::where('type', TodoType::HANDOVER)->where('source_id', $log->id)->first();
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
        $this->assertStringContainsString('全体管理员', $res->json('message'));

        $todo = Todo::where('type', TodoType::HANDOVER)->where('source_id', $log->id)->first();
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
}
