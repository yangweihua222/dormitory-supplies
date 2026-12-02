<?php

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Models\AttendanceRecord;
use App\Models\Schedule;
use App\Models\Shift;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 工作管理 §9.1-4/5：当月到岗率 / 准点率按人拆分（柱状图数据）。
 *
 * 口径（与「考勤统计」页一致）：应到 = 当月截至今天的排班人次（请假排班也算应到）；
 * 到岗 = 该排班的考勤记录签到签退齐全；准点 = 到岗且无迟到/早退分钟；缺卡（有排班无打卡）计入应到但不计入到岗。
 */
class WorkDutyByUserTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // 用例固定造「当月 1-3 日」数据，须让这三天都已过去（否则月初跑会被“截至今天”口径截断）
        Carbon::setTestNow(Carbon::now()->startOfMonth()->addDays(19)->setTime(10, 0));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** 造排班 + 可选考勤记录 */
    private function makeRow(User $user, Shift $shift, string $date, array $record = null, bool $leave = false): Schedule
    {
        $schedule = Schedule::factory()->create([
            'user_id' => $user->id,
            'shift_id' => $shift->id,
            'date' => $date,
            'status' => $leave ? ScheduleStatus::LEAVE : ScheduleStatus::NORMAL,
        ]);

        if ($record) {
            AttendanceRecord::create(array_merge([
                'user_id' => $user->id,
                'shift_id' => $shift->id,
                'date' => $date,
                'late_minutes' => 0,
                'early_leave_minutes' => 0,
            ], $record));
        }

        return $schedule;
    }

    public function test_duty_by_user_breakdown_matches_aggregate(): void
    {
        $admin = $this->adminUser();
        $a = User::factory()->create(['username' => '员工A']);
        $b = User::factory()->create(['username' => '员工B']);
        $shift = Shift::factory()->create();
        $d = now()->format('Y-m-');
        $day1 = $d.'01';
        $day2 = $d.'02';
        $day3 = $d.'03';

        // 员工A：2 天完整打卡（1 准点 + 1 迟到） + 1 天请假 → 应到 3、到岗 2、准点 1、请假 1
        $this->makeRow($a, $shift, $day1, [
            'check_in_at' => $day1.' 08:00:00', 'check_out_at' => $day1.' 17:00:00',
        ]);
        $this->makeRow($a, $shift, $day2, [
            'check_in_at' => $day2.' 08:30:00', 'check_out_at' => $day2.' 17:00:00',
            'late_minutes' => 30,
        ]);
        $this->makeRow($a, $shift, $day3, null, true);

        // 员工B：1 天准点打卡 → 应到 1、到岗 1、准点 1
        $this->makeRow($b, $shift, $day1, [
            'check_in_at' => $day1.' 08:00:00', 'check_out_at' => $day1.' 17:00:00',
        ]);

        $res = $this->actingAs($admin)->getJson('/api/work/stats');

        $res->assertOk()->assertJsonPath('code', 0);

        // 汇总：应到 4（3 排班 + 1 请假）、到岗 3、准点 2
        $this->assertSame(4, $res->json('data.duty.total'));
        $this->assertSame(3, $res->json('data.duty.on_duty'));
        $this->assertSame(2, $res->json('data.duty.on_time'));
        $this->assertSame(1, $res->json('data.duty.leave'));
        $this->assertSame(0, $res->json('data.duty.absent'));
        $this->assertSame(75, $res->json('data.duty.duty_rate'));
        $this->assertSame(50, $res->json('data.duty.time_rate'));

        // 按人拆分
        $byUser = collect($res->json('data.duty.by_user'))->keyBy('user_id');
        $ua = $byUser[$a->id];
        $this->assertSame('员工A', $ua['name']);
        $this->assertSame(3, $ua['total']);
        $this->assertSame(2, $ua['on_duty']);
        $this->assertSame(1, $ua['on_time']);
        $this->assertSame(1, $ua['leave']);
        $this->assertSame(67, $ua['duty_rate']);
        $this->assertSame(33, $ua['time_rate']);

        $ub = $byUser[$b->id];
        $this->assertSame(1, $ub['total']);
        $this->assertSame(100, $ub['duty_rate']);
        $this->assertSame(100, $ub['time_rate']);
    }

    /**
     * 修复点：缺卡（有排班、过了签到时间但没打卡）必须计入应到分母。
     * 旧口径以考勤记录为准，缺卡人员不在分母里 → 到岗率虚高。
     */
    public function test_absent_schedule_counts_into_denominator(): void
    {
        $admin = $this->adminUser();
        $u = User::factory()->create(['username' => '员工C']);
        $shift = Shift::factory()->create();
        $d = now()->format('Y-m-');

        // 3 天排班：第 1 天准点打卡，第 2 天缺卡（无考勤记录），第 3 天只签到没签退
        $this->makeRow($u, $shift, $d.'01', [
            'check_in_at' => $d.'01 08:00:00', 'check_out_at' => $d.'01 17:00:00',
        ]);
        $this->makeRow($u, $shift, $d.'02');
        $this->makeRow($u, $shift, $d.'03', [
            'check_in_at' => $d.'03 08:00:00',
        ]);

        $res = $this->actingAs($admin)->getJson('/api/work/stats')->assertJsonPath('code', 0);

        $this->assertSame(3, $res->json('data.duty.total'), '缺卡人次必须计入应到');
        $this->assertSame(1, $res->json('data.duty.on_duty'), '缺卡与未签退都不到岗');
        $this->assertSame(2, $res->json('data.duty.absent'));
        $this->assertSame(33, $res->json('data.duty.duty_rate'), '到岗率应为 1/3 而非 100%');

        $ua = collect($res->json('data.duty.by_user'))->keyBy('user_id')[$u->id];
        $this->assertSame(3, $ua['total']);
        $this->assertSame(1, $ua['on_duty']);
        $this->assertSame(2, $ua['absent']);
        $this->assertSame(33, $ua['duty_rate']);
    }
}
