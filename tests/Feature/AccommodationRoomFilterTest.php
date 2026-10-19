<?php

namespace Tests\Feature;

use App\Models\Room;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 住宿管理房间来源（需求 §5.2）：住宿业务只面向 type=dorm 的宿舍房源，
 * 库房/厨房/晾衣间/办公室等不得出现在住宿管理列表与房间下拉。
 */
class AccommodationRoomFilterTest extends TestCase
{
    use RefreshDatabase;

    private function seedRooms(): array
    {
        $dorm = Room::create(['room_code' => 'A101', 'room_no' => '101', 'type' => 'dorm', 'beds' => 4]);
        $warehouse = Room::create(['room_code' => 'W1133', 'room_no' => '1133', 'type' => 'warehouse', 'beds' => 0]);
        Room::create(['room_code' => 'K001', 'room_no' => 'B1 厨房', 'type' => 'kitchen', 'beds' => 0]);

        return [$dorm, $warehouse];
    }

    /** 住宿管理房间列表只出宿舍 */
    public function test_accommodation_index_only_lists_dorm_rooms(): void
    {
        [$dorm, $warehouse] = $this->seedRooms();
        $admin = $this->adminUser();

        $res = $this->actingAs($admin)->getJson('/api/accommodations');

        $res->assertOk()->assertJsonPath('code', 0);
        $ids = array_column($res->json('data.list'), 'id');
        $this->assertSame([$dorm->id], $ids, '库房等非宿舍房源不应出现在住宿管理');
    }

    /** 房间下拉接口：不带 type 时全量，type=dorm 只出宿舍（供住宿/房卡表单用） */
    public function test_rooms_all_supports_type_filter(): void
    {
        [$dorm, $warehouse] = $this->seedRooms();
        $admin = $this->adminUser();

        $all = $this->actingAs($admin)->getJson('/api/rooms/all');
        $this->assertCount(3, $all->json('data'));

        $dorms = $this->actingAs($admin)->getJson('/api/rooms/all?type=dorm');
        $dorms->assertOk();
        $ids = array_column($dorms->json('data'), 'id');
        $this->assertSame([$dorm->id], $ids);
    }
}
