<?php

namespace Tests\Feature;

use App\Models\AttendanceMakeup;
use App\Models\Schedule;
use App\Models\Shift;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 考勤管理全覆盖
 * 覆盖：数据范围（管理员/主管/工作人员）、筛选、统计口径、导出权限、
 *       签到签退入口、补卡提交/审批/驳回、请假排班禁补卡。
 */
class AttendanceCoverageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $supervisor;

    private User $staff;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-02 10:00:00');

        $this->admin = $this->adminUser();
        $this->supervisor = $this->grantMenus(User::factory()->supervisor()->create(['username' => '主管甲']), 'attendance');
        $this->staff = $this->grantMenus(User::factory()->create(['username' => '员工甲']), 'attendance');
        $this->other = $this->grantMenus(User::factory()->create(['username' => '员工乙']), 'attendance');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function shift(string $name, string $in = '09:00:00', string $out = '18:00:00', string $type = 'normal'): Shift
    {
        return Shift::factory()->create([
            'name' => $name,
            'check_in_time' => $in,
            'check_out_time' => $out,
            'type' => $type,
        ]);
    }

    private function range(): string
    {
        return 'start_date=2026-12-01&end_date=2026-12-01';
    }

    public function test_list_scope_matrix(): void
    {
        $shift = $this->shift('班A');
        foreach ([$this->admin, $this->supervisor, $this->staff] as $user) {
            Schedule::factory()->create([
                'user_id' => $user->id,
                'shift_id' => $shift->id,
                'date' => '2026-12-01',
            ]);
        }

        // 管理员：全部
        $adminRes = $this->actingAs($this->admin)->getJson('/api/attendance?'.$this->range());
        $adminRes->assertOk()->assertJsonPath('data.total', 3);

        // 主管：看全部（与管理员同口径，2026-12-02 用户确认"主管看全部数据"）
        $supRes = $this->actingAs($this->supervisor)->getJson('/api/attendance?'.$this->range());
        $supRes->assertOk()->assertJsonPath('data.total', 3);
        $this->assertCount(3, $supRes->json('data.list'));

        // 工作人员：只看本人
        $staffRes = $this->actingAs($this->staff)->getJson('/api/attendance?'.$this->range());
        $staffRes->assertOk()->assertJsonPath('data.total', 1);
        $this->assertSame($this->staff->username, $staffRes->json('data.list.0.username'));

        // 工作人员即便显式按他人筛选，也只会返回自己的数据（不越权）
        $peek = $this->actingAs($this->staff)->getJson('/api/attendance?'.$this->range().'&user_id='.$this->other->id);
        $peek->assertOk()->assertJsonPath('data.total', 1);
        $this->assertSame($this->staff->username, $peek->json('data.list.0.username'));
    }

    public function test_admin_can_filter_by_user_and_keyword(): void
    {
        $shift = $this->shift('班B');
        Schedule::factory()->create(['user_id' => $this->staff->id, 'shift_id' => $shift->id, 'date' => '2026-12-01']);
        Schedule::factory()->create(['user_id' => $this->other->id, 'shift_id' => $shift->id, 'date' => '2026-12-01']);

        $this->actingAs($this->admin)
            ->getJson('/api/attendance?'.$this->range().'&user_id='.$this->other->id)
            ->assertOk()->assertJsonPath('data.total', 1);

        $this->actingAs($this->admin)
            ->getJson('/api/attendance?'.$this->range().'&keyword='.$this->staff->username)
            ->assertOk()->assertJsonPath('data.total', 1);
    }

    public function test_stats_scope_and_absent_counting(): void
    {
        $shift = $this->shift('班C');
        foreach ([$this->admin, $this->supervisor, $this->staff] as $user) {
            Schedule::factory()->create(['user_id' => $user->id, 'shift_id' => $shift->id, 'date' => '2026-12-01']);
        }

        $adminStats = $this->actingAs($this->admin)->getJson('/api/attendance/stats?'.$this->range());
        $adminStats->assertOk()
            ->assertJsonPath('data.expected', 3)
            ->assertJsonPath('data.absent', 3)
            ->assertJsonPath('data.actual', 0);

        // 主管统计口径与管理员一致：看全部
        $supStats = $this->actingAs($this->supervisor)->getJson('/api/attendance/stats?'.$this->range());
        $supStats->assertOk()->assertJsonPath('data.expected', 3)->assertJsonPath('data.absent', 3);

        $staffStats = $this->actingAs($this->staff)->getJson('/api/attendance/stats?'.$this->range());
        $staffStats->assertOk()->assertJsonPath('data.expected', 1)->assertJsonPath('data.absent', 1);
    }

    public function test_leave_schedule_counts_as_leave_not_absent(): void
    {
        $shift = $this->shift('班D');
        Schedule::factory()->create(['user_id' => $this->staff->id, 'shift_id' => $shift->id, 'date' => '2026-12-01']);
        Schedule::factory()->leave()->create(['user_id' => $this->other->id, 'shift_id' => $shift->id, 'date' => '2026-12-01']);

        $res = $this->actingAs($this->admin)->getJson('/api/attendance/stats?'.$this->range());
        $res->assertOk()
            ->assertJsonPath('data.expected', 2)
            ->assertJsonPath('data.leave', 1)
            ->assertJsonPath('data.absent', 1);
    }

    public function test_export_requires_menu_and_returns_xlsx(): void
    {
        $shift = $this->shift('班E');
        Schedule::factory()->create(['user_id' => $this->staff->id, 'shift_id' => $shift->id, 'date' => '2026-12-01']);

        $noMenu = $this->staffUser();
        $this->actingAs($noMenu)->get('/api/attendance/export?'.$this->range())->assertStatus(403);

        $res = $this->actingAs($this->admin)->get('/api/attendance/export?'.$this->range());
        $res->assertOk();
        $this->assertStringContainsString('spreadsheetml', $res->headers->get('content-type'));
    }

    public function test_punch_and_today_endpoints_open_to_all_identities(): void
    {
        $plainSupervisor = User::factory()->supervisor()->create();
        $plainStaff = User::factory()->create();

        foreach ([$plainSupervisor, $plainStaff] as $user) {
            $this->actingAs($user)->getJson('/api/attendance/today')
                ->assertOk()->assertJsonPath('code', 0);
            $this->actingAs($user)->postJson('/api/attendance/sign-in')
                ->assertOk()->assertJsonPath('code', 4002); // 今日无排班
        }

        // 统计列表仍需菜单权限
        $this->actingAs($plainStaff)->getJson('/api/attendance')->assertStatus(403);
    }

    public function test_makeup_permission_matrix(): void
    {
        $shift = $this->shift('班F');
        $schedule = Schedule::factory()->create([
            'user_id' => $this->staff->id,
            'shift_id' => $shift->id,
            'date' => '2026-12-01',
        ]);

        // 他人不能替本人提交
        $this->actingAs($this->other)->postJson('/api/attendance/makeup', [
            'schedule_id' => $schedule->id,
            'check_in_at' => '2026-12-01 09:00:00',
            'reason' => '替他人补卡',
        ])->assertOk()->assertJsonPath('code', 4012);

        // 本人提交成功（计划 09:00、宽限 15 分，09:20 超出合格区间 → 迟到 20 分）
        $this->actingAs($this->staff)->postJson('/api/attendance/makeup', [
            'schedule_id' => $schedule->id,
            'check_in_at' => '2026-12-01 09:20:00',
            'reason' => '忘打卡',
        ])->assertOk()->assertJsonPath('code', 0);

        $makeup = AttendanceMakeup::firstOrFail();

        // 主管（非管理员）不能审批
        $this->actingAs($this->supervisor)
            ->postJson("/api/attendance/makeup/{$makeup->id}/decide", ['decision' => 'approve'])
            ->assertOk()->assertJsonPath('code', 4020);

        // 管理员审批通过
        $this->actingAs($this->admin)
            ->postJson("/api/attendance/makeup/{$makeup->id}/decide", ['decision' => 'approve'])
            ->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.late_minutes', 20);

        // 重复审批被拒
        $this->actingAs($this->admin)
            ->postJson("/api/attendance/makeup/{$makeup->id}/decide", ['decision' => 'approve'])
            ->assertOk()->assertJsonPath('code', 4022);
    }

    public function test_admin_can_submit_makeup_for_others_and_approve_it(): void
    {
        $shift = $this->shift('班G');
        $schedule = Schedule::factory()->create([
            'user_id' => $this->staff->id,
            'shift_id' => $shift->id,
            'date' => '2026-12-01',
        ]);

        $res = $this->actingAs($this->admin)->postJson('/api/attendance/makeup', [
            'schedule_id' => $schedule->id,
            'check_in_at' => '2026-12-01 09:00:00',
            'check_out_at' => '2026-12-01 18:10:00',
            'reason' => '管理员代录',
        ]);
        $res->assertOk()->assertJsonPath('code', 0);

        // 补卡归属排班本人，而不是操作的管理员
        $makeup = AttendanceMakeup::firstOrFail();
        $this->assertSame($this->staff->id, $makeup->user_id);

        $this->actingAs($this->admin)
            ->postJson("/api/attendance/makeup/{$makeup->id}/decide", ['decision' => 'approve'])
            ->assertOk()->assertJsonPath('code', 0);

        $this->assertDatabaseHas('attendance_records', [
            'user_id' => $this->staff->id,
            'date' => '2026-12-01 00:00:00',
        ]);
    }

    public function test_leave_schedule_makeup_is_rejected(): void
    {
        $shift = $this->shift('班H');
        $schedule = Schedule::factory()->leave()->create([
            'user_id' => $this->staff->id,
            'shift_id' => $shift->id,
            'date' => '2026-12-01',
        ]);

        $this->actingAs($this->staff)->postJson('/api/attendance/makeup', [
            'schedule_id' => $schedule->id,
            'check_in_at' => '2026-12-01 09:00:00',
            'reason' => '请假还想补卡',
        ])->assertOk()->assertJsonPath('code', 4013)->assertJsonPath('message', '请假排班无需补卡');
    }

    public function test_reject_makeup_requires_reason_and_keeps_record_empty(): void
    {
        $shift = $this->shift('班I');
        $schedule = Schedule::factory()->create([
            'user_id' => $this->staff->id,
            'shift_id' => $shift->id,
            'date' => '2026-12-01',
        ]);

        $this->actingAs($this->staff)->postJson('/api/attendance/makeup', [
            'schedule_id' => $schedule->id,
            'check_in_at' => '2026-12-01 09:00:00',
            'reason' => '忘打卡',
        ])->assertJsonPath('code', 0);

        $makeup = AttendanceMakeup::firstOrFail();

        // 驳回必须填原因
        $this->actingAs($this->admin)
            ->postJson("/api/attendance/makeup/{$makeup->id}/decide", ['decision' => 'reject'])
            ->assertStatus(422);

        $this->actingAs($this->admin)
            ->postJson("/api/attendance/makeup/{$makeup->id}/decide", [
                'decision' => 'reject',
                'reject_reason' => '无证明',
            ])->assertOk()->assertJsonPath('code', 0);

        $this->assertSame('rejected', $makeup->fresh()->status->value);
        $this->assertDatabaseMissing('attendance_records', ['user_id' => $this->staff->id]);
    }
}
