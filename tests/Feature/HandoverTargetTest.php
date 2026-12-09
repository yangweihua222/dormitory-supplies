<?php

namespace Tests\Feature;

use App\Models\Schedule;
use App\Models\Shift;
use App\Models\User;
use App\Services\HandoverService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * 交接待办接收人解析（2026-12-09 口径）：按「点交接的人」当天班次决定——
 * 早班 → 当天晚班人员；晚班 → 次日早班人员。
 * 班次名含「早」判早班、含「晚」判晚班；长白班/无排班按点击时刻落段判定。
 * 目标班次无人时按兜底（有 accommodation 权限的主管/管理员 → 全体管理员）。
 * 值班日志功能下线后，该解析服务仍供住宿交接使用，故保留测试。
 */
class HandoverTargetTest extends TestCase
{
    use RefreshDatabase;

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
        $today = now()->toDateString();
        $this->scheduleOn($operator, $today, '早班');
        $eveningA = User::factory()->create(['username' => '晚班甲']);
        $eveningB = User::factory()->create(['username' => '晚班乙']);
        $this->grantMenus($eveningA, ['accommodation']);
        $this->grantMenus($eveningB, ['accommodation']);
        $this->scheduleOn($eveningA, $today, '晚班');
        $this->scheduleOn($eveningB, $today, '晚班');

        [$receivers, $label] = app(HandoverService::class)
            ->resolveReceivers($operator, now(), 'accommodation', 'accommodation');

        $this->assertEqualsCanonicalizing([$eveningA->id, $eveningB->id], $receivers->pluck('id')->all());
        $this->assertStringContainsString('当日', $label);
        $this->assertStringContainsString('晚班', $label);
    }

    /** 晚班操作人 → 派给次日早班的人 */
    public function test_evening_operator_assigns_to_next_day_morning_shift_users(): void
    {
        $operator = $this->staffUser();
        $today = now()->toDateString();
        $tomorrow = now()->addDay()->toDateString();
        $this->scheduleOn($operator, $today, '晚班');
        $morning = User::factory()->create(['username' => '次日早班人']);
        $this->grantMenus($morning, ['accommodation']);
        $this->scheduleOn($morning, $tomorrow, '早班');

        [$receivers, $label] = app(HandoverService::class)
            ->resolveReceivers($operator, now(), 'accommodation', 'accommodation');

        $this->assertSame([$morning->id], $receivers->pluck('id')->all());
        $this->assertStringContainsString('次日', $label);
    }

    /** 长白班（名称不含早晚）按点击时刻落段判定：设为晚班时段 → 交次日早班 */
    public function test_long_shift_operator_uses_click_time_to_decide(): void
    {
        $operator = $this->staffUser();
        $today = now()->toDateString();
        $this->scheduleOn($operator, $today, '长白班');
        $this->shiftOf('晚班', '18:00:00', '22:00:00');

        Carbon::setTestNow(now()->setTime(20, 0, 0));
        try {
            $morning = User::factory()->create(['username' => '次日早班人']);
            $this->grantMenus($morning, ['accommodation']);
            $this->scheduleOn($morning, now()->addDay()->toDateString(), '早班');

            [$receivers] = app(HandoverService::class)
                ->resolveReceivers($operator, now(), 'accommodation', 'accommodation');
        } finally {
            Carbon::setTestNow();
        }

        $this->assertTrue($receivers->contains('id', $morning->id));
    }

    /** 目标班次无人 → 兜底有 accommodation 权限的管理员 */
    public function test_handover_falls_back_to_admins_when_target_shift_has_no_schedule(): void
    {
        $admin = $this->adminUser();
        $operator = $this->staffUser();
        $this->scheduleOn($operator, now()->toDateString(), '早班'); // 早班→找当天晚班，无人

        [$receivers, $label] = app(HandoverService::class)
            ->resolveReceivers($operator, now(), 'accommodation', 'accommodation');

        $this->assertSame([$admin->id], $receivers->pluck('id')->all());
        $this->assertStringContainsString('无排班人员', $label);
    }

    /** 目标班次有人请假（不在岗）→ 不派给他，兜底管理员 */
    public function test_handover_skips_scheduled_user_on_leave(): void
    {
        $admin = $this->adminUser();
        $operator = $this->staffUser();
        $this->scheduleOn($operator, now()->toDateString(), '早班');

        $person = User::factory()->create();
        $this->scheduleOn($person, now()->toDateString(), '晚班', 'leave');

        [$receivers] = app(HandoverService::class)
            ->resolveReceivers($operator, now(), 'accommodation', 'accommodation');

        $this->assertSame([$admin->id], $receivers->pluck('id')->all());
    }

    public function test_shift_users_on_deduplicates_multiple_schedules(): void
    {
        $person = User::factory()->create();
        $this->scheduleOn($person, now()->toDateString(), '晚班');
        $this->scheduleOn($person, now()->toDateString(), '晚班');

        $users = Schedule::shiftUsersOn(now(), '晚');

        $this->assertSame([$person->id], $users->pluck('id')->all());
    }
}
