<?php

namespace Tests\Feature;

use App\Models\Accommodation;
use App\Models\Room;
use App\Models\Todo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HandoverPermissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_accommodation_permission_can_handover_and_room_beds_expose_no_handover_action(): void
    {
        $roomUser = $this->grantMenus($this->staffUser(), 'room');
        $room = Room::create(['room_code' => '301', 'room_no' => '301', 'type' => 'dorm', 'beds' => 4]);
        $acc = Accommodation::create(['room_id' => $room->id, 'student_no' => 'H1', 'name' => '交接学生', 'gender' => 'male', 'biz_type' => 'checkin', 'status' => 'living', 'is_procedure_done' => false, 'is_handed_over' => false]);
        $before = Todo::where('source_type', Accommodation::class)->where('source_id', $acc->id)->count();

        $this->actingAs($roomUser)->getJson("/api/rooms/{$room->id}/beds")->assertOk();
        $this->actingAs($roomUser)->postJson("/api/accommodations/{$acc->id}/handover")->assertJsonPath('code', 1002);
        $this->assertSame($before, Todo::where('source_type', Accommodation::class)->where('source_id', $acc->id)->count());
        $this->assertFalse($acc->fresh()->is_handed_over);

        $accUser = $this->grantMenus($this->staffUser(), 'accommodation');
        $this->actingAs($accUser)->postJson("/api/accommodations/{$acc->id}/handover")->assertOk();
        $this->assertTrue($acc->fresh()->is_handed_over);
        $this->actingAs($accUser)->postJson("/api/accommodations/{$acc->id}/handover")->assertJsonPath('code', 3002);
        $this->assertSame($before + 1, Todo::where('source_type', Accommodation::class)->where('source_id', $acc->id)->count(), '交接只能生成一条待办');
    }
}
