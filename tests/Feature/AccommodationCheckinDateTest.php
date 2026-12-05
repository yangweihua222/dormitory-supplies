<?php

namespace Tests\Feature;

use App\Models\Room;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 安排入住：入住时间默认留空，允许不填即可保存 */
class AccommodationCheckinDateTest extends TestCase
{
    use RefreshDatabase;

    public function test_checkin_allows_empty_check_in_at(): void
    {
        $room = Room::create([
            'room_code' => 'D'.random_int(1000, 9999),
            'room_no' => '501',
            'type' => 'dorm',
            'beds' => 4,
        ]);
        $admin = $this->adminUser();

        $res = $this->actingAs($admin)->postJson('/api/accommodations', [
            'room_id' => $room->id,
            'student_no' => 'S-DATE-1',
            'name' => '无入住日期',
            'gender' => 'male',
            'biz_type' => 'checkin',
            'check_in_at' => null,
        ]);

        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertDatabaseHas('accommodations', [
            'student_no' => 'S-DATE-1',
            'room_id' => $room->id,
            'check_in_at' => null,
        ]);
    }
}
