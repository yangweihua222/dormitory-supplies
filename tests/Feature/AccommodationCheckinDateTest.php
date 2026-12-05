<?php

namespace Tests\Feature;

use App\Models\Room;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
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

    /** 库尚未执行 stay_status 迁移时，安排入住仍可保存（代码层容错过滤缺失列），不会 500 */
    public function test_checkin_tolerates_missing_stay_status_column(): void
    {
        $room = Room::create([
            'room_code' => 'D'.random_int(1000, 9999),
            'room_no' => '502',
            'type' => 'dorm',
            'beds' => 4,
        ]);
        $admin = $this->adminUser();

        if (Schema::hasColumn('accommodations', 'stay_status')) {
            Schema::table('accommodations', fn ($t) => $t->dropColumn('stay_status'));
        }

        $res = $this->actingAs($admin)->postJson('/api/accommodations', [
            'room_id' => $room->id,
            'student_no' => 'S-DATE-2',
            'name' => '缺列容错',
            'gender' => 'female',
            'biz_type' => 'checkin',
            'check_in_at' => '2026-12-01',
            'stay_status' => 'pending_checkin',
        ]);

        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertDatabaseHas('accommodations', [
            'student_no' => 'S-DATE-2',
            'room_id' => $room->id,
        ]);
    }
}
