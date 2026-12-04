<?php

namespace Tests\Feature;

use App\Models\Room;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 住宿登记新增字段：护照号 / 国籍（选填，落库 + 回显 + 导出） */
class AccommodationPassportTest extends TestCase
{
    use RefreshDatabase;

    private function dorm(): Room
    {
        return Room::create([
            'room_code' => 'P'.random_int(1000, 9999),
            'room_no' => '201',
            'type' => 'dorm',
            'beds' => 4,
        ]);
    }

    /** 入住时提交护照号/国籍 → 落库且接口回显 */
    public function test_checkin_persists_and_returns_passport_and_nationality(): void
    {
        $room = $this->dorm();
        $admin = $this->adminUser();

        $res = $this->actingAs($admin)->postJson('/api/accommodations', [
            'room_id' => $room->id,
            'student_no' => 'F001',
            'name' => '外籍学生',
            'passport_no' => 'E12345678',
            'nationality' => '新加坡',
            'gender' => 'female',
            'biz_type' => 'checkin',
            'check_in_at' => '2026-11-23',
        ])->assertOk();

        $res->assertJsonPath('data.passport_no', 'E12345678')
            ->assertJsonPath('data.nationality', '新加坡');

        $this->assertDatabaseHas('accommodations', [
            'student_no' => 'F001',
            'passport_no' => 'E12345678',
            'nationality' => '新加坡',
        ]);
    }

    /** 选填：不传两个字段也能保存 */
    public function test_passport_fields_are_optional(): void
    {
        $room = $this->dorm();
        $admin = $this->adminUser();

        $this->actingAs($admin)->postJson('/api/accommodations', [
            'room_id' => $room->id,
            'student_no' => 'C001',
            'name' => '本地学生',
            'gender' => 'male',
            'biz_type' => 'checkin',
            'check_in_at' => '2026-11-23',
        ])->assertOk()->assertJsonPath('data.passport_no', null);
    }

    /** 编辑可更新两个字段 */
    public function test_update_changes_passport_and_nationality(): void
    {
        $room = $this->dorm();
        $admin = $this->adminUser();

        $id = $this->actingAs($admin)->postJson('/api/accommodations', [
            'room_id' => $room->id,
            'student_no' => 'E002',
            'name' => '学生二',
            'passport_no' => 'OLD111',
            'nationality' => '旧国籍',
            'gender' => 'male',
            'biz_type' => 'checkin',
            'check_in_at' => '2026-11-23',
        ])->assertOk()->json('data.id');

        $this->actingAs($admin)->putJson('/api/accommodations/'.$id, [
            'room_id' => $room->id,
            'student_no' => 'E002',
            'name' => '学生二',
            'passport_no' => 'NEW222',
            'nationality' => '日本',
            'gender' => 'male',
            'biz_type' => 'checkin',
            'check_in_at' => '2026-11-23',
        ])->assertOk()->assertJsonPath('data.passport_no', 'NEW222')
            ->assertJsonPath('data.nationality', '日本');

        $this->assertDatabaseHas('accommodations', [
            'id' => $id, 'passport_no' => 'NEW222', 'nationality' => '日本',
        ]);
    }
}
