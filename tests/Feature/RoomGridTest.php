<?php

namespace Tests\Feature;

use App\Models\Accommodation;
use App\Models\Room;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 房源网格化：grid 接口（楼层分组 + 三态 + 统计）、beds 接口（床位住谁）、新字段 CRUD。
 */
class RoomGridTest extends TestCase
{
    use RefreshDatabase;

    private function room(array $attrs = []): Room
    {
        return Room::create(array_merge([
            'room_code' => 'R'.fake()->unique()->numerify('####'),
            'room_no' => fake()->unique()->numerify('###'),
            'type' => 'dorm', 'beds' => 4,
            'floor' => 3, 'gender' => '男', 'dorm_type' => '学生宿舍',
        ], $attrs));
    }

    private function living(Room $room, string $name, ?int $bedNo = null): Accommodation
    {
        return Accommodation::create([
            'room_id' => $room->id,
            'student_no' => fake()->unique()->numerify('######'),
            'name' => $name,
            'gender' => 'male',
            'biz_type' => 'checkin',
            'status' => 'living',
            'bed_no' => $bedNo,
        ]);
    }

    public function test_grid_groups_by_floor_and_computes_three_states(): void
    {
        $admin = $this->adminUser();
        $empty = $this->room(['room_no' => '301', 'beds' => 4]);
        $partial = $this->room(['room_no' => '302', 'beds' => 4]);
        $this->living($partial, '学生甲');
        $full = $this->room(['room_no' => '303', 'beds' => 2]);
        $this->living($full, '学生乙');
        $this->living($full, '学生丙');
        // 宿舍类型不影响三态计算（任意类型、0 入住 → 空房）
        $this->room(['room_no' => '304', 'dorm_type' => '晾衣室', 'beds' => 4]);

        $res = $this->actingAs($admin)->getJson('/api/rooms/grid');
        $res->assertOk()->assertJsonPath('code', 0);

        $rooms = collect($res->json('data.rooms'))->keyBy('room_no');
        $this->assertSame('empty', $rooms['301']['state']);
        $this->assertSame('partial', $rooms['302']['state']);
        $this->assertSame(1, $rooms['302']['occupied']);
        $this->assertSame('full', $rooms['303']['state']);
        $this->assertSame('empty', $rooms['304']['state']);
        $this->assertArrayNotHasKey('disabled', $rooms['304']);

        // 楼层分组：都在 3 层
        $floors = $res->json('data.floors');
        $this->assertCount(1, $floors);
        $this->assertSame(3, $floors[0]['floor']);
        $this->assertCount(4, $floors[0]['rooms']);

        // 统计（三态，无 disabled）
        $stats = $res->json('data.stats');
        $this->assertSame(4, $stats['total']);
        $this->assertSame(2, $stats['empty']);
        $this->assertSame(1, $stats['partial']);
        $this->assertSame(1, $stats['full']);
        $this->assertArrayNotHasKey('disabled', $stats);
    }

    public function test_grid_filter_by_state_and_floor(): void
    {
        $admin = $this->adminUser();
        $this->room(['room_no' => '301', 'floor' => 3]);
        $this->room(['room_no' => '401', 'floor' => 4, 'beds' => 2]);
        $r = $this->room(['room_no' => '402', 'floor' => 4]);
        $this->living($r, '学生丁'); // partial

        $byState = $this->actingAs($admin)->getJson('/api/rooms/grid?state=partial');
        $byState->assertOk();
        $this->assertCount(1, $byState->json('data.rooms'));
        $this->assertSame('402', $byState->json('data.rooms.0.room_no'));

        $byFloor = $this->actingAs($admin)->getJson('/api/rooms/grid?floor=4');
        $byFloor->assertOk();
        $this->assertCount(2, $byFloor->json('data.rooms'));
    }

    public function test_beds_endpoint_lists_students_by_bed_no(): void
    {
        $admin = $this->adminUser();
        $room = $this->room(['room_no' => '302', 'beds' => 4]);
        $this->living($room, '张三', 1);
        $this->living($room, '李四', 3);

        $res = $this->actingAs($admin)->getJson("/api/rooms/{$room->id}/beds");
        $res->assertOk()->assertJsonPath('code', 0);
        $list = $res->json('data.bed_list');

        $this->assertCount(4, $list);
        $this->assertTrue($list[0]['occupied']);
        $this->assertSame('张三', $list[0]['student']['name']);
        $this->assertSame('待入住', $list[0]['student']['stay_status_label']); // 床位窗显示住宿状态（派生默认待入住）
        $this->assertFalse($list[1]['occupied']);
        $this->assertSame('李四', $list[2]['student']['name']);
        $this->assertSame(2, $res->json('data.occupied'));
    }

    public function test_beds_endpoint_fallback_when_bed_no_missing(): void
    {
        $admin = $this->adminUser();
        $room = $this->room(['room_no' => '305', 'beds' => 2]);
        $this->living($room, '王五'); // bed_no 为空（历史数据）

        $res = $this->actingAs($admin)->getJson("/api/rooms/{$room->id}/beds");
        $res->assertOk();
        $list = $res->json('data.bed_list');
        $this->assertSame('王五', $list[0]['student']['name']); // 顺序占位到 1 号床
    }

    public function test_room_store_and_update_persist_grid_fields(): void
    {
        $admin = $this->adminUser();
        // 表单可填列按 xlsx；修改人/修改时间不传，由系统自动录入；room_code/type/家具/备注前端不维护
        $payload = [
            'room_no' => '999', 'beds' => 6,
            'gender' => '女', 'dorm_type' => '留学生2人间', 'floor' => 9,
            'lodging_standard' => 15000, 'area' => 32.5, 'extended_bed' => true,
            'updated_by_name' => '伪造修改人', // 后端应忽略，强制取登录用户
        ];
        $res = $this->actingAs($admin)->postJson('/api/rooms', $payload);
        $res->assertOk()->assertJsonPath('code', 0);
        $id = $res->json('data.id');

        // room_code 自动取 room_no，type 固定 dorm，修改人=登录用户 username
        $this->assertDatabaseHas('rooms', [
            'id' => $id, 'room_code' => '999', 'room_no' => '999', 'type' => 'dorm',
            'gender' => '女', 'dorm_type' => '留学生2人间',
            'floor' => 9, 'extended_bed' => 1, 'updated_by_name' => $admin->username,
        ]);

        $this->actingAs($admin)->putJson("/api/rooms/{$id}", array_merge($payload, ['floor' => 10, 'dorm_type' => '奖学金宿舍']))
            ->assertOk()->assertJsonPath('code', 0);
        $this->assertDatabaseHas('rooms', ['id' => $id, 'floor' => 10, 'dorm_type' => '奖学金宿舍']);
    }

    public function test_room_no_is_required_and_unique_within_same_floor(): void
    {
        $admin = $this->adminUser();
        $this->room(['room_no' => '888', 'floor' => 3]);

        // 房间号必填
        $r1 = $this->actingAs($admin)->postJson('/api/rooms', ['beds' => 4]);
        $r1->assertStatus(422);
        $this->assertArrayHasKey('room_no', $r1->json('data.errors'));

        // 同楼层同号 → 拒绝
        $r2 = $this->actingAs($admin)->postJson('/api/rooms', ['room_no' => '888', 'floor' => 3, 'beds' => 4]);
        $r2->assertStatus(422);
        $this->assertArrayHasKey('room_no', $r2->json('data.errors'));

        // 不同楼层同号 → 允许（用户口径：楼层 + 房间号 才唯一）
        $r3 = $this->actingAs($admin)->postJson('/api/rooms', ['room_no' => '888', 'floor' => 4, 'beds' => 4]);
        $r3->assertOk()->assertJsonPath('code', 0);
    }

    public function test_soft_deleted_room_no_can_be_reused(): void
    {
        $admin = $this->adminUser();
        $old = $this->room(['room_no' => '344', 'room_code' => '344', 'floor' => 3]);
        $this->actingAs($admin)->deleteJson("/api/rooms/{$old->id}")->assertOk()->assertJsonPath('code', 0);

        // 旧库 room_code 唯一索引未删时软删记录仍占 room_code='344'；
        // 代码层在写入前改写其 room_code 释放唯一键，重建不应再 500（Duplicate entry）
        $res = $this->actingAs($admin)->postJson('/api/rooms', ['room_no' => '344', 'floor' => 3, 'beds' => 4]);
        $res->assertOk()->assertJsonPath('code', 0);
        $newId = $res->json('data.id');
        $this->assertDatabaseHas('rooms', ['id' => $newId, 'room_no' => '344', 'room_code' => '344', 'floor' => 3]);
        // 软删记录的 room_code 已改写为带 id 占位值，不再占用 '344'
        $this->assertDatabaseHas('rooms', ['id' => $old->id, 'room_code' => '344#del'.$old->id, 'floor' => 3]);
    }

    public function test_floor_is_required(): void
    {
        $admin = $this->adminUser();
        $res = $this->actingAs($admin)->postJson('/api/rooms', ['room_no' => '700', 'beds' => 4]);
        $res->assertStatus(422);
        $this->assertArrayHasKey('floor', $res->json('data.errors'));
    }

    public function test_options_expose_grid_filters(): void
    {
        $admin = $this->adminUser();
        $this->room(['dorm_type' => '学生宿舍', 'floor' => 3]);
        $this->room(['dorm_type' => '留学生2人间', 'floor' => 5]);

        $res = $this->actingAs($admin)->getJson('/api/rooms/options');
        $res->assertOk();
        $this->assertContains('男', $res->json('data.genders'));
        $this->assertContains('学生宿舍', $res->json('data.dorm_types'));
        $this->assertContains(3, $res->json('data.floors'));
    }

    public function test_all_exposes_dorm_type_and_lodging_standard_for_checkin_autofill(): void
    {
        $admin = $this->adminUser();
        $this->room(['room_no' => '601', 'floor' => 6, 'dorm_type' => '奖学金宿舍', 'lodging_standard' => 12000]);

        $res = $this->actingAs($admin)->getJson('/api/rooms/all?type=dorm');
        $res->assertOk()->assertJsonPath('code', 0);
        $room = collect($res->json('data'))->firstWhere('room_no', '601');
        $this->assertSame('奖学金宿舍', $room['dorm_type']);      // 房间类型带出
        $this->assertSame(6, $room['floor']);                      // 楼层筛选
        $this->assertNotNull($room['lodging_standard']);           // 床位标准带出
    }
}
