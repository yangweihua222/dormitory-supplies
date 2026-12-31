<?php

namespace Tests\Feature;

use App\Models\Schedule;
use App\Models\Shift;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 数据范围口径（2026-12-21 用户确认）：
 *   排班所有角色均可查看全部；考勤、请假、考核仍保持工作人员只看本人。
 * 与"操作权限"分开——审批、修改他人数据仍然只有管理员可做。
 */
class SupervisorDataScopeTest extends TestCase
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
        // 三个账号都勾齐所需菜单：本用例只验证「数据范围」，不验证菜单权限
        $menus = ['schedule', 'attendance', 'leave', 'assess', 'assess-appeal'];
        $this->supervisor = $this->grantMenus(
            User::factory()->supervisor()->create(['username' => '主管甲']),
            $menus
        );
        $this->staffA = $this->grantMenus(User::factory()->create(['username' => '员工甲']), $menus);
        $this->staffB = $this->grantMenus(User::factory()->create(['username' => '员工乙']), $menus);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function seedSchedules(): void
    {
        $shift = Shift::factory()->duty()->create(['name' => '白班']);
        foreach ([$this->staffA, $this->staffB, $this->supervisor] as $u) {
            Schedule::factory()->create([
                'user_id' => $u->id,
                'shift_id' => $shift->id,
                'date' => '2026-12-01',
            ]);
        }
    }

    private function createLeave(User $target): void
    {
        $this->actingAs($this->admin)->postJson('/api/leaves', [
            'user_id' => $target->id,
            'applied_at' => '2026-12-01 09:00:00',
            'type' => 'personal',
            'reason' => '家中有事',
            'start_date' => '2026-12-05',
            'end_date' => '2026-12-06',
            'substitute_user_id' => User::factory()->create()->id,
        ])->assertOk()->assertJsonPath('code', 0);
    }

    private function createAssessment(User $target, string $month): void
    {
        $this->actingAs($this->admin)->postJson('/api/assessments', [
            'user_id' => $target->id,
            'month' => $month,
            'assess_date' => '2026-12-01',
            'items' => array_map(
                fn ($i) => ['ded' => 0, 'bon' => 0, 'note' => ''],
                range(0, 4)
            ),
        ])->assertOk()->assertJsonPath('code', 0);
    }

    private function createAppeal(User $target, string $month): void
    {
        $this->actingAs($this->admin)->postJson('/api/assessment-appeals', [
            'user_id' => $target->id,
            'month' => $month,
            'matter' => '对扣分有异议',
            'appeal_date' => '2026-12-01',
        ])->assertOk()->assertJsonPath('code', 0);
    }

    /** 排班：列表 / 月历 / 导出三处同口径 */
    public function test_schedule_scope_supervisor_sees_all(): void
    {
        $this->seedSchedules();

        // 管理员 3 条
        $this->actingAs($this->admin)->getJson('/api/schedules?start_date=2026-12-01&end_date=2026-12-31')
            ->assertOk()->assertJsonPath('data.total', 3);

        // 主管 3 条（本次口径变更的核心）
        $this->actingAs($this->supervisor)->getJson('/api/schedules?start_date=2026-12-01&end_date=2026-12-31')
            ->assertOk()->assertJsonPath('data.total', 3);

        // 工作人员同样可查看全部 3 条
        $this->actingAs($this->staffA)->getJson('/api/schedules?start_date=2026-12-01&end_date=2026-12-31')
            ->assertOk()->assertJsonPath('data.total', 3);

        // 工作人员仍可按人员筛选
        $this->actingAs($this->staffA)->getJson('/api/schedules?start_date=2026-12-01&end_date=2026-12-31&user_id='.$this->staffB->id)
            ->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.list.0.user_id', $this->staffB->id);

        // 月历：主管当天能拿到 3 个格子
        $cal = $this->actingAs($this->supervisor)->getJson('/api/schedules/calendar?year=2026&month=12')
            ->assertOk()->assertJsonPath('code', 0);
        $day = collect($cal->json('data.days'))->firstWhere('date', '2026-12-01');
        $this->assertNotNull($day);
        $this->assertCount(3, $day['cells']);

        // 工作人员月历同样能看到全部 3 个格子
        $cal = $this->actingAs($this->staffA)->getJson('/api/schedules/calendar?year=2026&month=12')
            ->assertOk()->assertJsonPath('code', 0);
        $day = collect($cal->json('data.days'))->firstWhere('date', '2026-12-01');
        $this->assertCount(3, $day['cells']);

        // 导出：主管可用且返回 xlsx
        $export = $this->actingAs($this->supervisor)->get('/api/schedules/export?start_date=2026-12-01&end_date=2026-12-31');
        $export->assertOk();
        $this->assertStringContainsString('spreadsheetml', $export->headers->get('content-type'));

        // 工作人员也可导出全部排班
        $export = $this->actingAs($this->staffA)->get('/api/schedules/export?start_date=2026-12-01&end_date=2026-12-31');
        $export->assertOk();
        $this->assertStringContainsString('spreadsheetml', $export->headers->get('content-type'));
    }

    /** 考勤：列表与统计同口径 */
    public function test_attendance_scope_supervisor_sees_all(): void
    {
        $this->seedSchedules();
        $range = 'start_date=2026-12-01&end_date=2026-12-01';

        $this->actingAs($this->supervisor)->getJson('/api/attendance?'.$range)
            ->assertOk()->assertJsonPath('data.total', 3);
        $this->actingAs($this->supervisor)->getJson('/api/attendance/stats?'.$range)
            ->assertOk()->assertJsonPath('data.expected', 3);

        $this->actingAs($this->staffA)->getJson('/api/attendance?'.$range)
            ->assertOk()->assertJsonPath('data.total', 1);
        $this->actingAs($this->staffA)->getJson('/api/attendance/stats?'.$range)
            ->assertOk()->assertJsonPath('data.expected', 1);
    }

    /** 请假：列表与导出同口径 */
    public function test_leave_scope_supervisor_sees_all(): void
    {
        $this->createLeave($this->staffA);
        $this->createLeave($this->staffB);

        $this->actingAs($this->supervisor)->getJson('/api/leaves')
            ->assertOk()->assertJsonPath('data.total', 2);
        $this->actingAs($this->supervisor)->getJson('/api/leaves?user_id='.$this->staffA->id)
            ->assertOk()->assertJsonPath('data.total', 1);

        $this->actingAs($this->staffA)->getJson('/api/leaves')
            ->assertOk()->assertJsonPath('data.total', 1);

        $export = $this->actingAs($this->supervisor)->get('/api/leaves/export');
        $export->assertOk();
        $this->assertStringContainsString('spreadsheetml', $export->headers->get('content-type'));
    }

    /** 考核与考核申诉：列表、导出同口径 */
    public function test_assessment_scope_supervisor_sees_all(): void
    {
        $this->createAssessment($this->staffA, '2026-11');
        $this->createAssessment($this->staffB, '2026-11');
        $this->createAppeal($this->staffA, '2026-11');
        $this->createAppeal($this->staffB, '2026-11');

        $this->actingAs($this->supervisor)->getJson('/api/assessments')
            ->assertOk()->assertJsonPath('data.total', 2);
        $this->actingAs($this->supervisor)->getJson('/api/assessment-appeals')
            ->assertOk()->assertJsonPath('data.total', 2);

        $this->actingAs($this->staffA)->getJson('/api/assessments')
            ->assertOk()->assertJsonPath('data.total', 1);
        $this->actingAs($this->staffA)->getJson('/api/assessment-appeals')
            ->assertOk()->assertJsonPath('data.total', 1);

        foreach (['/api/assessments/export', '/api/assessment-appeals/export'] as $url) {
            $r = $this->actingAs($this->supervisor)->get($url);
            $r->assertOk();
            $this->assertStringContainsString('spreadsheetml', $r->headers->get('content-type'), $url);
        }
    }

    /** 操作权限未放开：主管仍不能审批请假、不能改他人考核 */
    public function test_supervisor_still_cannot_operate_others(): void
    {
        $this->createLeave($this->staffA);
        $leaveId = \App\Models\Leave::query()->value('id');

        $this->actingAs($this->supervisor)->postJson("/api/leaves/{$leaveId}/approve")
            ->assertOk()->assertJsonPath('code', 3003);

        $this->createAssessment($this->staffA, '2026-11');
        $assessmentId = \App\Models\Assessment::query()->value('id');
        // 考核修改接口对非管理员显式返回 403
        $this->actingAs($this->supervisor)->putJson("/api/assessments/{$assessmentId}", [
            'assess_date' => '2026-12-02',
            'items' => array_map(fn ($i) => ['ded' => 0, 'bon' => 0, 'note' => ''], range(0, 4)),
        ])->assertStatus(403)->assertJsonPath('code', 1002);
    }
}
