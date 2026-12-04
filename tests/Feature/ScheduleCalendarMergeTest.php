<?php

namespace Tests\Feature;

use App\Models\Schedule;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 排班日历（原排班管理）合并说明：
 *  - 日历接口返回每条排班的 id（供日历条目直接编辑/删除）
 *  - 日历接口用「排班日历」权限（menu:schedule），不再依赖已下线的 calendar 菜单
 */
class ScheduleCalendarMergeTest extends TestCase
{
    use RefreshDatabase;

    public function test_calendar_cells_include_id(): void
    {
        $admin = $this->adminUser();
        $user = User::factory()->create();
        $shift = Shift::factory()->create();
        $schedule = Schedule::factory()->create([
            'user_id' => $user->id,
            'shift_id' => $shift->id,
            'date' => $admin->created_at->format('Y-m-d'),
        ]);

        $res = $this->actingAs($admin)->getJson('/api/schedules/calendar?year='.$schedule->date->format('Y').'&month='.$schedule->date->format('n'));
        $res->assertOk()->assertJsonPath('code', 0);

        $day = collect($res->json('data.days'))->firstWhere('date', $schedule->date->format('Y-m-d'));
        $this->assertNotNull($day);
        $this->assertSame($schedule->id, $day['cells'][0]['id']);
        $this->assertSame($user->id, $day['cells'][0]['user_id']);
    }

    public function test_calendar_uses_schedule_menu_permission_not_calendar(): void
    {
        // 只授予「排班日历」权限、不授予 calendar 的用户，仍能访问日历接口
        $user = $this->grantMenus(User::factory()->create(), 'schedule');

        $this->actingAs($user)->getJson('/api/schedules/calendar')
            ->assertOk()
            ->assertJsonPath('code', 0);
    }

    public function test_calendar_still_rejects_user_without_schedule_permission(): void
    {
        $user = $this->staffUser();

        $this->actingAs($user)->getJson('/api/schedules/calendar')
            ->assertStatus(403)
            ->assertJsonPath('code', 1002);
    }
}
