<?php

namespace Tests\Feature;

use App\Models\Holiday;
use App\Models\Schedule;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 值班日历寒暑假：列表所有人可查看（需 menu:schedule），增删改仅管理员，
 * 日历标注假期但不影响手动排班；假期模型作用域供后续自动排班过滤复用。
 */
class HolidayScheduleTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_crud_holidays(): void
    {
        $admin = $this->adminUser();

        $created = $this->actingAs($admin)->postJson('/api/holidays', [
            'name' => '寒假',
            'start_date' => '2027-01-15',
            'end_date' => '2027-02-28',
        ])->assertOk()->assertJsonPath('code', 0);
        $id = $created->json('data.id');

        $this->actingAs($admin)->getJson('/api/holidays')
            ->assertOk()
            ->assertJsonPath('data.0.name', '寒假')
            ->assertJsonPath('data.0.start_date', '2027-01-15')
            ->assertJsonPath('data.0.end_date', '2027-02-28');

        $this->actingAs($admin)->putJson("/api/holidays/{$id}", [
            'name' => '寒假调整',
            'start_date' => '2027-01-20',
            'end_date' => '2027-02-25',
        ])->assertOk()->assertJsonPath('data.name', '寒假调整');

        // 结束日期早于开始日期时拒绝
        $this->actingAs($admin)->postJson('/api/holidays', [
            'name' => '错误区间',
            'start_date' => '2027-07-10',
            'end_date' => '2027-07-01',
        ])->assertStatus(422);

        $this->actingAs($admin)->deleteJson("/api/holidays/{$id}")
            ->assertOk();
        $this->assertDatabaseMissing('holidays', ['id' => $id]);
    }

    public function test_staff_with_schedule_menu_can_view_but_not_modify_holidays(): void
    {
        $staff = $this->grantMenus($this->staffUser(), 'schedule');
        $holiday = Holiday::create([
            'name' => '暑假',
            'start_date' => '2027-07-01',
            'end_date' => '2027-08-31',
        ]);

        $this->actingAs($staff)->getJson('/api/holidays')
            ->assertOk()
            ->assertJsonPath('data.0.name', '暑假');

        $this->actingAs($staff)->postJson('/api/holidays', [
            'name' => '非法新增',
            'start_date' => '2027-07-01',
            'end_date' => '2027-07-05',
        ])->assertOk()->assertJsonPath('code', 1002);

        $this->actingAs($staff)->putJson("/api/holidays/{$holiday->id}", [
            'name' => '非法修改',
            'start_date' => '2027-07-01',
            'end_date' => '2027-07-05',
        ])->assertOk()->assertJsonPath('code', 1002);

        $this->actingAs($staff)->deleteJson("/api/holidays/{$holiday->id}")
            ->assertOk()->assertJsonPath('code', 1002);
        $this->assertDatabaseHas('holidays', ['id' => $holiday->id]);
    }

    public function test_calendar_marks_holidays_without_filtering_manual_schedules(): void
    {
        $admin = $this->adminUser();
        $user = User::factory()->create();
        $shift = Shift::factory()->create();

        Holiday::create([
            'name' => '寒假',
            'start_date' => '2027-01-10',
            'end_date' => '2027-01-20',
        ]);
        $schedule = Schedule::factory()->create([
            'user_id' => $user->id,
            'shift_id' => $shift->id,
            'date' => '2027-01-15',
        ]);

        $res = $this->actingAs($admin)->getJson('/api/schedules/calendar?year=2027&month=1')
            ->assertOk()->assertJsonPath('code', 0);

        $this->assertSame('寒假', $res->json('data.holidays.0.name'));
        $day = collect($res->json('data.days'))->firstWhere('date', '2027-01-15');
        $this->assertSame('寒假', $day['holiday']);
        $this->assertCount(1, $day['cells'], '手动排班不受假期过滤');
        $this->assertSame($schedule->id, $day['cells'][0]['id']);

        $outside = collect($res->json('data.days'))->firstWhere('date', '2027-01-21');
        $this->assertNull($outside['holiday']);

        // 后续自动排班过滤可复用的模型能力
        $this->assertSame(1, Holiday::overlapping('2027-01-14', '2027-01-16')->count());
        $this->assertTrue(Holiday::first()->containsDate('2027-01-15'));
        $this->assertFalse(Holiday::first()->containsDate('2027-01-21'));
    }

    public function test_holidays_require_schedule_menu(): void
    {
        $this->actingAs($this->staffUser())
            ->getJson('/api/holidays')
            ->assertStatus(403)
            ->assertJsonPath('code', 1002);
    }
}
