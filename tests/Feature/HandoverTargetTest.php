<?php

namespace Tests\Feature;

use App\Models\DutyLog;
use App\Models\Schedule;
use App\Models\Shift;
use App\Models\Todo;
use App\Models\TodoAssignee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 交接待办的派发对象（2026-12-09 口径）：按「点交接的人」当天班次决定——
 * 早班 → 当天晚班人员；晚班 → 次日早班人员。
 * 班次名含「早」判早班、含「晚」判晚班；长白班/无排班按点击时刻落段判定。
 * 目标班次无人时按兜底（有 dutylog 权限的主管/管理员 → 全体管理员）。
 */
class HandoverTargetTest extends TestCase
{
    use RefreshDatabase;

    /** 造一条今天的值班日志（创建人 = 交接人本人，保证有交接权限） */
    private function dutyLogBy(User $creator): DutyLog
    {
        return DutyLog::create([
            'log_date' => now()->toDateString(),
            'category' => 'reception',
            'detail' => [
                'visitor' => '测试来访', 'consult_type' => '电话接听', 'matter' => '测试事项',
                'matter_type' => '咨询类', 'contact' => '13800000000', 'need_transfer' => false,
                'done' => false, 'transfer_to_user_id' => null,
            ],
            'creator_id' => $creator->id,
            'status' => 'normal',
            'handoff_done' => false,
        ]);
    }

    /** shifts.name 有唯一约束，按名称复用同一个班次 */
    private function shiftOf(string $name, string $in = '08:00:00', string $out = '17:00:00'): Shift
    {
        return Shift::firstOrCreate(['name' => $name], [
            'check_in_time' => $in,
            'check_out_time' => $out,
        ]);
    }

    /** 给某人排班：$date 为 Y-m-d 日期 */
    private function scheduleOn(User $user, string $date, string $shiftName = '早班', string $status = 'normal'): Schedule
    {
        $shift = $this->shiftOf($shiftName);

        return Schedule::create([
            'user_id' => $user->id,
            'date' => $date,
            'shift_id' => $shift->id,
            'status' => $status,
        ]);
    }

    /** 早班操作人 → 派给当天晚班的人 */
    public function test_morning_operator_assigns_to_today_evening_shift_users(): void
    {
        $operator = $this->staffUser();
        $this->grantMenus($operator, ['dutylog']);

        $today = now()->toDateString();
        // 操作人当天早班（决定交接方向）
        $this->scheduleOn($operator, $today, '早班');
        // 当天晚班两名接收人
        $eveningA = User::factory()->create(['username' => '晚班甲']);
        $eveningB = User::factory()->create(['username' => '晚班乙']);
        $this->scheduleOn($eveningA, $today, '晚班');
        $this->scheduleOn($eveningB, $today, '晚班');

        $log = $this->dutyLogBy($operator);

        $res = $this->actingAs($operator)->postJson("/api/duty-logs/{$log->id}/handover");
        $res->assertOk()->assertJsonPath('code', 0);

        $todo = Todo::where('source_type', DutyLog::class)->where('source_id', $log->id)->firstOrFail();
        $assignees = TodoAssignee::where('todo_id', $todo->id)->pluck('user_id')->sort()->values()->all();

        $this->assertSame([$eveningA->id, $eveningB->id], $assignees);
        $this->assertStringContainsString('晚班甲', $res->json('message'));
        $this->assertStringContainsString('晚班乙', $res->json('message'));
        $this->assertStringContainsString('当日', $res->json('message'));
    }

    /** 晚班操作人 → 派给次日早班的人 */
    public function test_evening_operator_assigns_to_next_day_morning_shift_users(): void
    {
        $operator = $this->staffUser();
        $this->grantMenus($operator, ['dutylog']);

        $today = now()->toDateString();
        $tomorrow = now()->addDay()->toDateString();
        $this->scheduleOn($operator, $today, '晚班');
        $morning = User::factory()->create(['username' => '次日早班人']);
        $this->scheduleOn($morning, $tomorrow, '早班');

        $log = $this->dutyLogBy($operator);
        $res = $this->actingAs($operator)->postJson("/api/duty-logs/{$log->id}/handover");
        $res->assertOk()->assertJsonPath('code', 0);

        $todo = Todo::where('source_type', DutyLog::class)->where('source_id', $log->id)->firstOrFail();
        $assignees = TodoAssignee::where('todo_id', $todo->id)->pluck('user_id')->all();

        $this->assertSame([$morning->id], $assignees);
        $this->assertStringContainsString('次日', $res->json('message'));
    }

    /** 长白班（名称不含早晚）按点击时刻落段判定：设为晚班时段 → 交次日早班 */
    public function test_long_shift_operator_uses_click_time_to_decide(): void
    {
        $operator = $this->staffUser();
        $this->grantMenus($operator, ['dutylog']);

        $today = now()->toDateString();
        $this->scheduleOn($operator, $today, '长白班');
        $this->shiftOf('晚班', '18:00:00', '22:00:00'); // 确保晚班时段覆盖测试点击时刻

        // 固定点击时刻落在晚班时段（18:00-22:00）→ 应判晚班侧 → 交次日早班
        \Illuminate\Support\Carbon::setTestNow(now()->setTime(20, 0, 0));
        try {
            $morning = User::factory()->create(['username' => '次日早班人']);
            $this->scheduleOn($morning, now()->addDay()->toDateString(), '早班');
            $log = $this->dutyLogBy($operator);
            $res = $this->actingAs($operator)->postJson("/api/duty-logs/{$log->id}/handover");
            $res->assertOk()->assertJsonPath('code', 0);
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }

        $todo = Todo::where('source_type', DutyLog::class)->where('source_id', $log->id)->firstOrFail();
        $this->assertTrue($todo->assignees->contains('user_id', $morning->id));
    }

    /** 目标班次无人 → 兜底管理员 */
    public function test_handover_falls_back_to_admins_when_target_shift_has_no_schedule(): void
    {
        $admin = $this->adminUser();
        $operator = $this->staffUser();
        $this->grantMenus($operator, ['dutylog']);
        $this->scheduleOn($operator, now()->toDateString(), '早班'); // 早班→找当天晚班，无人

        $log = $this->dutyLogBy($operator);
        $this->actingAs($operator)->postJson("/api/duty-logs/{$log->id}/handover")->assertOk();

        $todo = Todo::where('source_type', DutyLog::class)->where('source_id', $log->id)->firstOrFail();
        $assignees = TodoAssignee::where('todo_id', $todo->id)->pluck('user_id')->all();

        $this->assertSame([$admin->id], $assignees);
        $this->assertStringContainsString('无排班人员', $this->adminNoticeFallback($log->id));
    }

    /** 目标班次有人请假（不在岗）→ 不派给他，兜底管理员 */
    public function test_handover_skips_scheduled_user_on_leave(): void
    {
        $admin = $this->adminUser();
        $operator = $this->staffUser();
        $this->grantMenus($operator, ['dutylog']);
        $this->scheduleOn($operator, now()->toDateString(), '早班');

        $person = User::factory()->create();
        $this->scheduleOn($person, now()->toDateString(), '晚班', 'leave');

        $log = $this->dutyLogBy($operator);
        $this->actingAs($operator)->postJson("/api/duty-logs/{$log->id}/handover")->assertOk();

        $todo = Todo::where('source_type', DutyLog::class)->where('source_id', $log->id)->firstOrFail();
        $assignees = TodoAssignee::where('todo_id', $todo->id)->pluck('user_id')->all();

        $this->assertSame([$admin->id], $assignees);
    }

    public function test_shift_users_on_deduplicates_multiple_schedules(): void
    {
        $person = User::factory()->create();
        $this->scheduleOn($person, now()->toDateString(), '晚班');
        $this->scheduleOn($person, now()->toDateString(), '晚班');

        $users = Schedule::shiftUsersOn(now(), '晚');

        $this->assertSame([$person->id], $users->pluck('id')->all());
    }

    /** 从待办正文里取派单依据（兜底场景的文案断言用） */
    private function adminNoticeFallback(int $logId): string
    {
        $todo = Todo::where('source_type', DutyLog::class)->where('source_id', $logId)->firstOrFail();

        return preg_match('/派单依据：(.+)/u', (string) $todo->content, $m) ? trim($m[1]) : '';
    }
}
