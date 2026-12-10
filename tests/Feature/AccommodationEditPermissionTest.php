<?php

namespace Tests\Feature;

use App\Models\Accommodation;
use App\Models\Room;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccommodationEditPermissionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 真实库口径：1004/1005/1006/1007 有「住宿办理」菜单但没有「房源管理」菜单。
     * 打开住宿编辑弹窗会连带请求房间/楼层/床位字典，这些接口应只校验登录，
     * 否则弹窗会弹出「无该菜单权限」且床位下拉为空。
     */
    public function test_edit_dialog_dictionaries_require_only_login(): void
    {
        $room = Room::create(['room_code' => '301', 'room_no' => '301', 'type' => 'dorm', 'beds' => 4]);
        $acc = Accommodation::create([
            'room_id' => $room->id,
            'student_no' => 'ED1',
            'name' => '弹窗测试',
            'gender' => 'male',
            'biz_type' => 'checkin',
            'status' => 'living',
            'is_procedure_done' => false,
        ]);
        $user = $this->grantMenus($this->staffUser(), 'accommodation');

        // 弹窗三部曲：房间字典 → 楼层选项 → 床位；加上详情接口，全部应通过
        $this->actingAs($user)->getJson('/api/rooms/all')->assertOk();
        $this->actingAs($user)->getJson('/api/rooms/options')->assertOk();
        $this->actingAs($user)->getJson("/api/rooms/{$room->id}/beds")->assertOk();
        $this->actingAs($user)->getJson("/api/accommodations/{$acc->id}")->assertOk();
    }

    /** 未登录仍不可访问床位字典 */
    public function test_beds_still_requires_auth(): void
    {
        $room = Room::create(['room_code' => '302', 'room_no' => '302', 'type' => 'dorm', 'beds' => 2]);
        $this->getJson("/api/rooms/{$room->id}/beds")->assertStatus(401);
    }
}
