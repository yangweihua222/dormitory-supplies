<?php

namespace Tests\Feature;

use App\Models\Leave;
use App\Models\LeaveBalance;
use App\Models\Schedule;
use App\Models\Shift;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 请假管理全覆盖
 * 覆盖：数据范围（管理员/主管/工作人员）、代他人申请、编辑/删除权限、
 *       审批通过联动排班与年假、驳回不改数据、已审批不可改、筛选、年假余额、导出、校验。
 */
class LeaveCoverageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $supervisor;

    private User $staffA;

    private User $staffB;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-02 10:00:00');

        $this->admin = $this->adminUser();
        $this->supervisor = $this->grantMenus(User::factory()->supervisor()->create(['username' => '主管甲']), 'leave');
        $this->staffA = $this->grantMenus(User::factory()->create(['username' => '员工甲']), 'leave');
        $this->staffB = $this->grantMenus(User::factory()->create(['username' => '员工乙']), 'leave');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function payload(User $user, array $overrides = []): array
    {
        return array_merge([
            'user_id' => $user->id,
            'applied_at' => '2026-12-01 09:00:00',
            'type' => 'personal',
            'reason' => '家中有事',
            'start_date' => '2026-12-05',
            'end_date' => '2026-12-06',
            // 替班人员已改必填且不能与请假人相同
            'substitute_user_id' => $user->id === $this->staffA->id ? $this->staffB->id : $this->staffA->id,
        ], $overrides);
    }

    private function createLeave(User $actor, User $target, array $overrides = []): Leave
    {
        $res = $this->actingAs($actor)->postJson('/api/leaves', $this->payload($target, $overrides));
        $res->assertOk()->assertJsonPath('code', 0);

        return Leave::findOrFail($res->json('data.id'));
    }

    public function test_list_scope_matrix(): void
    {
        $this->createLeave($this->staffA, $this->staffA);
        $this->createLeave($this->staffB, $this->staffB);

        // 管理员：全部
        $this->actingAs($this->admin)->getJson('/api/leaves')
            ->assertOk()->assertJsonPath('data.total', 2);

        // 主管：看全部（与管理员同口径，2026-12-02 用户确认"主管看全部数据"）
        $this->actingAs($this->supervisor)->getJson('/api/leaves')
            ->assertOk()->assertJsonPath('data.total', 2);
        // 主管按人员筛选生效（筛选的是别人，也拿得到）
        $this->actingAs($this->supervisor)->getJson('/api/leaves?user_id='.$this->staffA->id)
            ->assertOk()->assertJsonPath('data.total', 1);

        // 工作人员：只看本人
        $res = $this->actingAs($this->staffA)->getJson('/api/leaves');
        $res->assertOk()->assertJsonPath('data.total', 1);
        $this->assertSame($this->staffA->id, $res->json('data.list.0.user_id'));

        $this->actingAs($this->staffA)->getJson('/api/leaves?user_id='.$this->staffB->id)
            ->assertOk()->assertJsonPath('data.total', 1);
        $this->assertSame($this->staffA->id, $this->actingAs($this->staffA)
            ->getJson('/api/leaves?user_id='.$this->staffB->id)->json('data.list.0.user_id'));
    }

    public function test_staff_cannot_apply_for_others_but_admin_can(): void
    {
        $this->actingAs($this->staffA)->postJson('/api/leaves', $this->payload($this->staffB))
            ->assertOk()->assertJsonPath('code', 3001)->assertJsonPath('message', '只能为自己申请请假');

        $this->actingAs($this->admin)->postJson('/api/leaves', $this->payload($this->staffB))
            ->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.user_id', $this->staffB->id);
    }

    public function test_update_and_delete_permission_matrix(): void
    {
        $leave = $this->createLeave($this->staffA, $this->staffA);

        // 他人不可改、不可删
        $this->actingAs($this->staffB)->putJson("/api/leaves/{$leave->id}", $this->payload($this->staffB))
            ->assertOk()->assertJsonPath('code', 3001);
        $this->actingAs($this->staffB)->deleteJson("/api/leaves/{$leave->id}")
            ->assertOk()->assertJsonPath('code', 3001);

        // 本人可改
        $this->actingAs($this->staffA)->putJson("/api/leaves/{$leave->id}", $this->payload($this->staffA, [
            'reason' => '改成下午的事',
        ]))->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.reason', '改成下午的事');

        // 管理员可改他人
        $this->actingAs($this->admin)->putJson("/api/leaves/{$leave->id}", $this->payload($this->staffA, [
            'reason' => '管理员订正',
        ]))->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.reason', '管理员订正');
    }

    public function test_approved_leave_is_readonly_and_delete_reverts_schedule_and_balance(): void
    {
        LeaveBalance::create(['user_id' => $this->staffA->id, 'total_days' => 5, 'remain_days' => 5]);
        $shift = Shift::factory()->create(['name' => '班A']);
        $schedule = Schedule::factory()->create([
            'user_id' => $this->staffA->id,
            'shift_id' => $shift->id,
            'date' => '2026-12-05',
        ]);

        $leave = $this->createLeave($this->staffA, $this->staffA, [
            'type' => 'annual',
            'start_date' => '2026-12-05',
            'end_date' => '2026-12-06',
        ]);

        // 提交年假不扣余额
        $this->assertEquals(5.0, (float) LeaveBalance::where('user_id', $this->staffA->id)->value('remain_days'));

        $this->actingAs($this->admin)->postJson("/api/leaves/{$leave->id}/approve")
            ->assertOk()->assertJsonPath('code', 0);

        $this->assertSame('leave', $schedule->refresh()->status->value);
        $this->assertSame($leave->id, $schedule->refresh()->leave_id);
        $this->assertEquals(3.0, (float) LeaveBalance::where('user_id', $this->staffA->id)->value('remain_days'));

        // 已审批不可修改
        $this->actingAs($this->staffA)->putJson("/api/leaves/{$leave->id}", $this->payload($this->staffA))
            ->assertOk()->assertJsonPath('code', 3002)->assertJsonPath('message', '已审批的申请不可修改');

        // 删除已审批 → 排班恢复、年假回补
        $this->actingAs($this->staffA)->deleteJson("/api/leaves/{$leave->id}")
            ->assertOk()->assertJsonPath('code', 0);

        $this->assertSame('normal', $schedule->refresh()->status->value);
        $this->assertNull($schedule->refresh()->leave_id);
        $this->assertEquals(5.0, (float) LeaveBalance::where('user_id', $this->staffA->id)->value('remain_days'));
        $this->assertSoftDeleted('leaves', ['id' => $leave->id]);
    }

    public function test_reject_keeps_schedule_and_balance_untouched(): void
    {
        LeaveBalance::create(['user_id' => $this->staffA->id, 'total_days' => 5, 'remain_days' => 5]);
        $shift = Shift::factory()->create(['name' => '班B']);
        $schedule = Schedule::factory()->create([
            'user_id' => $this->staffA->id,
            'shift_id' => $shift->id,
            'date' => '2026-12-05',
        ]);

        $leave = $this->createLeave($this->staffA, $this->staffA, ['type' => 'annual']);

        $this->actingAs($this->admin)->postJson("/api/leaves/{$leave->id}/reject")
            ->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.status', 'rejected');

        $this->assertSame('normal', $schedule->refresh()->status->value);
        $this->assertEquals(5.0, (float) LeaveBalance::where('user_id', $this->staffA->id)->value('remain_days'));

        // 重复审批被拒
        $this->actingAs($this->admin)->postJson("/api/leaves/{$leave->id}/reject")
            ->assertOk()->assertJsonPath('code', 3002);
    }

    public function test_supervisor_cannot_approve_leave(): void
    {
        $leave = $this->createLeave($this->staffA, $this->staffA);

        $this->actingAs($this->supervisor)->postJson("/api/leaves/{$leave->id}/approve")
            ->assertOk()->assertJsonPath('code', 3003)->assertJsonPath('message', '只有管理员可以审批');

        $this->assertSame('pending', $leave->fresh()->approve_status->value);
    }

    public function test_filters_status_type_keyword_user_and_applied_date(): void
    {
        $this->createLeave($this->staffA, $this->staffA, [
            'type' => 'personal',
            'applied_at' => '2026-12-01 09:00:00',
        ]);
        $sick = $this->createLeave($this->staffB, $this->staffB, [
            'type' => 'sick',
            'applied_at' => '2026-12-02 09:00:00',
        ]);

        $this->actingAs($this->admin)->postJson("/api/leaves/{$sick->id}/approve")
            ->assertOk()->assertJsonPath('code', 0);

        $this->actingAs($this->admin)->getJson('/api/leaves?status=approved')
            ->assertOk()->assertJsonPath('data.total', 1);
        // 多状态过滤（请假列表「已审批」tab）：approved+rejected 合查，pending 不混入
        $this->actingAs($this->admin)->getJson('/api/leaves?status=approved,rejected')
            ->assertOk()->assertJsonPath('data.total', 1);
        $this->actingAs($this->admin)->getJson('/api/leaves?status=pending,approved')
            ->assertOk()->assertJsonPath('data.total', 2);
        $this->actingAs($this->admin)->getJson('/api/leaves?type=personal')
            ->assertOk()->assertJsonPath('data.total', 1);
        $this->actingAs($this->admin)->getJson('/api/leaves?keyword='.$this->staffB->username)
            ->assertOk()->assertJsonPath('data.total', 1);
        $this->actingAs($this->admin)->getJson('/api/leaves?user_id='.$this->staffA->id)
            ->assertOk()->assertJsonPath('data.total', 1);
        $this->actingAs($this->admin)->getJson('/api/leaves?applied_date=2026-12-02')
            ->assertOk()->assertJsonPath('data.total', 1);
    }

    public function test_leave_type_options_exclude_annual(): void
    {
        $res = $this->actingAs($this->staffA)->getJson('/api/leaves/options')
            ->assertOk()->assertJsonPath('code', 0);

        $this->assertSame([
            ['value' => 'personal', 'label' => '事假'],
            ['value' => 'sick', 'label' => '病假'],
        ], $res->json('data.types'));
    }

    public function test_annual_remain_endpoint(): void
    {
        LeaveBalance::create(['user_id' => $this->staffA->id, 'total_days' => 10, 'remain_days' => 4]);

        $has = $this->actingAs($this->staffA)->getJson('/api/leaves/annual-remain?user_id='.$this->staffA->id);
        $has->assertOk()
            ->assertJsonPath('data.has_record', true)
            ->assertJsonPath('data.total_days', 10)
            ->assertJsonPath('data.remain_days', 4);

        $none = $this->actingAs($this->staffA)->getJson('/api/leaves/annual-remain?user_id='.$this->staffB->id);
        $none->assertOk()->assertJsonPath('data.has_record', false);
    }

    public function test_export_requires_menu_and_returns_xlsx(): void
    {
        $this->createLeave($this->staffA, $this->staffA);

        $this->actingAs($this->staffUser())->get('/api/leaves/export')->assertStatus(403);

        $res = $this->actingAs($this->staffA)->get('/api/leaves/export');
        $res->assertOk();
        $this->assertStringContainsString('spreadsheetml', $res->headers->get('content-type'));
    }

    public function test_validation_and_annual_balance_guards(): void
    {
        // 结束早于开始
        $this->actingAs($this->staffA)->postJson('/api/leaves', $this->payload($this->staffA, [
            'start_date' => '2026-12-06',
            'end_date' => '2026-12-05',
        ]))->assertStatus(422)->assertJsonPath('message', '结束时间不能早于开始时间');

        // 无年假记录
        $this->actingAs($this->staffA)->postJson('/api/leaves', $this->payload($this->staffA, [
            'type' => 'annual',
        ]))->assertOk()->assertJsonPath('code', 3004);

        // 余额不足
        LeaveBalance::create(['user_id' => $this->staffA->id, 'total_days' => 5, 'remain_days' => 1]);
        $this->actingAs($this->staffA)->postJson('/api/leaves', $this->payload($this->staffA, [
            'type' => 'annual',
        ]))->assertOk()->assertJsonPath('code', 3004);
    }
}
