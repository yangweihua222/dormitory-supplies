<?php

namespace Tests\Feature;

use App\Enums\Identity;
use App\Enums\MakeupStatus;
use App\Models\AttendanceMakeup;
use App\Models\AttendanceRecord;
use App\Models\Schedule;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AttendanceMakeupTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->adminUser();
        $this->staff = $this->grantMenus(User::factory()->create(['identity' => Identity::Staff]), ['attendance']);
    }

    /** 造一个「计划 09:00-18:00」的排班，日期为昨天（确保已过签到时间→缺卡） */
    private function makeSchedule(User $user, string $date): Schedule
    {
        $shift = Shift::factory()->create([
            'name' => '补卡测试班次'.$date.$user->id,
            'check_in_time' => '09:00:00',
            'check_out_time' => '18:00:00',
        ]);

        return Schedule::factory()->create([
            'user_id' => $user->id,
            'shift_id' => $shift->id,
            'date' => $date,
        ]);
    }

    public function test_staff_can_submit_makeup_for_absent_schedule(): void
    {
        $date = now()->subDay()->toDateString();
        $schedule = $this->makeSchedule($this->staff, $date);

        $res = $this->actingAs($this->staff)->postJson('/api/attendance/makeup', [
            'schedule_id' => $schedule->id,
            'check_in_at' => $date.' 08:55:00',
            'check_out_at' => $date.' 18:05:00',
            'reason' => '忘打卡，实际按时到岗',
        ]);

        $res->assertOk()->assertJsonPath('code', 0);

        $this->assertSame(MakeupStatus::PENDING, AttendanceMakeup::first()->status);
        $this->assertSame($this->staff->id, AttendanceMakeup::first()->user_id);
        $this->assertSame($date, AttendanceMakeup::first()->date->format('Y-m-d'));

        // 待审批期间不得写考勤记录
        $this->assertDatabaseMissing('attendance_records', ['user_id' => $this->staff->id]);
    }

    public function test_require_reason_and_at_least_one_time(): void
    {
        $schedule = $this->makeSchedule($this->staff, now()->subDay()->toDateString());

        // 缺原因：框架校验直接 422
        $this->actingAs($this->staff)->postJson('/api/attendance/makeup', [
            'schedule_id' => $schedule->id,
            'check_in_at' => now()->subDay()->format('Y-m-d 08:55:00'),
            'reason' => '',
        ])->assertStatus(422);

        $this->actingAs($this->staff)->postJson('/api/attendance/makeup', [
            'schedule_id' => $schedule->id,
            'reason' => '忘打卡',
        ])->assertJsonPath('message', '请至少填写签到或签退时间');
    }

    public function test_cannot_submit_twice_or_for_finished_record(): void
    {
        $date = now()->subDay()->toDateString();
        $schedule = $this->makeSchedule($this->staff, $date);

        $payload = [
            'schedule_id' => $schedule->id,
            'check_in_at' => $date.' 08:55:00',
            'reason' => '忘打卡',
        ];

        $this->actingAs($this->staff)->postJson('/api/attendance/makeup', $payload)
            ->assertJsonPath('code', 0);

        $this->actingAs($this->staff)->postJson('/api/attendance/makeup', $payload)
            ->assertJsonPath('message', '该班次已提交过补卡申请，请勿重复提交');

        // 已签卡完成的班次不允许补卡
        AttendanceRecord::create([
            'user_id' => $this->staff->id,
            'shift_id' => $schedule->shift_id,
            'date' => $date,
            'check_in_at' => $date.' 08:50:00',
            'check_out_at' => $date.' 18:00:00',
        ]);

        $other = User::factory()->create(['identity' => Identity::Staff]);
        $otherSchedule = $this->makeSchedule($other, $date);

        $this->actingAs($this->staff)->postJson('/api/attendance/makeup', [
            'schedule_id' => $otherSchedule->id,
            'check_in_at' => $date.' 08:55:00',
            'reason' => '别人的班',
        ])->assertJsonPath('message', '只能对自己的排班提交补卡申请');
    }

    public function test_approve_writes_record_and_recomputes_late_early(): void
    {
        $date = now()->subDay()->toDateString();
        $schedule = $this->makeSchedule($this->staff, $date);

        $this->actingAs($this->staff)->postJson('/api/attendance/makeup', [
            'schedule_id' => $schedule->id,
            'check_in_at' => $date.' 09:20:00',
            'check_out_at' => $date.' 17:30:00',
            'reason' => '忘打卡',
        ])->assertJsonPath('code', 0);

        $makeup = AttendanceMakeup::first();

        $res = $this->actingAs($this->admin)->postJson("/api/attendance/makeup/{$makeup->id}/decide", [
            'decision' => 'approve',
        ]);

        $res->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.late_minutes', 20)
            ->assertJsonPath('data.early_leave_minutes', 30);

        $record = AttendanceRecord::where('user_id', $this->staff->id)->firstOrFail();
        $this->assertSame('09:20:00', $record->check_in_at->format('H:i:s'));
        $this->assertSame('17:30:00', $record->check_out_at->format('H:i:s'));
        $this->assertSame(20, (int) $record->late_minutes);
        $this->assertSame(30, (int) $record->early_leave_minutes);
        $this->assertStringContainsString('补卡', $record->remark);

        $makeup->refresh();
        $this->assertSame(MakeupStatus::APPROVED, $makeup->status);
        $this->assertSame($this->admin->id, $makeup->approver_id);
    }

    /** 回归：前端通过审批会带空驳回原因（空串→null），旧规则 string 会误报 must be a string */
    public function test_approve_with_empty_reject_reason_succeeds(): void
    {
        $date = now()->subDay()->toDateString();
        $schedule = $this->makeSchedule($this->staff, $date);

        $this->actingAs($this->staff)->postJson('/api/attendance/makeup', [
            'schedule_id' => $schedule->id,
            'check_in_at' => $date.' 09:00:00',
            'reason' => '忘打卡',
        ])->assertJsonPath('code', 0);

        $makeup = AttendanceMakeup::first();

        $res = $this->actingAs($this->admin)->postJson("/api/attendance/makeup/{$makeup->id}/decide", [
            'decision' => 'approve',
            'reject_reason' => '',
        ]);

        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertSame(MakeupStatus::APPROVED, $makeup->refresh()->status);
    }

    public function test_partial_makeup_only_fills_missing_side(): void
    {
        $date = now()->subDay()->toDateString();
        $schedule = $this->makeSchedule($this->staff, $date);

        AttendanceRecord::create([
            'user_id' => $this->staff->id,
            'shift_id' => $schedule->shift_id,
            'date' => $date,
            'plan_check_in_at' => $date.' 09:00:00',
            'plan_check_out_at' => $date.' 18:00:00',
            'check_in_at' => $date.' 08:50:00',
            'late_minutes' => 0,
        ]);

        $this->actingAs($this->staff)->postJson('/api/attendance/makeup', [
            'schedule_id' => $schedule->id,
            'check_out_at' => $date.' 18:10:00',
            'reason' => '忘签退',
        ])->assertJsonPath('code', 0);

        $makeup = AttendanceMakeup::first();

        $this->actingAs($this->admin)->postJson("/api/attendance/makeup/{$makeup->id}/decide", [
            'decision' => 'approve',
        ])->assertJsonPath('code', 0);

        $record = AttendanceRecord::where('user_id', $this->staff->id)->firstOrFail();
        // 原签到时间不被覆盖
        $this->assertSame('08:50:00', $record->check_in_at->format('H:i:s'));
        $this->assertSame('18:10:00', $record->check_out_at->format('H:i:s'));
        $this->assertSame(0, (int) $record->late_minutes);
        $this->assertSame(0, (int) $record->early_leave_minutes);
    }

    public function test_non_admin_cannot_decide_and_reject_flow(): void
    {
        $date = now()->subDay()->toDateString();
        $schedule = $this->makeSchedule($this->staff, $date);

        $this->actingAs($this->staff)->postJson('/api/attendance/makeup', [
            'schedule_id' => $schedule->id,
            'check_in_at' => $date.' 09:20:00',
            'reason' => '忘打卡',
        ]);

        $makeup = AttendanceMakeup::first();

        $this->actingAs($this->staff)->postJson("/api/attendance/makeup/{$makeup->id}/decide", [
            'decision' => 'approve',
        ])->assertJsonPath('message', '仅管理员可审批补卡申请');

        $this->assertDatabaseMissing('attendance_records', ['user_id' => $this->staff->id]);

        $res = $this->actingAs($this->admin)->postJson("/api/attendance/makeup/{$makeup->id}/decide", [
            'decision' => 'reject',
            'reject_reason' => '无相关证明',
        ]);

        $res->assertOk()->assertJsonPath('code', 0);

        $makeup->refresh();
        $this->assertSame(MakeupStatus::REJECTED, $makeup->status);
        $this->assertSame('无相关证明', $makeup->reject_reason);

        // 重复审批被拒
        $this->actingAs($this->admin)->postJson("/api/attendance/makeup/{$makeup->id}/decide", [
            'decision' => 'approve',
        ])->assertJsonPath('message', '该申请已审批，无法重复处理');
    }

    public function test_makeup_makes_schedule_count_as_absent_before_approve(): void
    {
        $date = now()->subDay()->toDateString();
        $this->makeSchedule($this->staff, $date);

        // 缺卡：应到计 1，缺卡计 1
        $res = $this->actingAs($this->admin)->getJson('/api/attendance/stats?'.http_build_query([
            'start_date' => $date,
            'end_date' => $date,
        ]));

        $res->assertJsonPath('data.expected', 1)
            ->assertJsonPath('data.absent', 1)
            ->assertJsonPath('data.actual', 0);

        $schedule = Schedule::first();

        $this->actingAs($this->staff)->postJson('/api/attendance/makeup', [
            'schedule_id' => $schedule->id,
            'check_in_at' => $date.' 08:55:00',
            'check_out_at' => $date.' 18:05:00',
            'reason' => '忘打卡',
        ]);

        // 审批未通过前，统计不变
        $this->actingAs($this->admin)->getJson('/api/attendance/stats?'.http_build_query([
            'start_date' => $date,
            'end_date' => $date,
        ]))->assertJsonPath('data.absent', 1);

        $makeup = AttendanceMakeup::first();
        $this->actingAs($this->admin)->postJson("/api/attendance/makeup/{$makeup->id}/decide", [
            'decision' => 'approve',
        ])->assertJsonPath('code', 0);

        // 审批通过后：不再缺卡，转为迟到（08:55 应不迟到…此处考勤归属为 09:00 前，故正常）
        $after = $this->actingAs($this->admin)->getJson('/api/attendance/stats?'.http_build_query([
            'start_date' => $date,
            'end_date' => $date,
        ]));

        $after->assertJsonPath('data.expected', 1)
            ->assertJsonPath('data.absent', 0)
            ->assertJsonPath('data.actual', 1);
    }

    public function test_list_returns_makeup_fields(): void
    {
        $date = now()->subDay()->toDateString();
        $schedule = $this->makeSchedule($this->staff, $date);

        $this->actingAs($this->staff)->postJson('/api/attendance/makeup', [
            'schedule_id' => $schedule->id,
            'check_in_at' => $date.' 08:55:00',
            'reason' => '忘打卡',
        ]);

        $res = $this->actingAs($this->admin)->getJson('/api/attendance?'.http_build_query([
            'start_date' => $date,
            'end_date' => $date,
            'user_id' => $this->staff->id,
        ]));

        $row = $res->json('data.list.0');
        $this->assertSame('pending', $row['makeup_status']);
        $this->assertSame('待审批', $row['makeup_status_label']);
        $this->assertSame('忘打卡', $row['makeup_reason']);
        $this->assertFalse($row['can_makeup'], '已提交申请的行不应再显示补卡按钮');
    }
}
