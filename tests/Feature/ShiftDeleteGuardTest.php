<?php

namespace Tests\Feature;

use App\Models\Schedule;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 班次删除防护 + 悬空班次排班容错（2026-12-31 线上 500 复现：班次被删后排班仍引用，/me/center 500） */
class ShiftDeleteGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_cannot_delete_shift_referenced_by_future_schedules(): void
    {
        $admin = $this->adminUser();
        $shift = Shift::factory()->create();
        Schedule::factory()->create([
            'user_id' => User::factory()->create()->id,
            'shift_id' => $shift->id,
            'date' => now()->toDateString(),
        ]);

        $this->actingAs($admin)->deleteJson("/api/shifts/{$shift->id}")
            ->assertOk()
            ->assertJsonPath('code', 1002)
            ->assertJsonPath('message', '该班次还有 1 条今天及以后的排班引用，请先调整这些排班后再删除');

        $this->assertDatabaseHas('shifts', ['id' => $shift->id, 'deleted_at' => null]);
    }

    public function test_can_delete_shift_referenced_only_by_past_schedules(): void
    {
        $admin = $this->adminUser();
        $shift = Shift::factory()->create();
        Schedule::factory()->create([
            'user_id' => User::factory()->create()->id,
            'shift_id' => $shift->id,
            'date' => now()->subDays(3)->toDateString(),
        ]);

        $this->actingAs($admin)->deleteJson("/api/shifts/{$shift->id}")
            ->assertOk()->assertJsonPath('code', 0);

        $this->assertSoftDeleted('shifts', ['id' => $shift->id]);
    }

    public function test_me_center_survives_schedule_with_soft_deleted_shift(): void
    {
        // 线上场景复现：排班引用的班次被软删，with('shift') 返回 null，/me/center 不得 500
        $me = $this->staffUser();
        $shift = Shift::factory()->create();
        Schedule::factory()->create(['user_id' => $me->id, 'shift_id' => $shift->id, 'date' => now()->subDays(2)->toDateString()]);
        $shift->delete();

        $this->actingAs($me)->getJson('/api/me/center')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.attendance.expected', 1);
    }
}
