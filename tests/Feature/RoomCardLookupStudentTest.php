<?php

namespace Tests\Feature;

use App\Models\Accommodation;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 房卡登记：按学号查在住人（lookupStudent），只依赖 card 菜单权限，不依赖住宿管理菜单权限。
 */
class RoomCardLookupStudentTest extends TestCase
{
    use RefreshDatabase;

    private function room(string $no): Room
    {
        return Room::create([
            'room_code' => 'RC'.fake()->unique()->numerify('####'),
            'room_no' => $no,
            'type' => 'dorm', 'beds' => 4,
        ]);
    }

    /** 只有房卡菜单权限、没有住宿管理菜单权限的人也能查 */
    public function test_lookup_student_works_with_only_card_menu_permission(): void
    {
        $room = $this->room('1003');
        Accommodation::create([
            'room_id' => $room->id, 'student_no' => '2026001', 'name' => '张三',
            'gender' => 'male', 'biz_type' => 'checkin', 'status' => 'living',
            'contact' => '13800000001', 'is_procedure_done' => true,
        ]);

        // 只授 card 权限，不授 accommodation
        $user = $this->grantMenus(User::factory()->create(), 'card');

        $res = $this->actingAs($user)->getJson('/api/room-cards/lookup-student?student_no=2026001');
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertSame($room->id, $res->json('data.room_id'));
        $this->assertSame('1003', $res->json('data.room_no'));
        $this->assertSame('2026001', $res->json('data.student_no'));
        $this->assertSame('张三', $res->json('data.name'));
        $this->assertSame('13800000001', $res->json('data.contact'));
    }

    /** 精确匹配：学号不存在或只部分匹配时不带出 */
    public function test_lookup_student_requires_exact_match(): void
    {
        $room = $this->room('1005');
        Accommodation::create([
            'room_id' => $room->id, 'student_no' => '2026001', 'name' => '李四',
            'gender' => 'female', 'biz_type' => 'checkin', 'status' => 'living',
            'is_procedure_done' => true,
        ]);
        $user = $this->adminUser();

        $this->actingAs($user)->getJson('/api/room-cards/lookup-student?student_no=202600')
            ->assertOk()->assertJsonPath('data', null);
        $this->actingAs($user)->getJson('/api/room-cards/lookup-student?student_no=')
            ->assertOk()->assertJsonPath('data', null);
    }

    /** 模糊联想：按学号片段返回候选列表，精确匹配排最前，排除已搬出 */
    public function test_lookup_students_fuzzy_returns_candidates(): void
    {
        $r1 = $this->room('1001');
        $r2 = $this->room('1002');
        $r3 = $this->room('1003');
        Accommodation::create([
            'room_id' => $r1->id, 'student_no' => '2026001', 'name' => '部分匹配',
            'gender' => 'male', 'biz_type' => 'checkin', 'status' => 'living',
            'contact' => '13800000001', 'is_procedure_done' => true,
        ]);
        Accommodation::create([
            'room_id' => $r2->id, 'student_no' => '20260012', 'name' => '精确匹配',
            'gender' => 'female', 'biz_type' => 'checkin', 'status' => 'living',
            'contact' => '13800000002', 'is_procedure_done' => true,
        ]);
        Accommodation::create([
            'room_id' => $r3->id, 'student_no' => '202600199', 'name' => '已搬出',
            'gender' => 'male', 'biz_type' => 'checkin', 'status' => 'moved_out',
            'is_procedure_done' => true,
        ]);

        // 只授 card 菜单权限，不授 accommodation
        $user = $this->grantMenus(User::factory()->create(), 'card');
        $res = $this->actingAs($user)->getJson('/api/room-cards/lookup-students?keyword=2026001');

        $res->assertOk()->assertJsonPath('code', 0);
        $data = $res->json('data');
        $this->assertCount(2, $data); // 排除已搬出的 202600199
        // 精确匹配 2026001 排最前
        $this->assertSame('2026001', $data[0]['student_no']);
        $this->assertSame('部分匹配', $data[0]['name']);
        $this->assertSame('1001', $data[0]['room_no']);
        $this->assertSame('13800000001', $data[0]['contact']);
        $this->assertSame('20260012', $data[1]['student_no']);

        // 空关键字返回空列表
        $this->actingAs($user)->getJson('/api/room-cards/lookup-students?keyword=')
            ->assertOk()->assertJsonPath('data', []);
    }

    /** 房卡借售登记的联系方式为选填，未填写也能保存 */
    public function test_borrow_and_resell_allow_empty_contact(): void
    {
        $room = $this->room('1008');
        $user = $this->grantMenus(User::factory()->create(), 'card');
        $common = [
            'happened_at' => '2026-12-22', 'room_id' => $room->id,
            'student_no' => '2026003', 'contact' => '',
        ];

        $this->actingAs($user)->postJson('/api/room-cards', $common + [
            'type' => 'borrow', 'total_card' => '是', 'name' => '赵六', 'is_returned' => false,
        ])->assertOk()->assertJsonPath('data.contact', null);

        $this->actingAs($user)->postJson('/api/room-cards', $common + [
            'type' => 'resell', 'pay_method' => 'wechat', 'quantity' => 1,
        ])->assertOk()->assertJsonPath('data.contact', null);
    }

    /** 已搬出的人不带出 */
    public function test_lookup_student_excludes_moved_out(): void
    {
        $room = $this->room('1007');
        Accommodation::create([
            'room_id' => $room->id, 'student_no' => '2026002', 'name' => '王五',
            'gender' => 'male', 'biz_type' => 'checkin', 'status' => 'moved_out',
            'is_procedure_done' => true,
        ]);
        $user = $this->adminUser();

        $this->actingAs($user)->getJson('/api/room-cards/lookup-student?student_no=2026002')
            ->assertOk()->assertJsonPath('data', null);
    }
}
