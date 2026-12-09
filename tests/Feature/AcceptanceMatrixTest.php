<?php

namespace Tests\Feature;

use App\Enums\Identity;
use App\Enums\TodoStatus;
use App\Enums\TodoType;
use App\Models\AttendanceRecord;
use App\Models\DutyLog;
use App\Models\Leave;
use App\Models\Menu;
use App\Models\Schedule;
use App\Models\Shift;
use App\Models\Todo;
use App\Models\TodoAssignee;
use App\Models\User;
use App\Services\HandoverService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 五模块验收矩阵（工作台 / 用户管理 / 考勤 / 值班 / 请假）
 *
 * 与真实库里的 acceptance-seed 数据互补：这里锁的是「边界与越权」，
 * 走完整 HTTP 路由（含 menu 中间件、数据范围、事务、模型事件）。
 */
class AcceptanceMatrixTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-02 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ------------------------------------------------------------ 基建

    private function dutyShift(): Shift
    {
        return Shift::firstOrCreate(['name' => '值班'], [
            'check_in_time' => '22:00:00', 'check_out_time' => '08:00:00', 'type' => 'duty',
        ]);
    }

    private function normalShift(): Shift
    {
        return Shift::firstOrCreate(['name' => '早班'], [
            'check_in_time' => '08:00:00', 'check_out_time' => '12:00:00', 'type' => 'normal',
        ]);
    }

    private function dutyOn(User $user, string $date): Schedule
    {
        return Schedule::create([
            'user_id' => $user->id, 'date' => $date,
            'shift_id' => $this->dutyShift()->id, 'status' => 'normal',
        ]);
    }

    private function dayOff(User $user, string $date): Schedule
    {
        return Schedule::create([
            'user_id' => $user->id, 'date' => $date,
            'shift_id' => $this->normalShift()->id, 'status' => 'normal',
        ]);
    }

    /** 晚班排班（班次名含「晚」，供交接方向判定的接收人使用） */
    private function eveningOn(User $user, string $date): Schedule
    {
        $shift = Shift::firstOrCreate(['name' => '晚班'], [
            'check_in_time' => '18:00:00', 'check_out_time' => '22:00:00',
        ]);

        return Schedule::create([
            'user_id' => $user->id, 'date' => $date,
            'shift_id' => $shift->id, 'status' => 'normal',
        ]);
    }

    private function dutyLogger(string $name, array $menus = ['dutylog', 'dutyrecord']): User
    {
        return $this->grantMenus(User::factory()->create(['username' => $name]), $menus);
    }

    private function makeLog(User $creator, string $date, string $category = 'service'): DutyLog
    {
        return DutyLog::create([
            'log_date' => $date,
            'category' => $category,
            'creator_id' => $creator->id,
            'status' => 'pending',
            'detail' => $category === 'service'
                ? ['project' => '电梯巡检', 'progress' => '正常', 'publish' => true, 'done' => false]
                : ['visitor' => '张三', 'contact' => '1', 'consult_type' => '电话接听',
                    'matter_type' => '咨询类', 'matter' => '咨询', 'need_transfer' => false, 'done' => false],
        ]);
    }

    // ------------------------------------------------------------ 值班：超时边界

    /** 5 天阈值精确到分钟：4 天 23:59 不提醒，5 天 00:01 必提醒 */
    public function test_overdue_threshold_is_exact_to_the_minute(): void
    {
        $creator = $this->dutyLogger('值班甲');
        $next = User::factory()->create(['username' => '值班乙']);
        $this->dutyOn($creator, '2026-12-02');
        $this->dutyOn($next, '2026-12-03');
        $this->adminUser(); // 超时提醒需要至少一个管理员作为接收人

        Carbon::setTestNow('2026-12-02 23:00:00');
        $log = $this->makeLog($creator, '2026-12-02');
        $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover")->assertOk();

        $service = app(HandoverService::class);

        // 差 1 分钟不满 5 天：不提醒
        Carbon::setTestNow('2026-12-07 22:59:00');
        $this->assertSame(0, $service->runOverdueCheck());

        // 刚过 5 天 1 分钟：提醒
        Carbon::setTestNow('2026-12-07 23:01:00');
        $this->assertSame(1, $service->runOverdueCheck());

        // 再跑一次：幂等
        $this->assertSame(0, $service->runOverdueCheck());
        $this->assertSame(1, Todo::where('type', TodoType::HANDOVER_OVERDUE)->count());
    }

    /** 超时提醒只进管理员待办，普通员工看不到 */
    public function test_overdue_reminder_is_visible_to_admin_only(): void
    {
        $creator = $this->dutyLogger('值班甲');
        $next = User::factory()->create(['username' => '值班乙']);
        $staff = $this->grantMenus(User::factory()->create(['username' => '普通丙']), ['dutylog']);
        $admin = $this->adminUser();
        $this->dutyOn($creator, '2026-12-02');
        $this->dutyOn($next, '2026-12-03');

        Carbon::setTestNow('2026-12-02 23:00:00');
        $log = $this->makeLog($creator, '2026-12-02');
        $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover")->assertOk();

        Carbon::setTestNow('2026-12-09 10:00:00');
        $this->actingAs($admin)->getJson('/api/todos')->assertOk();

        $todo = Todo::where('type', TodoType::HANDOVER_OVERDUE)->first();
        $this->assertNotNull($todo);

        $adminFeed = $this->actingAs($admin)->getJson('/api/todos')->json('data.list');
        $this->assertTrue(collect($adminFeed)->contains('id', $todo->id));

        $staffFeed = $this->actingAs($staff)->getJson('/api/todos')->json('data.list');
        $this->assertFalse(collect($staffFeed)->contains('id', $todo->id));
    }

    // ------------------------------------------------------------ 值班：交接状态机

    /** 同一日志不能重复发起交接 */
    public function test_handover_twice_is_rejected(): void
    {
        $creator = $this->dutyLogger('值班甲');
        $next = User::factory()->create(['username' => '值班乙']);
        $this->dutyOn($creator, '2026-12-02');
        $this->dutyOn($next, '2026-12-03');
        $log = $this->makeLog($creator, '2026-12-02');

        $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover")->assertOk();
        $res = $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover");
        $this->assertSame(3002, $res->json('code'));
        $this->assertSame(1, Todo::where('type', TodoType::HANDOVER)->where('source_id', $log->id)->count());
    }

    /** 已完成的日志不能再交接、不能再接力 */
    public function test_done_log_cannot_be_handed_over_again(): void
    {
        $creator = $this->dutyLogger('值班甲');
        $next = $this->dutyLogger('值班乙');
        // 新口径：创建人当天早班 → 交给当天晚班的 next
        $this->dayOff($creator, '2026-12-02'); // 早班
        $this->eveningOn($next, '2026-12-02');
        $log = $this->makeLog($creator, '2026-12-02');

        $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover")->assertOk();
        $todo = Todo::where('type', TodoType::HANDOVER)->where('source_id', $log->id)->first();
        $this->actingAs($next)->postJson("/api/todos/{$todo->id}/complete")->assertOk();

        $this->assertSame('done', $log->fresh()->status);

        $res = $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover");
        $this->assertSame(3002, $res->json('code'));

        $res = $this->actingAs($next)->postJson("/api/duty-logs/{$log->id}/continue-handover");
        $this->assertSame(3002, $res->json('code'));
    }

    /** 交接完成后再接力必须被拒（当前已无待处理交接待办） */
    public function test_continue_after_completion_is_rejected(): void
    {
        $creator = $this->dutyLogger('值班甲');
        $next = $this->dutyLogger('值班乙');
        $later = User::factory()->create(['username' => '值班丁']);
        $this->dayOff($creator, '2026-12-02'); // 早班
        $this->eveningOn($next, '2026-12-02'); // 当天晚班接收
        $this->eveningOn($later, '2026-12-02');
        $log = $this->makeLog($creator, '2026-12-02');

        $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover")->assertOk();
        $todo = Todo::where('type', TodoType::HANDOVER)->where('source_id', $log->id)->first();
        $this->actingAs($next)->postJson("/api/todos/{$todo->id}/complete")->assertOk();

        $res = $this->actingAs($next)->postJson("/api/duty-logs/{$log->id}/continue-handover");
        $this->assertSame(3002, $res->json('code'));
    }

    /** 未交接的日志不能直接接力 */
    public function test_continue_without_handover_is_rejected(): void
    {
        $creator = $this->dutyLogger('值班甲');
        $log = $this->makeLog($creator, '2026-12-02');

        $res = $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/continue-handover");
        $this->assertSame(3002, $res->json('code'));
    }

    /** 次日有两名值班人 → 只生成一条待办，两人都是接收人 */
    public function test_multiple_next_day_duty_users_share_one_todo(): void
    {
        $creator = $this->dutyLogger('值班甲');
        $a = User::factory()->create(['username' => '值班乙']);
        $b = User::factory()->create(['username' => '值班丙']);
        $this->dayOff($creator, '2026-12-02'); // 早班
        $this->eveningOn($a, '2026-12-02'); // 当天晚班两人共同接收
        $this->eveningOn($b, '2026-12-02');
        $log = $this->makeLog($creator, '2026-12-02');

        $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover")->assertOk();

        $todos = Todo::where('type', TodoType::HANDOVER)->where('source_id', $log->id)->get();
        $this->assertCount(1, $todos);
        $ids = $todos->first()->assignees->pluck('user_id')->sort()->values()->all();
        $this->assertSame([$a->id, $b->id], $ids);
    }

    /** 凌晨跨天提交、且当天没人值班 → 兜底给有值班日志权限的主管 */
    public function test_after_midnight_without_next_duty_falls_back_to_supervisor(): void
    {
        $creator = $this->dutyLogger('值班甲');
        $supervisor = $this->grantMenus(
            User::factory()->supervisor()->create(['username' => '主管乙']),
            ['dutylog']
        );
        // 交接时刻 12-03 01:20，按操作人当天班次定方向：creator 当天早班 → 找当天晚班，无人 → 兜底
        $this->dayOff($creator, '2026-12-03'); // 早班

        Carbon::setTestNow('2026-12-03 01:20:00');
        $log = $this->makeLog($creator, '2026-12-03');

        $res = $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover");
        $res->assertOk();
        $this->assertStringContainsString('无排班人员', $res->json('message'));

        $todo = Todo::where('type', TodoType::HANDOVER)->where('source_id', $log->id)->first();
        $this->assertTrue($todo->assignees->contains('user_id', $supervisor->id));
        $this->assertStringContainsString('无排班人员', $todo->title);
    }

    // ------------------------------------------------------------ 工作台

    /** 工作台：员工无统计块、看不到他人待办；管理员两者都有 */
    public function test_dashboard_scope_by_identity(): void
    {
        $admin = $this->adminUser();
        $staff = $this->grantMenus(User::factory()->create(['username' => '普通甲']), ['attendance']);
        $supervisor = $this->grantMenus(User::factory()->supervisor()->create(['username' => '主管乙']), ['dutylog']);

        $todo = Todo::create([
            'type' => TodoType::HANDOVER,
            'title' => '给别人处理的待办',
            'content' => '',
            'status' => TodoStatus::PENDING,
            'source_type' => DutyLog::class,
            'source_id' => 1,
            'created_by' => $admin->id,
        ]);
        TodoAssignee::create(['todo_id' => $todo->id, 'user_id' => $supervisor->id]);

        $adminData = $this->actingAs($admin)->getJson('/api/dashboard')->json('data');
        $this->assertNotNull($adminData['stats']);
        $this->assertTrue(collect($adminData['todos']['list'])->contains('id', $todo->id));

        $staffData = $this->actingAs($staff)->getJson('/api/dashboard')->json('data');
        $this->assertNull($staffData['stats']);
        $this->assertFalse(collect($staffData['todos']['list'])->contains('id', $todo->id));
        $this->assertSame(['attendance'], array_column($staffData['quick_entries'], 'key'));

        $supData = $this->actingAs($supervisor)->getJson('/api/dashboard')->json('data');
        $this->assertNull($supData['stats']);
        $this->assertTrue(collect($supData['todos']['list'])->contains('id', $todo->id));
    }

    /** 工作台今日值班人员只含值班班次，白班不算 */
    /** 工作台：今日值班人员按全部排班（不挑班次类型）展示，按班次分组 */
    public function test_dashboard_duty_users_only_duty_shift(): void
    {
        $duty = User::factory()->create(['username' => '值班甲']);
        $normal = User::factory()->create(['username' => '白班乙']);
        $admin = $this->adminUser();
        $this->dutyOn($duty, '2026-12-02');
        $this->dayOff($normal, '2026-12-02');

        $data = $this->actingAs($admin)->getJson('/api/dashboard')->json('data');

        // 新口径：只要有排班就展示（按班次分组）
        $names = [];
        foreach ($data['duty_users'] as $group) {
            foreach ($group['users'] as $u) {
                $names[] = $u['name'];
            }
        }
        $this->assertContains('值班甲', $names);
        $this->assertContains('白班乙', $names);

        $groupNames = array_column($data['duty_users'], 'shift_name');
        $this->assertNotEmpty($groupNames);
    }

    // ------------------------------------------------------------ 考勤

    /** 员工传 user_id 也越权不了：永远只看自己 */
    public function test_attendance_staff_cannot_override_scope_by_user_id(): void
    {
        $me = $this->grantMenus(User::factory()->create(['username' => '我自己']), ['attendance']);
        $other = User::factory()->create(['username' => '别人']);
        $this->dayOff($me, '2026-12-02');
        $this->dayOff($other, '2026-12-02');

        $res = $this->actingAs($me)->getJson('/api/attendance?start_date=2026-12-02&end_date=2026-12-02&user_id='.$other->id);
        $res->assertOk();
        $rows = $res->json('data.list');
        $this->assertCount(1, $rows);
        $this->assertSame('我自己', $rows[0]['username']);
    }

    /** 主管可以按人筛选，且能看到全部人 */
    public function test_attendance_supervisor_can_filter_others(): void
    {
        $sup = $this->grantMenus(User::factory()->supervisor()->create(['username' => '主管']), ['attendance']);
        $a = User::factory()->create(['username' => '甲']);
        $b = User::factory()->create(['username' => '乙']);
        $this->dayOff($a, '2026-12-02');
        $this->dayOff($b, '2026-12-02');

        $all = $this->actingAs($sup)->getJson('/api/attendance?start_date=2026-12-02&end_date=2026-12-02')
            ->json('data.list');
        $this->assertCount(2, $all);

        $filtered = $this->actingAs($sup)->getJson('/api/attendance?start_date=2026-12-02&end_date=2026-12-02&user_id='.$a->id)
            ->json('data.list');
        $this->assertCount(1, $filtered);
        $this->assertSame('甲', $filtered[0]['username']);
    }

    /** 无排班的人不能签到；有排班但请假也不能签到 */
    public function test_sign_in_blocked_without_schedule_and_on_leave(): void
    {
        $noSchedule = User::factory()->create(['username' => '没排班']);
        $onLeave = User::factory()->create(['username' => '请假中']);
        $this->dayOff($onLeave, '2026-12-02');
        Schedule::where('user_id', $onLeave->id)->update(['status' => 'leave']);

        $this->assertSame(4002, $this->actingAs($noSchedule)->postJson('/api/attendance/sign-in')->json('code'));
        $this->assertSame(4007, $this->actingAs($onLeave)->postJson('/api/attendance/sign-in')->json('code'));
    }

    /** 补卡：普通员工只能补自己的，别人的排班提交被拒 */
    public function test_makeup_only_for_own_schedule(): void
    {
        $me = User::factory()->create(['username' => '我']);
        $other = User::factory()->create(['username' => '他']);
        $schedule = $this->dayOff($other, '2026-12-01');

        $res = $this->actingAs($me)->postJson('/api/attendance/makeup', [
            'schedule_id' => $schedule->id,
            'check_in_at' => '2026-12-01 08:00:00',
            'reason' => '帮别人补卡',
        ]);
        $this->assertSame(4012, $res->json('code'));
    }

    // ------------------------------------------------------------ 请假

    /** 员工传 user_id 也只是自己；主管看全部 */
    public function test_leave_list_scope_cannot_be_overridden(): void
    {
        $me = $this->grantMenus(User::factory()->create(['username' => '我']), ['leave']);
        $other = User::factory()->create(['username' => '他']);
        $admin = $this->adminUser();

        foreach ([$me, $other] as $u) {
            Leave::create([
                'user_id' => $u->id,
                'applied_at' => '2026-12-01 09:00:00',
                'type' => 'personal',
                'reason' => '事由',
                'start_date' => '2026-12-05',
                'end_date' => '2026-12-05',
                'approve_status' => 'pending',
            ]);
        }

        $res = $this->actingAs($me)->getJson('/api/leaves?user_id='.$other->id);
        $res->assertOk();
        $this->assertSame(1, $res->json('data.total'));
        $this->assertSame('我', $res->json('data.list.0.username'));

        $this->assertSame(2, $this->actingAs($admin)->getJson('/api/leaves')->json('data.total'));
    }

    /** 年假：无余额记录 / 余额不足被拒，余额足够可提交 */
    public function test_annual_leave_balance_guards(): void
    {
        $u = $this->grantMenus(User::factory()->create(['username' => '员工甲']), ['leave']);

        $payload = [
            'user_id' => $u->id,
            'applied_at' => '2026-12-02 09:00:00',
            'type' => 'annual',
            'reason' => '年假',
            'start_date' => '2026-12-10',
            'end_date' => '2026-12-12',
        ];

        $res = $this->actingAs($u)->postJson('/api/leaves', $payload);
        $this->assertSame(3004, $res->json('code'));
        $this->assertStringContainsString('暂无年假记录', $res->json('message'));

        \App\Models\LeaveBalance::create(['user_id' => $u->id, 'total_days' => 3, 'remain_days' => 2]);
        $res = $this->actingAs($u)->postJson('/api/leaves', $payload);
        $this->assertSame(3004, $res->json('code'));
        $this->assertStringContainsString('余额不足', $res->json('message'));

        \App\Models\LeaveBalance::where('user_id', $u->id)->update(['remain_days' => 5]);
        $this->actingAs($u)->postJson('/api/leaves', $payload)->assertOk();
    }

    /** 主管不能审批请假，管理员可以；重复审批被拒 */
    public function test_only_admin_can_approve_once(): void
    {
        $u = $this->grantMenus(User::factory()->create(['username' => '员工甲']), ['leave']);
        $sup = $this->grantMenus(User::factory()->supervisor()->create(['username' => '主管乙']), ['leave']);
        $admin = $this->adminUser();

        $leave = Leave::create([
            'user_id' => $u->id, 'applied_at' => '2026-12-02 09:00:00',
            'type' => 'personal', 'reason' => '事由',
            'start_date' => '2026-12-03', 'end_date' => '2026-12-03',
            'approve_status' => 'pending',
        ]);

        $this->assertSame(3003, $this->actingAs($sup)->postJson("/api/leaves/{$leave->id}/approve")->json('code'));
        $this->actingAs($admin)->postJson("/api/leaves/{$leave->id}/approve")->assertOk();
        $this->assertSame(3002, $this->actingAs($admin)->postJson("/api/leaves/{$leave->id}/approve")->json('code'));
    }

    // ------------------------------------------------------------ 用户管理

    /** 菜单权限即时生效：撤销「用户管理」后立即 403，重新勾选立即 200 */
    public function test_user_menu_grant_and_revoke_take_effect_immediately(): void
    {
        $this->seedMenus();
        $sup = User::factory()->supervisor()->create(['username' => '主管甲']);
        $sup->menus()->attach(Menu::where('key', 'user')->value('id'));

        $this->actingAs($sup)->getJson('/api/users')->assertOk();

        $sup->menus()->detach(Menu::where('key', 'user')->value('id'));
        $this->actingAs($sup)->getJson('/api/users')->assertForbidden();

        $sup->menus()->attach(Menu::where('key', 'user')->value('id'));
        $this->actingAs($sup)->getJson('/api/users')->assertOk();
    }

    /** 普通员工没有用户管理权限，直接 403 */
    public function test_staff_cannot_access_user_management(): void
    {
        $staff = $this->staffUser();
        $this->actingAs($staff)->getJson('/api/users')->assertForbidden();
        $this->actingAs($staff)->postJson('/api/users', [])->assertForbidden();
    }

    /** 用户列表：关键字同时匹配姓名与工号；身份筛选独立生效 */
    public function test_user_filters_cover_name_and_employee_no(): void
    {
        $admin = $this->adminUser();
        User::factory()->create(['username' => '张伟', 'employee_no' => '2001']);
        User::factory()->supervisor()->create(['username' => '李娜', 'employee_no' => '2002']);

        $byName = $this->actingAs($admin)->getJson('/api/users?keyword=张伟')->json('data');
        $this->assertSame(1, $byName['total']);

        $byNo = $this->actingAs($admin)->getJson('/api/users?keyword=2002')->json('data');
        $this->assertSame(1, $byNo['total']);
        $this->assertSame('李娜', $byNo['list'][0]['username']);

        $byIdentity = $this->actingAs($admin)->getJson('/api/users?identity=supervisor&pageSize=50')->json('data');
        $this->assertTrue($byIdentity['total'] >= 1);
        $this->assertSame(['supervisor'], array_values(array_unique(array_column($byIdentity['list'], 'identity'))));
    }
}
