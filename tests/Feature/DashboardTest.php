<?php

namespace Tests\Feature;

use App\Enums\TodoStatus;
use App\Enums\TodoType;
use App\Models\Accommodation;
use App\Models\Leave;
use App\Models\Menu;
use App\Models\Schedule;
use App\Models\Todo;
use App\Models\TodoAssignee;
use App\Models\Shift;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_sign_info_reports_no_schedule(): void
    {
        $user = $this->staffUser();

        $this->actingAs($user)->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('data.sign_info.status', '今日无排班')
            ->assertJsonPath('data.sign_info.shift_name', '—');
    }

    public function test_sign_info_reports_leave(): void
    {
        $user = $this->staffUser();
        $shift = Shift::factory()->create();
        Schedule::factory()->leave()->create(['user_id' => $user->id, 'shift_id' => $shift->id]);

        $this->actingAs($user)->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('data.sign_info.status', '请假');
    }

    public function test_sign_info_reports_signed_out(): void
    {
        Carbon::setTestNow('2026-09-20 12:00:00');
        $user = $this->staffUser();
        $shift = Shift::factory()->create();
        Schedule::factory()->create(['user_id' => $user->id, 'shift_id' => $shift->id]);
        $this->actingAs($user)->postJson('/api/attendance/sign-in');
        $this->actingAs($user)->postJson('/api/attendance/sign-out', [
            'returned_cards' => 0, 'returned_keys' => 0, 'is_confirmed' => true,
        ]);

        $this->actingAs($user)->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('data.sign_info.status', '已签退')
            ->assertJsonPath('data.sign_info.check_in_at', '12:00:00');
    }

    public function test_quick_entries_filtered_by_menu_permission(): void
    {
        // 只勾「考勤统计」的普通员工：快速入口只剩考勤统计
        $user = $this->grantMenus(User::factory()->create(), 'attendance');

        $res = $this->actingAs($user)->getJson('/api/dashboard');

        $res->assertOk();
        $keys = collect($res->json('data.quick_entries'))->pluck('key');
        $this->assertSame(['attendance'], $keys->values()->all());
    }

    public function test_quick_entries_label_comes_from_menu_table(): void
    {
        // 唯一真源=menus 表：改表 label 后快捷入口同步变化；calendar 残留不再出现
        $user = $this->grantMenus(User::factory()->create(), ['attendance', 'schedule', 'calendar']);
        Menu::where('key', 'attendance')->update(['label' => '考勤统计-改', 'icon' => 'clock-new']);
        Menu::where('key', 'schedule')->update(['label' => '值班日历']);

        $entries = collect($this->actingAs($user)->getJson('/api/dashboard')->json('data.quick_entries'));

        $this->assertSame('考勤统计-改', $entries->firstWhere('key', 'attendance')['label']);
        $this->assertSame('clock-new', $entries->firstWhere('key', 'attendance')['icon']);
        $this->assertNull($entries->firstWhere('key', 'calendar')); // 残留 key 已下架
        $this->assertSame(1, $entries->where('label', '值班日历')->count()); // 只有一个值班日历
    }

    public function test_quick_entries_follow_menu_table_flags_for_new_modules(): void
    {
        $user = $this->grantMenus(User::factory()->create(), ['visitor', 'work-record']);

        $entries = collect($this->actingAs($user)->getJson('/api/dashboard')->assertOk()->json('data.quick_entries'));
        $this->assertSame(['visitor', 'work-record'], $entries->pluck('key')->all());

        Menu::where('key', 'visitor')->update(['is_quick_entry' => false, 'label' => '来访登记', 'icon' => 'user', 'sort' => 999]);
        Menu::where('key', 'work-record')->update(['label' => '值班工作', 'icon' => 'document']);

        $entries = collect($this->actingAs($user)->getJson('/api/dashboard')->assertOk()->json('data.quick_entries'));
        $this->assertSame(['work-record'], $entries->pluck('key')->all());
        $this->assertSame('值班工作', $entries->first()['label']);
        $this->assertSame('document', $entries->first()['icon']);
    }

    public function test_quick_entries_do_not_fail_before_quick_column_migration(): void
    {
        $user = $this->grantMenus(User::factory()->create(), ['room', 'visitor', 'work-record']);
        Schema::dropColumns('menus', ['is_quick_entry']);

        $res = $this->actingAs($user)->getJson('/api/dashboard');

        $res->assertOk();
        $this->assertSame(['room', 'visitor', 'work-record'], collect($res->json('data.quick_entries'))->pluck('key')->all());
    }

    public function test_room_is_included_as_a_quick_entry(): void
    {
        $user = $this->grantMenus(User::factory()->create(), ['room', 'visitor', 'work-record']);

        $entries = collect($this->actingAs($user)->getJson('/api/dashboard')->assertOk()->json('data.quick_entries'));

        $this->assertSame(['room', 'visitor', 'work-record'], $entries->pluck('key')->all());
    }

    public function test_quick_entries_show_pending_counts_for_open_modules_only(): void
    {
        $admin = $this->adminUser();
        // 住宿办理红点=未办理的住宿申请单（2026-12-31 起，交接待办已下线）
        \App\Models\AccommodationRequest::create(['type' => 'checkin', 'student_no' => 'S901', 'name' => '待办理', 'gender' => 'male', 'status' => 'pending']);
        \App\Models\AccommodationRequest::create(['type' => 'transfer', 'student_no' => 'S902', 'name' => '已办理', 'gender' => 'male', 'status' => 'processed']);
        $this->createTodo(TodoType::CARD_RETURN);
        $this->createTodo(TodoType::REPAIR);
        $this->createTodo(TodoType::REPAIR, ['status' => TodoStatus::COMPLETED, 'completed_at' => now()]);

        $entries = collect($this->actingAs($admin)->getJson('/api/dashboard')->assertOk()->json('data.quick_entries'))->keyBy('key');

        $this->assertSame(1, $entries['accommodation']['pending_count']);
        $this->assertSame(1, $entries['card']['pending_count']);
        $this->assertSame(1, $entries['repair']['pending_count']);
        $this->assertSame(0, $entries['attendance']['pending_count']);
    }

    public function test_menu_badge_counts_are_shared_by_users_with_menu_permission(): void
    {
        $staff = $this->grantMenus(User::factory()->create(), ['accommodation', 'card', 'repair']);
        $other = User::factory()->create();
        $this->createTodo(TodoType::REPAIR, ['user_id' => $other->id]);
        $this->createTodo(TodoType::CARD_RETURN); // 未指派给当前员工也计入菜单角标

        // 有菜单权限即可看到全部未完成数，不再只统计指派给自己的待办。
        $entries = collect($this->actingAs($staff)->getJson('/api/dashboard')->assertOk()->json('data.quick_entries'))->keyBy('key');
        $this->assertSame(1, $entries['repair']['pending_count']);
        $this->assertSame(1, $entries['card']['pending_count']);
        $this->assertSame(0, $entries['accommodation']['pending_count']);

        // 待办列表仍只展示指派给本人的数据，不能通过共享角标看到他人待办。
        $this->actingAs($staff)->getJson('/api/todos')->assertOk()->assertJsonCount(0, 'data.list');
    }

    public function test_quick_entry_without_menu_permission_is_not_returned(): void
    {
        $staff = $this->grantMenus(User::factory()->create(), 'attendance');
        $this->createTodo(TodoType::REPAIR);

        $entries = collect($this->actingAs($staff)->getJson('/api/dashboard')->assertOk()->json('data.quick_entries'));

        $this->assertSame(['attendance'], $entries->pluck('key')->all());
    }

    private function createTodo(TodoType $type, array $attributes = []): Todo
    {
        $todo = Todo::create(array_merge([
            'type' => $type,
            'title' => '角标测试',
            'status' => TodoStatus::PENDING,
            'source_type' => Todo::class,
            'source_id' => 1,
        ], $attributes));
        if (! empty($attributes['user_id'])) {
            TodoAssignee::create(['todo_id' => $todo->id, 'user_id' => $attributes['user_id']]);
        }

        return $todo;
    }

    public function test_duty_users_lists_today_duty_shift_members(): void
    {
        $dutyShift = Shift::factory()->duty()->create();
        $normalShift = Shift::factory()->create(['name' => '日班']);
        $dutyUser = User::factory()->create();
        $normalUser = User::factory()->create();

        Schedule::factory()->create(['user_id' => $dutyUser->id, 'shift_id' => $dutyShift->id]);
        Schedule::factory()->create(['user_id' => $normalUser->id, 'shift_id' => $normalShift->id]);

        $res = $this->actingAs($normalUser)->getJson('/api/dashboard');

        // 新口径：当天全部排班人员按班次分组展示（不挑班次类型）
        $groups = collect($res->json('data.duty_users'));
        $this->assertTrue($groups->count() >= 2);
        $names = $groups->pluck('users.*.name')->flatten();
        $this->assertContains($dutyUser->username, $names);
        $this->assertContains($normalUser->username, $names);
    }

    public function test_admin_stats_included_only_for_admin(): void
    {
        $admin = $this->adminUser();
        $staff = $this->staffUser();

        $this->actingAs($admin)->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonStructure(['data' => ['stats' => ['signed_count']]]);

        $this->actingAs($staff)->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('data.stats', null);
    }

    /** 侧边栏角标数据源：/api/me 的 pending_counts 与 /dashboard 角标同一口径（共享 MenuBadgeService） */
    public function test_me_exposes_pending_counts_for_sidebar_badges(): void
    {
        $admin = $this->adminUser();
        // 住宿办理红点=未办理的住宿申请单（2026-12-31 起，交接待办已下线）
        \App\Models\AccommodationRequest::create(['type' => 'checkin', 'student_no' => 'S900', 'name' => '待办理', 'gender' => 'male', 'status' => 'pending']);
        $this->createTodo(TodoType::CARD_RETURN);
        $this->createTodo(TodoType::REPAIR);
        $this->createTodo(TodoType::REPAIR, ['status' => TodoStatus::COMPLETED, 'completed_at' => now()]);

        $this->actingAs($admin)->getJson('/api/me')->assertOk()
            ->assertJsonPath('data.pending_counts.accommodation', 1)
            ->assertJsonPath('data.pending_counts.card', 1)
            ->assertJsonPath('data.pending_counts.repair', 1);
    }

    /** 请假列表红点：待审批单数挂主管/管理员角标，工作人员恒为 0（2026-12-31） */
    public function test_leave_badge_counts_pending_requests_for_admin_and_supervisor_only(): void
    {
        $staff = $this->grantMenus($this->staffUser(), 'leave');
        $supervisor = $this->grantMenus(User::factory()->supervisor()->create(), 'leave');
        $admin = $this->adminUser();
        $applicant = User::factory()->create();

        $makeLeave = fn (string $status) => Leave::create([
            'user_id' => $applicant->id,
            'applied_at' => now(),
            'type' => 'personal',
            'reason' => '家中有事',
            'start_date' => '2026-12-10',
            'end_date' => '2026-12-11',
            'approve_status' => $status,
        ]);
        $makeLeave('pending');
        $makeLeave('pending');
        $makeLeave('approved'); // 已审批不计入
        $makeLeave('rejected'); // 已拒绝不计入

        // 主管/管理员：红点=待审批申请单数
        $this->actingAs($admin)->getJson('/api/me')->assertOk()
            ->assertJsonPath('data.pending_counts.leave', 2);
        $this->actingAs($supervisor)->getJson('/api/me')->assertOk()
            ->assertJsonPath('data.pending_counts.leave', 2);

        // 工作人员：不挂审批红点
        $this->actingAs($staff)->getJson('/api/me')->assertOk()
            ->assertJsonPath('data.pending_counts.leave', 0);
    }

    /** 首屏一次取足待办：/dashboard 支持 todo_size，避免前端二次拉 /todos 造成瀑布延迟 */
    public function test_dashboard_accepts_todo_size_for_first_paint(): void
    {
        $admin = $this->adminUser();
        for ($i = 0; $i < 6; $i++) {
            $this->createTodo(TodoType::REPAIR, ['title' => "待办{$i}"]);
        }

        // 不传参：沿用历史默认值 3（兼容既有调用方与旧前端）
        $default = $this->actingAs($admin)->getJson('/api/dashboard')->assertOk();
        $this->assertSame(3, $default->json('data.todos.size'));
        $this->assertCount(3, $default->json('data.todos.list'));
        $this->assertSame(6, $default->json('data.todos.total'));

        // 首屏按卡片高度传入：一次返回足量待办，无需再调 /todos
        $sized = $this->actingAs($admin)->getJson('/api/dashboard?todo_size=6')->assertOk();
        $this->assertSame(6, $sized->json('data.todos.size'));
        $this->assertCount(6, $sized->json('data.todos.list'));
        $this->assertSame(1, $sized->json('data.todos.pages'));
        $this->assertSame(6, $sized->json('data.todos.total'));

        // 上下限与 /todos 一致（1~20），防止超大值拖垮首屏
        $this->assertSame(20, $this->actingAs($admin)->getJson('/api/dashboard?todo_size=999')
            ->assertOk()->json('data.todos.size'));
        $min = $this->actingAs($admin)->getJson('/api/dashboard?todo_size=0')->assertOk();
        $this->assertSame(1, $min->json('data.todos.size'));
        $this->assertCount(1, $min->json('data.todos.list'));
    }
}
