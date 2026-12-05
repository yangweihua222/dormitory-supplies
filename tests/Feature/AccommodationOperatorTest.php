<?php

namespace Tests\Feature;

use App\Models\Accommodation;
use App\Models\Room;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 操作人统一口径：谁操作这条数据，操作人就是当前系统登录人（忽略客户端/Excel 传值）。 */
class AccommodationOperatorTest extends TestCase
{
    use RefreshDatabase;

    private function room(string $no, int $beds = 4): Room
    {
        return Room::create([
            'room_code' => $no, 'room_no' => $no, 'type' => 'dorm', 'beds' => $beds,
            'floor' => 3, 'gender' => '男', 'dorm_type' => '学生宿舍',
        ]);
    }

    public function test_store_records_current_user_ignoring_payload(): void
    {
        $admin = $this->adminUser();
        $room = $this->room('1001');

        $res = $this->actingAs($admin)->postJson('/api/accommodations', [
            'room_id' => $room->id, 'student_no' => 'OP1', 'name' => '入住人',
            'gender' => 'male', 'biz_type' => 'checkin', 'check_in_at' => '2026-09-01',
            'created_by_name' => '伪造操作人',
        ]);
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertDatabaseHas('accommodations', [
            'id' => $res->json('data.id'), 'created_by_name' => $admin->username,
        ]);
    }

    public function test_update_records_current_user(): void
    {
        $admin = $this->adminUser();
        $room = $this->room('1002');
        $a = Accommodation::create([
            'room_id' => $room->id, 'student_no' => 'OP2', 'name' => '编辑人',
            'gender' => 'male', 'biz_type' => 'checkin', 'status' => 'living',
            'created_by_name' => '原操作人',
        ]);

        $res = $this->actingAs($admin)->putJson("/api/accommodations/{$a->id}", [
            'room_id' => $room->id, 'student_no' => 'OP2', 'name' => '编辑人',
            'gender' => 'male', 'biz_type' => 'checkin', 'check_in_at' => '2026-09-01',
            'created_by_name' => '再次伪造',
        ]);
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertDatabaseHas('accommodations', ['id' => $a->id, 'created_by_name' => $admin->username]);
    }

    public function test_transfer_records_current_user_on_both_records(): void
    {
        $admin = $this->adminUser();
        $r1 = $this->room('1003');
        $r2 = $this->room('1004');
        $a = Accommodation::create([
            'room_id' => $r1->id, 'student_no' => 'OP3', 'name' => '调宿人',
            'gender' => 'male', 'biz_type' => 'checkin', 'status' => 'living',
            'created_by_name' => '导入人',
        ]);

        $res = $this->actingAs($admin)->postJson("/api/accommodations/{$a->id}/transfer", [
            'room_id' => $r2->id, 'check_in_at' => '2026-09-01', 'bed_no' => 2,
        ]);
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertDatabaseHas('accommodations', ['id' => $a->id, 'created_by_name' => $admin->username]);
        $this->assertDatabaseHas('accommodations', [
            'id' => $res->json('data.id'), 'created_by_name' => $admin->username,
        ]);
    }

    public function test_checkout_records_current_user(): void
    {
        $admin = $this->adminUser();
        $room = $this->room('1005');
        $a = Accommodation::create([
            'room_id' => $room->id, 'student_no' => 'OP4', 'name' => '退宿人',
            'gender' => 'male', 'biz_type' => 'checkin', 'status' => 'living',
            'created_by_name' => '原操作人',
        ]);

        $res = $this->actingAs($admin)->postJson("/api/accommodations/{$a->id}/checkout", [
            'check_out_at' => '2026-10-01',
        ]);
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertDatabaseHas('accommodations', ['id' => $a->id, 'created_by_name' => $admin->username]);
    }

    public function test_handover_records_current_user(): void
    {
        $admin = $this->adminUser();
        $room = $this->room('1006');
        $a = Accommodation::create([
            'room_id' => $room->id, 'student_no' => 'OP5', 'name' => '交接人',
            'gender' => 'male', 'biz_type' => 'checkin', 'status' => 'living',
            'is_procedure_done' => false, 'created_by_name' => '原操作人',
        ]);

        $res = $this->actingAs($admin)->postJson("/api/accommodations/{$a->id}/handover");
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertDatabaseHas('accommodations', ['id' => $a->id, 'created_by_name' => $admin->username]);
    }
}
