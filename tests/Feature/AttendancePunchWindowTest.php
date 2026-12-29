<?php

namespace Tests\Feature;

use App\Models\Schedule;
use App\Models\Shift;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 打卡合格区间（口径：打卡时间不设限；仅后台按合格区间判定是否迟到/早退）
 * 班次两个分钟数字段复用为宽限：
 *   check_in_early_minutes  = 上班宽限（计划签到+N 分钟内合格）
 *   check_out_late_minutes  = 下班宽限（计划签退-N 分钟内合格）
 * 迟到/早退分钟数仍按计划时间起算；超出合格区间才计入。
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
        string $type = 'normal',
        string $name = '合格区间测试班'
    ): array {
        Carbon::setTestNow($now);
        $user = $this->staffUser();
        $shift = Shift::factory()->create([
            'name' => $name,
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

    // ---------- 签到：不限时，宽限内合格 ----------

    /** 凌晨 00:01 也能签到（打卡不设限），且不计迟到 */
    public function test_sign_in_before_plan_time_is_never_blocked(): void
    {
        [$user] = $this->prepare('2026-09-20 00:01:00');
        $this->signIn($user)
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.late_minutes', 0);
    }

    /** 默认宽限 15 分钟：08:15 恰好合格边界 */
    public function test_default_15_minutes_sign_in_at_exact_boundary_is_qualified(): void
    {
        [$user] = $this->prepare('2026-09-20 08:15:00');
        $this->signIn($user)
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.late_minutes', 0);
    }

    /** 08:16 超出合格边界 1 分钟：记迟到 16 分钟（按计划 08:00 起算） */
    public function test_sign_in_one_minute_after_grace_is_late(): void
    {
        [$user] = $this->prepare('2026-09-20 08:16:00');
        $this->signIn($user)
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.late_minutes', 16);
    }

    /** 自定义上班宽限 30 分钟：08:30 仍合格，08:31 记迟到 31 分钟 */
    public function test_custom_grace_minutes(): void
    {
        [$user] = $this->prepare('2026-09-20 08:30:00', early: 30);
        $this->signIn($user)->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.late_minutes', 0);

        [$user2] = $this->prepare('2026-09-20 08:31:00', early: 30, name: '合格区间测试班-迟到');
        $this->signIn($user2)->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.late_minutes', 31);
    }

    /** 宽限 0 分钟：08:01 即记迟到 1 分钟 */
    public function test_zero_grace_minutes(): void
    {
        [$user] = $this->prepare('2026-09-20 08:01:00', early: 0);
        $this->signIn($user)->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.late_minutes', 1);
    }

    // ---------- 签退：不限时，宽限内合格 ----------

    /** 默认宽限 15 分钟：16:45 恰好合格边界 */
    public function test_sign_out_at_exact_boundary_is_qualified(): void
    {
        [$user] = $this->prepare('2026-09-20 10:00:00');
        $this->signIn($user)->assertOk()->assertJsonPath('code', 0);
        Carbon::setTestNow('2026-09-20 16:45:00');
        $this->signOut($user)
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.early_leave_minutes', 0);
    }

    /** 16:44 超出合格边界 1 分钟：记早退 16 分钟（按计划 17:00 起算） */
    public function test_sign_out_one_minute_before_grace_is_early(): void
    {
        [$user] = $this->prepare('2026-09-20 10:00:00');
        $this->signIn($user)->assertOk()->assertJsonPath('code', 0);
        Carbon::setTestNow('2026-09-20 16:44:00');
        $this->signOut($user)
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.early_leave_minutes', 16);
    }

    /** 下班宽限 0 分钟：次日再签退也不被拦截，按计划 17:00 记早退 */
    public function test_sign_out_after_plan_time_is_never_blocked(): void
    {
        [$user] = $this->prepare('2026-09-20 10:00:00', late: 0);
        $this->signIn($user)->assertOk()->assertJsonPath('code', 0);
        Carbon::setTestNow('2026-09-21 09:00:00');
        $this->signOut($user)->assertOk()->assertJsonPath('code', 0);
        $this->assertNotNull($this->signOutRecord($user));
    }

    private function signOutRecord($user)
    {
        return \App\Models\AttendanceRecord::where('user_id', $user->id)
            ->whereNotNull('check_out_at')
            ->first();
    }

    // ---------- 跨天夜班 ----------

    /** 夜班 22:00-次日08:00：下班合格起点必须是次日 08:00-15=07:45 */
    public function test_cross_day_night_shift_qualified_out_start_uses_next_day(): void
    {
        [$user] = $this->prepare(
            now: '2026-09-20 22:30:00',
            in: '22:00:00', out: '08:00:00',
            early: 15, late: 15, type: 'duty'
        );
        $this->signIn($user)
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.late_minutes', 30);

        Carbon::setTestNow('2026-09-21 07:45:00');
        $this->signOut($user)
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.early_leave_minutes', 0);
    }

    /** 夜班次日 07:44 签退：早于次日合格起点 07:45，记早退 16 分钟 */
    public function test_cross_day_night_shift_sign_out_before_next_day_grace_is_early(): void
    {
        [$user] = $this->prepare(
            now: '2026-09-20 22:00:00',
            in: '22:00:00', out: '08:00:00',
            early: 15, late: 15, type: 'duty'
        );
        $this->signIn($user)->assertOk()->assertJsonPath('code', 0);

        Carbon::setTestNow('2026-09-21 07:44:00');
        $this->signOut($user)
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.early_leave_minutes', 16);
    }

    // ---------- today 下发合格区间 ----------

    public function test_today_returns_qualified_range_fields(): void
    {
        [$user] = $this->prepare('2026-09-20 07:00:00', early: 20, late: 30);

        $this->actingAs($user)->getJson('/api/attendance/today')
            ->assertOk()
            ->assertJsonPath('data.check_in_early_minutes', 20)
            ->assertJsonPath('data.check_out_late_minutes', 30)
            ->assertJsonPath('data.qualified_check_in_end', '08:20')
            ->assertJsonPath('data.qualified_check_out_start', '16:30')
            ->assertJsonPath('data.qualified_check_in_end_ts', Carbon::parse('2026-09-20 08:20:00')->getTimestamp())
            ->assertJsonPath('data.qualified_check_out_start_ts', Carbon::parse('2026-09-20 16:30:00')->getTimestamp());
    }

    // ---------- 考勤统计列表：打卡合格时间 + 合格/不合格 ----------

    public function test_list_returns_qualified_time_and_qualified_status(): void
    {
        [$user, $shift] = $this->prepare('2026-09-20 08:10:00');
        $this->grantMenus($user, 'attendance');
        $this->signIn($user)->assertOk();
        Carbon::setTestNow('2026-09-20 16:50:00');
        $this->signOut($user)->assertOk();

        $this->actingAs($user)->getJson('/api/attendance?start_date=2026-09-20&end_date=2026-09-20')
            ->assertOk()
            ->assertJsonPath('data.list.0.qualified_time', '上班 08:15 前 / 下班 16:45 后')
            ->assertJsonPath('data.list.0.is_qualified', true)
            ->assertJsonPath('data.list.0.qualified_label', '合格');

        // 次日 08:20 签到：超出 08:15 合格截止 → 迟到 20 分，不合格
        Carbon::setTestNow('2026-09-21 08:20:00');
        Schedule::factory()->create([
            'user_id' => $user->id, 'shift_id' => $shift->id, 'date' => '2026-09-21',
        ]);
        $this->signIn($user)->assertOk()->assertJsonPath('data.late_minutes', 20);

        $this->actingAs($user)->getJson('/api/attendance?start_date=2026-09-21&end_date=2026-09-21')
            ->assertOk()
            ->assertJsonPath('data.list.0.qualified_time', '上班 08:15 前 / 下班 16:45 后')
            ->assertJsonPath('data.list.0.is_qualified', false)
            ->assertJsonPath('data.list.0.qualified_label', '不合格');
    }

    /** 跨天班次的下班合格起点标注「次日」 */
    public function test_qualified_time_marks_next_day_for_cross_day_shift(): void
    {
        [$user] = $this->prepare('2026-09-20 22:00:00', in: '22:00:00', out: '08:00:00');
        $this->grantMenus($user, 'attendance');

        $this->actingAs($user)->getJson('/api/attendance?start_date=2026-09-20&end_date=2026-09-20')
            ->assertOk()
            ->assertJsonPath('data.list.0.qualified_time', '上班 22:15 前 / 下班 次日07:45 后')
            ->assertJsonPath('data.list.0.is_qualified', null)
            ->assertJsonPath('data.list.0.qualified_label', '未签到');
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

    // ---------- 补卡审批与正常打卡同口径 ----------

    /** 补卡可写任意历史时间；审批通过时按合格区间重算迟到分钟数 */
    public function test_makeup_decide_uses_same_qualified_range(): void
    {
        Carbon::setTestNow('2026-09-20 12:00:00');
        $user = $this->staffUser();
        $date = '2026-09-19';
        $shift = Shift::factory()->create([
            'name' => '补卡口径班',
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
            'check_in_at' => $date.' 09:10:00', // 09:15 前合格
            'check_out_at' => $date.' 17:50:00', // 17:45 后合格
            'reason' => '忘打卡',
        ])->assertOk()->assertJsonPath('code', 0);

        $makeup = \App\Models\AttendanceMakeup::firstOrFail();
        $this->actingAs($this->adminUser())->postJson("/api/attendance/makeup/{$makeup->id}/decide", [
            'decision' => 'approve',
        ])->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.late_minutes', 0)
            ->assertJsonPath('data.early_leave_minutes', 0);
    }
}
