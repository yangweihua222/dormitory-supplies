<?php

namespace Tests\Feature;

use App\Models\Accommodation;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\Shift;
use App\Models\Todo;
use App\Models\User;
use App\Enums\TodoType;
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
        $this->assertDatabaseHas('accommodation_events', ['accommodation_id' => $res->json('data.id'), 'action' => 'arrange_checkin', 'operator_id' => $admin->id]);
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

    public function test_transfer_records_current_user(): void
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
        $this->assertSame($a->id, $res->json('data.id')); // 原地更新，id 不变
        $this->assertDatabaseHas('accommodations', [
            'id' => $a->id, 'room_id' => $r2->id, 'created_by_name' => $admin->username,
        ]);
        $this->assertDatabaseHas('accommodation_events', ['accommodation_id' => $a->id, 'action' => 'transfer', 'operator_id' => $admin->id]);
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
        $this->assertDatabaseHas('accommodation_events', ['accommodation_id' => $a->id, 'action' => 'checkout', 'operator_id' => $admin->id]);
    }

    public function test_procedure_completion_is_recorded_only_on_transition(): void
    {
        $admin = $this->adminUser();
        $room = $this->room('1006');
        $a = Accommodation::create(['room_id' => $room->id, 'student_no' => 'OP5', 'name' => '手续办理', 'gender' => 'male', 'biz_type' => 'checkin', 'status' => 'living', 'is_procedure_done' => false]);
        $payload = ['room_id' => $room->id, 'student_no' => 'OP5', 'name' => '手续办理', 'gender' => 'male', 'biz_type' => 'checkin', 'is_procedure_done' => true];
        $this->actingAs($admin)->putJson("/api/accommodations/{$a->id}", $payload)->assertOk();
        $this->actingAs($admin)->putJson("/api/accommodations/{$a->id}", $payload)->assertOk();
        $this->assertSame(1, \App\Models\AccommodationEvent::where('accommodation_id', $a->id)->where('action', 'checkin_complete')->count(), '重复保存不得重复记办理工作量');
    }

    public function test_transfer_and_checkout_persist_card_status_and_flow(): void
    {
        $admin = $this->adminUser();
        $r1 = $this->room('1012');
        $r2 = $this->room('1013');
        $a = Accommodation::create([
            'room_id' => $r1->id, 'student_no' => 'CARD1', 'name' => '房卡办理人',
            'gender' => 'female', 'biz_type' => 'checkin', 'status' => 'living',
        ]);

        $this->actingAs($admin)->postJson("/api/accommodations/{$a->id}/transfer", [
            'room_id' => $r2->id, 'check_in_at' => '2026-09-01', 'bed_no' => 1,
            'card_transferred' => false,
        ])->assertOk()
            ->assertJsonPath('data.card_transferred', false)
            ->assertJsonPath('data.card_transferred_label', '未调');

        $this->actingAs($admin)->postJson("/api/accommodations/{$a->id}/checkout", [
            'check_out_at' => '2026-10-01', 'card_returned' => true,
        ])->assertOk()
            ->assertJsonPath('data.card_returned', true)
            ->assertJsonPath('data.card_returned_label', '已退')
            ->assertJsonPath('data.card_transferred_label', '未调');

        $this->assertDatabaseHas('accommodation_flows', [
            'accommodation_id' => $a->id, 'action' => 'transfer', 'card_transferred' => false,
        ]);
        $this->assertDatabaseHas('accommodation_flows', [
            'accommodation_id' => $a->id, 'action' => 'checkout', 'card_returned' => true,
        ]);

        $this->actingAs($admin)->getJson("/api/accommodations/{$a->id}")
            ->assertOk()
            ->assertJsonPath('data.card_returned_label', '已退')
            ->assertJsonPath('data.card_transferred_label', '未调');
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

    /** 交接派发：次日排班者须有「住宿管理」权限——有权限的接收、无权限的不接收 */
    public function test_handover_only_notifies_scheduled_users_with_accommodation_permission(): void
    {
        $admin = $this->adminUser();
        $withPerm = $this->grantMenus(User::factory()->admin()->create(), ['accommodation']);
        $withoutPerm = User::factory()->admin()->create(); // 管理员身份但未勾住宿管理菜单
        $shift = Shift::factory()->create();
        $tomorrow = now()->addDay()->toDateString();
        Schedule::factory()->create(['user_id' => $withPerm->id, 'date' => $tomorrow, 'shift_id' => $shift->id]);
        Schedule::factory()->create(['user_id' => $withoutPerm->id, 'date' => $tomorrow, 'shift_id' => $shift->id]);

        $room = $this->room('1010');
        $a = Accommodation::create([
            'room_id' => $room->id, 'student_no' => 'OP8', 'name' => '交接派发',
            'gender' => 'male', 'biz_type' => 'checkin', 'status' => 'living',
            'is_procedure_done' => false,
        ]);

        $res = $this->actingAs($admin)->postJson("/api/accommodations/{$a->id}/handover");
        $res->assertOk()->assertJsonPath('code', 0);

        $todo = Todo::where('type', TodoType::HANDOVER)
            ->where('source_type', Accommodation::class)
            ->where('source_id', $a->id)
            ->latest('id')->first();
        $this->assertNotNull($todo);
        $assigneeIds = $todo->assignees()->pluck('user_id')->all();
        $this->assertContains($withPerm->id, $assigneeIds, '有住宿管理权限的次日排班者应接收');
        $this->assertNotContains($withoutPerm->id, $assigneeIds, '无住宿管理权限的次日排班者不应接收');
    }

    /** 交接兜底：次日排班者均无住宿管理权限 → 转交有住宿管理权限的主管/管理员 */
    public function test_handover_falls_back_to_managers_with_accommodation_permission(): void
    {
        $admin = $this->adminUser(); // 有住宿管理权限的管理员（兜底接收人）
        $noPerm = User::factory()->admin()->create(); // 次日排班但无住宿管理权限
        $shift = Shift::factory()->create();
        Schedule::factory()->create([
            'user_id' => $noPerm->id, 'date' => now()->addDay()->toDateString(), 'shift_id' => $shift->id,
        ]);

        $room = $this->room('1011');
        $a = Accommodation::create([
            'room_id' => $room->id, 'student_no' => 'OP9', 'name' => '交接兜底',
            'gender' => 'male', 'biz_type' => 'checkin', 'status' => 'living',
            'is_procedure_done' => false,
        ]);

        $res = $this->actingAs($admin)->postJson("/api/accommodations/{$a->id}/handover");
        $res->assertOk()->assertJsonPath('code', 0);

        $todo = Todo::where('type', TodoType::HANDOVER)
            ->where('source_type', Accommodation::class)
            ->where('source_id', $a->id)
            ->latest('id')->first();
        $assigneeIds = $todo->assignees()->pluck('user_id')->all();
        $this->assertContains($admin->id, $assigneeIds, '兜底应派给有住宿管理权限的管理员');
        $this->assertNotContains($noPerm->id, $assigneeIds, '无权限的次日排班者不应接收');
    }

    /** 退宿后 biz_type 变 checkout，详情仍应返回 has_transfer_history=true（调宿信息分组不消失） */
    public function test_detail_keeps_transfer_history_after_checkout(): void
    {
        $admin = $this->adminUser();
        $r1 = $this->room('1007');
        $r2 = $this->room('1008');
        $a = Accommodation::create([
            'room_id' => $r1->id, 'student_no' => 'OP6', 'name' => '先调后退',
            'gender' => 'male', 'biz_type' => 'checkin', 'status' => 'living',
            'has_transfer_application' => true, // 调宿时填的「调整申请：有」
        ]);

        // 调宿（原地更新）→ 再退宿：biz_type 被覆盖为 checkout
        $this->actingAs($admin)->postJson("/api/accommodations/{$a->id}/transfer", [
            'room_id' => $r2->id, 'check_in_at' => '2026-09-01', 'bed_no' => 2,
            'has_transfer_application' => true,
        ])->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($admin)->postJson("/api/accommodations/{$a->id}/checkout", [
            'check_out_at' => '2026-10-01',
        ])->assertOk()->assertJsonPath('code', 0);

        $detail = $this->actingAs($admin)->getJson("/api/accommodations/{$a->id}");
        $detail->assertOk()->assertJsonPath('code', 0);
        $this->assertTrue($detail->json('data.has_transfer_history'));
        $this->assertSame('checkout', $detail->json('data.biz_type'));
        $this->assertTrue($detail->json('data.has_transfer_application'));
    }

    /** 未办过调宿的纯入住记录：has_transfer_history=false（详情/编辑不出现调宿信息分组） */
    public function test_checkin_only_record_has_no_transfer_history(): void
    {
        $admin = $this->adminUser();
        $room = $this->room('1009');
        $a = Accommodation::create([
            'room_id' => $room->id, 'student_no' => 'OP7', 'name' => '纯入住',
            'gender' => 'male', 'biz_type' => 'checkin', 'status' => 'living',
        ]);

        $detail = $this->actingAs($admin)->getJson("/api/accommodations/{$a->id}");
        $detail->assertOk()->assertJsonPath('code', 0);
        $this->assertFalse($detail->json('data.has_transfer_history'));
    }
}
