<?php

namespace Tests\Feature;

use App\Models\Menu;
use App\Models\Schedule;
use App\Models\Shift;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        Menu::where('key', 'schedule')->update(['label' => '排班日历']);

        $entries = collect($this->actingAs($user)->getJson('/api/dashboard')->json('data.quick_entries'));

        $this->assertSame('考勤统计-改', $entries->firstWhere('key', 'attendance')['label']);
        $this->assertSame('clock-new', $entries->firstWhere('key', 'attendance')['icon']);
        $this->assertNull($entries->firstWhere('key', 'calendar')); // 残留 key 已下架
        $this->assertSame(1, $entries->where('label', '排班日历')->count()); // 只有一个排班日历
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
            ->assertJsonStructure(['data' => ['stats' => ['handover_total', 'handover_done', 'handover_rate', 'signed_count']]]);

        $this->actingAs($staff)->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('data.stats', null);
    }

    /** 交接统计口径=值班日志交接：住宿交接待办不计入 adminStats 与当月交接 */
    public function test_handover_stats_exclude_accommodation_source(): void
    {
        $admin = $this->adminUser();

        // 值班日志交接 1 条（已完成）+ 住宿交接 1 条（未完成）
        \App\Models\Todo::create(['type' => \App\Enums\TodoType::HANDOVER, 'title' => '值班交接',
            'status' => \App\Enums\TodoStatus::COMPLETED, 'completed_at' => now(),
            'source_type' => \App\Models\DutyLog::class, 'source_id' => 1, 'created_by' => $admin->id]);
        \App\Models\Todo::create(['type' => \App\Enums\TodoType::HANDOVER, 'title' => '住宿交接',
            'status' => \App\Enums\TodoStatus::PENDING,
            'source_type' => \App\Models\Accommodation::class, 'source_id' => 1, 'created_by' => $admin->id]);
        // 超时提醒待办：自身注明「本条不计入交接链路」，同样不计入
        \App\Models\Todo::create(['type' => \App\Enums\TodoType::HANDOVER_OVERDUE, 'title' => '超时提醒',
            'status' => \App\Enums\TodoStatus::PENDING,
            'source_type' => \App\Models\DutyLog::class, 'source_id' => 1, 'created_by' => $admin->id]);

        $res = $this->actingAs($admin)->getJson('/api/dashboard')->assertOk();
        $this->assertSame(1, $res->json('data.stats.handover_total'), '住宿交接不计入交接总数');
        $this->assertSame(1, $res->json('data.stats.handover_done'));
        $this->assertSame(1, $res->json('data.todos.month_handover'), '当月交接只算值班日志交接');
    }
}
