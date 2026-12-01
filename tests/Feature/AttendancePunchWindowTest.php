<?php

namespace Tests\Feature;

use App\Models\Schedule;
use App\Models\Shift;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 打卡时段窗口（需求：班次可配置「签到提前 N 分钟 / 签退延后 M 分钟」）
 * 覆盖：默认 15、边界恰好、早 1 分/晚 1 分、0 不限制、跨天夜班、补卡豁免、today 下发。
 */
class AttendancePunchWindowTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** 建一个班次 + 当天排班；now 可定格 */
    private function prepare(
        string $now,
        string $in = '08:00:00',
        string $out = '17:00:00',
        int $early = 15,
        int $late = 15,
        string $type = 'normal'
    ): array {
        Carbon::setTestNow($now);
        $user = $this->staffUser();
        $shift = Shift::factory()->create([
            'name' => '窗口测试班',
            'check_in_time' => $in,
            'check_out_time' => $out,
            'check_in_early_minutes' => $early,
            'check_out_late_minutes' => $late,
            'type' => $type,
        ]);
        Schedule::factory()->create(['user_id' => $user->id, 'shift_id' => $shift->id]);

        return [$user, $shift];
    }

    private function signIn($user)
    {
        return $this->actingAs($user)->postJson('/api/attendance/sign-in');
    }

    private function signOut($user)
    {
        return $this->actingAs($user)->postJson('/api/attendance/sign-out', [
            'returned_cards' => 0, 'returned_keys' => 0, 'is_confirmed' => true,
        ]);
    }

    // ---------- 签到窗口 ----------

    /** 默认 15 分钟：07:45 恰好边界可签 */
    public function test_default_15_minutes_sign_in_at_exact_boundary_allowed(): void
    {
        [$user] = $this->prepare('2026-09-20 07:45:00');
        $this->signIn($user)->assertOk()->assertJsonPath('code', 0);
    }

    /** 默认 15 分钟：07:44（早 1 分钟）被拒，业务码 4008 */
    public function test_sign_in_one_minute_before_window_rejected(): void
    {
        [$user] = $this->prepare('2026-09-20 07:44:00');
        $this->signIn($user)
            ->assertOk()
            ->assertJsonPath('code', 4008)
            ->assertJsonPath('message', '未到签到时间，最早可于 07:45 签到');
        $this->assertDatabaseCount('attendance_records', 0);
    }

    /** 自定义提前 30 分钟：07:30 可签 */
    public function test_custom_early_minutes_allowed(): void
    {
        [$user] = $this->prepare('2026-09-20 07:30:00', early: 30);
        $this->signIn($user)->assertOk()->assertJsonPath('code', 0);
    }

    /** 提前分钟数 0 = 不限制：00:01 也能签 */
    public function test_zero_early_minutes_means_no_limit(): void
    {
        [$user] = $this->prepare('2026-09-20 00:01:00', early: 0);
        $this->signIn($user)->assertOk()->assertJsonPath('code', 0);
    }

    // ---------- 签退窗口 ----------

    /** 默认 15 分钟：17:15 恰好边界可退 */
    public function test_sign_out_at_exact_boundary_allowed(): void
    {
        [$user] = $this->prepare('2026-09-20 10:00:00');
        $this->signIn($user)->assertOk()->assertJsonPath('code', 0);
        Carbon::setTestNow('2026-09-20 17:15:00');
        $this->signOut($user)->assertOk()->assertJsonPath('code', 0);
    }

    /** 默认 15 分钟：17:16（晚 1 分钟）被拒，业务码 4009 */
    public function test_sign_out_one_minute_after_window_rejected(): void
    {
        [$user] = $this->prepare('2026-09-20 10:00:00');
        $this->signIn($user)->assertOk()->assertJsonPath('code', 0);
        Carbon::setTestNow('2026-09-20 17:16:00');
        $this->signOut($user)
            ->assertOk()
            ->assertJsonPath('code', 4009)
            ->assertJsonPath('message', '已超过签退时间，最晚可于 09-20 17:15 签退');
        $this->assertDatabaseHas('attendance_records', ['check_out_at' => null]);
    }

    /** 延后分钟数 0 = 不限制：次日也能退 */
    public function test_zero_late_minutes_means_no_limit(): void
    {
        [$user] = $this->prepare('2026-09-20 10:00:00', late: 0);
        $this->signIn($user)->assertOk()->assertJsonPath('code', 0);
        Carbon::setTestNow('2026-09-21 09:00:00');
        $this->signOut($user)->assertOk()->assertJsonPath('code', 0);
    }

    // ---------- 跨天夜班 ----------

    /** 夜班 22:00-次日08:00：签退窗口基准必须是次日 08:00+15=08:15 */
    public function test_cross_day_night_shift_late_window_uses_next_day(): void
    {
        [$user] = $this->prepare(
            now: '2026-09-20 22:30:00',
            in: '22:00:00', out: '08:00:00',
            early: 15, late: 15, type: 'duty'
        );
        $this->signIn($user)->assertOk()->assertJsonPath('code', 0);

        // 次日 08:15 边界仍可退
        Carbon::setTestNow('2026-09-21 08:15:00');
        $this->signOut($user)->assertOk()->assertJsonPath('code', 0);
    }

    /** 夜班签退次日 08:16 被拒（证明基准不是当天 08:00） */
    public function test_cross_day_night_shift_sign_out_after_next_day_window_rejected(): void
    {
        [$user] = $this->prepare(
            now: '2026-09-20 22:30:00',
            in: '22:00:00', out: '08:00:00',
            early: 15, late: 15, type: 'duty'
        );
        $this->signIn($user)->assertOk()->assertJsonPath('code', 0);

        Carbon::setTestNow('2026-09-21 08:16:00');
        $this->signOut($user)->assertOk()->assertJsonPath('code', 4009);
    }

    // ---------- today 下发窗口 ----------

    public function test_today_returns_window_fields(): void
    {
        [$user, $shift] = $this->prepare('2026-09-20 07:00:00', early: 20, late: 30);

        $this->actingAs($user)->getJson('/api/attendance/today')
            ->assertOk()
            ->assertJsonPath('data.check_in_early_minutes', 20)
            ->assertJsonPath('data.check_out_late_minutes', 30)
            ->assertJsonPath('data.sign_in_start_ts', Carbon::parse('2026-09-20 07:40:00')->getTimestamp())
            ->assertJsonPath('data.sign_out_end_ts', Carbon::parse('2026-09-20 17:30:00')->getTimestamp());
    }

    // ---------- 班次字段默认值 ----------

    public function test_shift_defaults_15_minutes(): void
    {
        Carbon::setTestNow('2026-09-20 10:00:00');
        $shift = Shift::factory()->create(['name' => '默认值测试班']);
        $shift->refresh(); // 数据库默认值需回读才进模型属性
        $this->assertEquals(15, $shift->check_in_early_minutes);
        $this->assertEquals(15, $shift->check_out_late_minutes);
    }

    // ---------- 补卡豁免 ----------

    /** 补卡走 makeup 接口，不受打卡窗口限制：可补写窗口外的历史时间 */
    public function test_makeup_bypasses_punch_window(): void
    {
        Carbon::setTestNow('2026-09-20 12:00:00');
        $user = $this->staffUser();
        $date = '2026-09-19';
        // 计划 09:00 签到，窗口只允许 08:45 之后；补卡写入 07:00（窗口外）
        $shift = Shift::factory()->create([
            'name' => '补卡豁免班',
            'check_in_time' => '09:00:00',
            'check_out_time' => '18:00:00',
            'check_in_early_minutes' => 15,
            'check_out_late_minutes' => 15,
        ]);
        $schedule = Schedule::factory()->create([
            'user_id' => $user->id, 'shift_id' => $shift->id, 'date' => $date,
        ]);

        $this->actingAs($user)->postJson('/api/attendance/makeup', [
            'schedule_id' => $schedule->id,
            'check_in_at' => $date.' 07:00:00',
            'check_out_at' => $date.' 18:05:00',
            'reason' => '忘打卡，窗口外补卡',
        ])->assertOk()->assertJsonPath('code', 0);

        $this->assertDatabaseHas('attendance_makeups', [
            'user_id' => $user->id,
            'check_in_at' => $date.' 07:00:00',
        ]);
    }
}
