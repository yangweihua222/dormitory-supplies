<?php

namespace Tests\Feature;

use App\Models\Room;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 住宿登记：协议签署三字段独立存储/回显 + 门禁系统统一字段按状态区分文案
 * 需求（2026-12-05 拍板）：门禁系统为统一字段，正常态=已授权/未授权(access_control)，
 * 退宿态=已取消/未取消(access_action)，不再有独立的「门禁处理」字段
 */
class AccommodationAgreementAccessTest extends TestCase
{
    use RefreshDatabase;

    private function dorm(): Room
    {
        return Room::create([
            'room_code' => 'A'.random_int(1000, 9999),
            'room_no' => '301',
            'type' => 'dorm',
            'beds' => 4,
        ]);
    }

    /** 协议签署三字段（安全员责任书/家具确认单/住宿协议状态）各自独立落库与回显 */
    public function test_agreement_three_fields_persist_independently(): void
    {
        $room = $this->dorm();
        $admin = $this->adminUser();

        $res = $this->actingAs($admin)->postJson('/api/accommodations', [
            'room_id' => $room->id,
            'student_no' => 'AG001',
            'name' => '协议测试',
            'gender' => 'male',
            'biz_type' => 'checkin',
            'check_in_at' => '2026-11-23',
            'safety_duty_status' => 'signed',
            'furniture_confirm' => 'signed',
            'agreement_status' => 'unsigned',
        ])->assertOk();

        $res->assertJsonPath('data.safety_duty_label', '已签')
            ->assertJsonPath('data.furniture_confirm_label', '已签')
            ->assertJsonPath('data.agreement_label', '未签');

        $this->assertDatabaseHas('accommodations', [
            'student_no' => 'AG001',
            'safety_duty_status' => 'signed',
            'furniture_confirm' => 'signed',
            'agreement_status' => 'unsigned',
        ]);
    }

    /** 退宿：门禁系统退宿态 access_action=cancel → 文案「已取消」；access_control 恒为已授权/未授权 */
    public function test_checkout_access_label_uses_cancelled_wording(): void
    {
        $room = $this->dorm();
        $admin = $this->adminUser();

        $res = $this->actingAs($admin)->postJson('/api/accommodations', [
            'room_id' => $room->id,
            'student_no' => 'CK001',
            'name' => '退宿门禁',
            'gender' => 'male',
            'biz_type' => 'checkout',
            'check_out_at' => '2026-11-23',
            'access_action' => 'cancel',
            'access_control' => 'authorized',
        ])->assertOk();

        $res->assertJsonPath('data.access_action', 'cancel')
            ->assertJsonPath('data.access_action_label', '已取消')
            ->assertJsonPath('data.access_control_label', '已授权');
    }

    /** 退宿：门禁系统退宿态 access_action=keep → 文案「未取消」 */
    public function test_checkout_unauthorized_label(): void
    {
        $room = $this->dorm();
        $admin = $this->adminUser();

        $res = $this->actingAs($admin)->postJson('/api/accommodations', [
            'room_id' => $room->id,
            'student_no' => 'CK002',
            'name' => '退宿门禁2',
            'gender' => 'male',
            'biz_type' => 'checkout',
            'check_out_at' => '2026-11-23',
            'access_action' => 'keep',
        ])->assertOk();

        $res->assertJsonPath('data.access_action_label', '未取消');
    }

    /** 协议签署三字段在退宿业务也能保存（复选框为通用字段） */
    public function test_agreement_fields_persist_on_checkout(): void
    {
        $room = $this->dorm();
        $admin = $this->adminUser();

        $res = $this->actingAs($admin)->postJson('/api/accommodations', [
            'room_id' => $room->id,
            'student_no' => 'AGCK1',
            'name' => '退宿协议',
            'gender' => 'male',
            'biz_type' => 'checkout',
            'check_out_at' => '2026-11-23',
            'safety_duty_status' => 'signed',
            'furniture_confirm' => 'unsigned',
            'agreement_status' => 'signed',
        ])->assertOk();

        $res->assertJsonPath('data.safety_duty_label', '已签')
            ->assertJsonPath('data.furniture_confirm_label', '未签')
            ->assertJsonPath('data.agreement_label', '已签');
    }

    /** 入住：门禁 authorized → 文案仍是「已授权」（不受退宿改动影响） */
    public function test_checkin_access_label_keeps_authorized_wording(): void
    {
        $room = $this->dorm();
        $admin = $this->adminUser();

        $res = $this->actingAs($admin)->postJson('/api/accommodations', [
            'room_id' => $room->id,
            'student_no' => 'CI001',
            'name' => '入住门禁',
            'gender' => 'male',
            'biz_type' => 'checkin',
            'check_in_at' => '2026-11-23',
            'access_control' => 'authorized',
        ])->assertOk();

        $res->assertJsonPath('data.access_control_label', '已授权');
    }
}
