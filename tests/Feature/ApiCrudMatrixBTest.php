<?php

namespace Tests\Feature;

use App\Enums\Identity;
use App\Models\Material;
use App\Models\Room;
use App\Models\Todo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * 接口覆盖矩阵（二）：房源 / 房卡 / 安全 / 志愿 / 培训 / 物资 / 出入库 / 假勤 / 待办 CRUD。
 */
class ApiCrudMatrixBTest extends TestCase
{
    use RefreshDatabase;

    private function room(string $type = 'dorm'): Room
    {
        return Room::create([
            'room_code' => 'RC'.fake()->unique()->numerify('####'),
            'room_no' => 'R'.fake()->unique()->numerify('###'),
            'type' => $type, 'beds' => 4,
        ]);
    }

    // ---------- 房源 ----------

    public function test_room_crud_and_delete_guard(): void
    {
        $admin = $this->adminUser();
        $p = ['room_no' => '999', 'beds' => 4, 'floor' => 3];
        $r = $this->actingAs($admin)->postJson('/api/rooms', $p);
        $r->assertOk()->assertJsonPath('code', 0);
        $id = $r->json('data.id');
        $this->actingAs($admin)->postJson('/api/rooms', $p)->assertStatus(422); // room_no 重复
        $this->actingAs($admin)->getJson('/api/rooms?room_no=999&type=dorm')->assertOk();
        $this->actingAs($admin)->putJson("/api/rooms/{$id}", array_merge($p, ['beds' => 6]))
            ->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($admin)->deleteJson("/api/rooms/{$id}")->assertOk();
        $this->assertSoftDeleted('rooms', ['id' => $id]);
    }

    public function test_room_options_and_all_filter(): void
    {
        $admin = $this->adminUser();
        $this->room('dorm');
        $this->room('kitchen');
        $this->actingAs($admin)->getJson('/api/rooms/options')->assertOk()->assertJsonPath('code', 0);
        $all = $this->actingAs($admin)->getJson('/api/rooms/all?type=dorm');
        $all->assertOk()->assertJsonPath('code', 0);
        $this->assertNotEmpty($all->json('data'));
        $this->assertSame(1, count($all->json('data'))); // 只有一间宿舍（另一间 kitchen 被过滤）
    }

    // ---------- 房卡 ----------

    public function test_room_card_crud_three_types_and_validation(): void
    {
        $admin = $this->adminUser();
        $room = $this->room();
        $common = ['happened_at' => now()->toDateString(), 'room_id' => $room->id, 'student_no' => '20260001'];

        $borrow = $this->actingAs($admin)->postJson('/api/room-cards', $common + [
            'type' => 'borrow', 'total_card' => '2', 'name' => '张三', 'contact' => '13800000000', 'is_returned' => false,
        ]);
        $borrow->assertOk()->assertJsonPath('code', 0);
        $this->assertNotNull($borrow->json('data.remind_at'), '借用未还应有归还提醒');

        $resell = $this->actingAs($admin)->postJson('/api/room-cards', $common + [
            'type' => 'resell', 'contact' => '13800000000', 'pay_method' => 'wechat', 'quantity' => 3,
        ]);
        $resell->assertOk()->assertJsonPath('code', 0);

        $checkout = $this->actingAs($admin)->postJson('/api/room-cards', $common + [
            'type' => 'checkout', 'quantity' => 2, 'is_returned' => true, 'card_status' => 'disabled',
        ]);
        $checkout->assertOk()->assertJsonPath('code', 0);

        $this->actingAs($admin->fresh())->getJson('/api/room-cards?type=borrow')->assertOk();
        $this->actingAs($admin)->getJson('/api/room-cards?type=resell')->assertOk();

        $cid = $borrow->json('data.id');
        $this->actingAs($admin)->putJson("/api/room-cards/{$cid}", $common + [
            'type' => 'borrow', 'total_card' => '2', 'name' => '张三', 'contact' => '13800000000', 'is_returned' => true,
        ])->assertOk();
        $this->assertNull(Todo::where('source_type', \App\Models\RoomCard::class)->where('source_id', $cid)->first(), '已还应撤销提醒');

        $this->actingAs($admin)->deleteJson("/api/room-cards/{$cid}")->assertOk();
        $this->assertSoftDeleted('room_cards', ['id' => $cid]);

        // 借用缺必填字段
        $this->actingAs($admin)->postJson('/api/room-cards', $common + ['type' => 'borrow'])->assertStatus(422);
    }

    // ---------- 安全检查（检查类 + 事件类） ----------

    public function test_safety_check_check_type_and_event_type(): void
    {
        $admin = $this->adminUser();
        $room = $this->room();

        $check = $this->actingAs($admin)->postJson('/api/safety-checks', [
            'category' => 'dorm_fire', 'check_date' => now()->toDateString(), 'room_id' => $room->id,
            'inspector_ids' => [$admin->id], 'result' => 'abnormal', 'rectify' => 'pending',
        ]);
        $check->assertOk()->assertJsonPath('code', 0);

        $event = $this->actingAs($admin)->postJson('/api/safety-checks', [
            'category' => 'emergency', 'check_date' => now()->toDateString(),
            'event_desc' => '突发事件', 'event_time' => now()->toDateString(),
            'place' => '宿舍楼', 'event_category' => 'fire',
        ]);
        $event->assertOk()->assertJsonPath('code', 0);

        $this->actingAs($admin)->getJson('/api/safety-checks?category=dorm_fire')->assertOk();
        $this->actingAs($admin)->getJson('/api/safety-checks/options')->assertOk();
        $id = $check->json('data.id');
        $this->actingAs($admin)->putJson("/api/safety-checks/{$id}", [
            'category' => 'dorm_fire', 'check_date' => now()->toDateString(), 'room_id' => $room->id,
            'inspector_ids' => [$admin->id], 'result' => 'normal', 'rectify' => 'done',
        ])->assertOk();
        $this->actingAs($admin)->deleteJson("/api/safety-checks/{$id}")->assertOk();
        $this->assertSoftDeleted('safety_checks', ['id' => $id]);

        // 检查类缺 room_id
        $this->actingAs($admin)->postJson('/api/safety-checks', [
            'category' => 'dorm_fire', 'check_date' => now()->toDateString(), 'result' => 'normal',
        ])->assertStatus(422);
    }

    public function test_safety_check_upload_image(): void
    {
        $admin = $this->adminUser();
        $tmp = tempnam(sys_get_temp_dir(), 'img').'.png';
        file_put_contents($tmp, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
        $file = new UploadedFile($tmp, 'a.png', 'image/png', null, true);
        $this->actingAs($admin)->post('/api/safety-checks/upload', ['file' => $file])->assertOk()->assertJsonPath('code', 0);
    }

    // ---------- 消防志愿 / 消防培训 CRUD ----------

    public function test_fire_volunteer_crud(): void
    {
        $admin = $this->adminUser();
        $p = ['student_name' => '李四', 'student_no' => '20260002', 'grade' => '2026级',
            'service_date' => now()->toDateString(), 'service_content' => '宣传', 'service_hours' => 2];
        $r = $this->actingAs($admin)->postJson('/api/fire-volunteers', $p);
        $r->assertOk()->assertJsonPath('code', 0);
        $id = $r->json('data.id');
        $this->actingAs($admin)->getJson('/api/fire-volunteers?keyword=李四')->assertOk();
        $this->actingAs($admin)->putJson("/api/fire-volunteers/{$id}", array_merge($p, ['service_hours' => 3]))
            ->assertOk()->assertJsonPath('data.service_hours', 3);
        $this->actingAs($admin)->deleteJson("/api/fire-volunteers/{$id}")->assertOk();
        $this->assertSoftDeleted('fire_volunteers', ['id' => $id]);
        $this->actingAs($admin)->postJson('/api/fire-volunteers', array_diff_key($p, ['service_hours' => 1]))->assertStatus(422);
    }

    public function test_fire_training_crud(): void
    {
        $admin = $this->adminUser();
        $p = ['train_date' => now()->toDateString(), 'trainer_name' => '王五',
            'student_no' => '20260003', 'train_content' => '消防培训', 'train_hours' => 1.5];
        $r = $this->actingAs($admin)->postJson('/api/fire-trainings', $p);
        $r->assertOk()->assertJsonPath('code', 0);
        $id = $r->json('data.id');
        $this->actingAs($admin)->getJson('/api/fire-trainings?keyword=王五')->assertOk();
        $this->actingAs($admin)->putJson("/api/fire-trainings/{$id}", array_merge($p, ['train_hours' => 2]))
            ->assertOk()->assertJsonPath('data.train_hours', 2);
        $this->actingAs($admin)->deleteJson("/api/fire-trainings/{$id}")->assertOk();
        $this->assertSoftDeleted('fire_trainings', ['id' => $id]);
    }

    // ---------- 物资 + 出入库 ----------

    public function test_material_and_stock_crud(): void
    {
        $admin = $this->adminUser();
        $mp = ['kind' => 'fixed', 'name' => '桌椅', 'purchase_year' => (int) now()->format('Y'),
            'scrapped' => false, 'location' => '101', 'use_type' => 'life', 'furniture_kind' => '桌椅类', 'qty' => 10];
        $mr = $this->actingAs($admin)->postJson('/api/materials', $mp);
        $mr->assertOk()->assertJsonPath('code', 0);
        $mid = $mr->json('data.id');
        $this->actingAs($admin)->putJson("/api/materials/{$mid}", array_merge($mp, ['qty' => 12]))
            ->assertOk()->assertJsonPath('data.qty', 12);

        $sp = ['type' => 'fixed', 'category' => '家具', 'qty' => 5, 'stock_date' => now()->toDateString(),
            'manager' => '管理员', 'location' => '库房'];
        $sr = $this->actingAs($admin)->postJson('/api/material-stocks/in', $sp);
        $sr->assertOk()->assertJsonPath('code', 0);
        $sid = $sr->json('data.id');
        $this->actingAs($admin)->getJson('/api/material-stocks/in?type=fixed')->assertOk();
        $this->actingAs($admin)->putJson("/api/material-stocks/in/{$sid}", array_merge($sp, ['qty' => 6]))
            ->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($admin)->deleteJson("/api/material-stocks/in/{$sid}")->assertOk();
        $this->actingAs($admin)->deleteJson("/api/materials/{$mid}")->assertOk();
        $this->assertSoftDeleted('materials', ['id' => $mid]);
        $this->actingAs($admin)->postJson('/api/material-stocks/out', $sp)->assertOk()->assertJsonPath('code', 0);
    }

    // ---------- 假勤 CRUD ----------

    public function test_leave_balance_crud(): void
    {
        $admin = $this->adminUser();
        $u = User::factory()->create();
        $p = ['user_id' => $u->id, 'total_days' => 10, 'remain_days' => 10];
        $r = $this->actingAs($admin)->postJson('/api/leave-balances', $p);
        $r->assertOk()->assertJsonPath('code', 0);
        $id = $r->json('data.id');
        $this->actingAs($admin)->postJson('/api/leave-balances', $p)->assertStatus(422); // 同一人重复
        $this->actingAs($admin)->getJson('/api/leave-balances?user_id='.$u->id)->assertOk();
        $this->actingAs($admin)->putJson("/api/leave-balances/{$id}", array_merge($p, ['remain_days' => 8]))
            ->assertOk()->assertJsonPath('code', 0);
        $this->assertDatabaseHas('leave_balances', ['id' => $id, 'remain_days' => 8]);
        $this->actingAs($admin)->deleteJson("/api/leave-balances/{$id}")->assertOk();
    }

    // ---------- 待办：完成/一键完成/权限 ----------

    public function test_todo_complete_and_complete_all(): void
    {
        $admin = $this->adminUser();
        $u = User::factory()->create();
        $t1 = Todo::create(['type' => \App\Enums\TodoType::HANDOVER, 'title' => '待办1', 'status' => \App\Enums\TodoStatus::PENDING,
            'source_type' => \App\Models\Accommodation::class, 'source_id' => 1, 'created_by' => $admin->id]);
        $t1->assignees()->create(['user_id' => $u->id]);
        $t2 = Todo::create(['type' => \App\Enums\TodoType::HANDOVER, 'title' => '待办2', 'status' => \App\Enums\TodoStatus::PENDING,
            'source_type' => \App\Models\Accommodation::class, 'source_id' => 2, 'created_by' => $admin->id]);
        $t2->assignees()->create(['user_id' => $u->id]);

        // 非指派人不能完成
        $other = User::factory()->create();
        $this->grantMenus($other, ['dashboard']);
        $this->actingAs($other)->postJson("/api/todos/{$t1->id}/complete")->assertJsonPath('code', 1002);

        $this->actingAs($u)->getJson('/api/todos')->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($u)->postJson("/api/todos/{$t1->id}/complete")->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($u)->postJson("/api/todos/{$t1->id}/complete")->assertJsonPath('code', 4007); // 重复完成
        $this->actingAs($u)->postJson('/api/todos/complete-all', ['ids' => [$t2->id]])->assertOk();
        $this->assertSame(2, Todo::where('status', \App\Enums\TodoStatus::COMPLETED)->count());
    }

    public function test_todo_feed_size_bound(): void
    {
        $admin = $this->adminUser();
        $this->actingAs($admin)->getJson('/api/todos?size=999')->assertOk();
        $this->actingAs($admin)->getJson('/api/todos?size=0')->assertOk();
    }

    // ---------- 报修 CRUD（普通员工） ----------

    public function test_repair_crud_and_filters(): void
    {
        $admin = $this->adminUser();
        $staff = User::factory()->create();
        $this->grantMenus($staff, ['repair']);
        $p = ['report_date' => now()->toDateString(), 'location' => '201', 'category' => 'electric',
            'sub_category' => '照明（灯管灯泡）', 'description' => '灯坏', 'appoint_period' => 'pm',
            'is_agree_proxy' => true, 'contact' => '13900000000', 'is_reported_platform' => false,
            'follower_id' => $admin->id];
        $r = $this->actingAs($staff)->postJson('/api/repairs', $p);
        $r->assertOk()->assertJsonPath('code', 0);
        $id = $r->json('data.id');
        $this->assertDatabaseHas('todos', ['source_type' => \App\Models\Repair::class, 'source_id' => $id]);
        $this->actingAs($staff)->getJson('/api/repairs?category=electric&location=201&date='.now()->toDateString())->assertOk();
        $this->actingAs($admin)->putJson("/api/repairs/{$id}", array_merge($p, ['location' => '202']))
            ->assertOk()->assertJsonPath('data.location', '202');
        $this->actingAs($admin)->deleteJson("/api/repairs/{$id}")->assertOk();
        $this->assertSoftDeleted('repairs', ['id' => $id]);
        $this->assertSoftDeleted('todos', ['source_type' => \App\Models\Repair::class, 'source_id' => $id]);
    }

    public function test_repair_list_filters_by_repair_status(): void
    {
        $admin = $this->adminUser();
        $base = [
            'report_date' => now()->toDateString(), 'location' => '维修情况筛选测试',
            'category' => 'electric', 'sub_category' => '照明（灯管灯泡）',
            'description' => '筛选回归', 'appoint_period' => 'am',
            'is_agree_proxy' => true, 'contact' => '13900000000',
            'is_reported_platform' => false, 'follower_id' => $admin->id,
        ];

        foreach (['pending', 'processing', 'done'] as $status) {
            $this->actingAs($admin)->postJson('/api/repairs', $base + ['repair_status' => $status])
                ->assertOk()->assertJsonPath('code', 0);
        }

        $res = $this->actingAs($admin)->getJson('/api/repairs?repair_status=processing')
            ->assertOk()->assertJsonPath('code', 0);

        $this->assertSame(1, $res->json('data.total'));
        $this->assertSame(['processing'], array_column($res->json('data.list'), 'repair_status'));
        $this->actingAs($admin)->getJson('/api/repairs/export?repair_status=done')
            ->assertOk()->assertDownload();
    }

    public function test_repair_follower_approve_completes_todo_and_repair(): void
    {
        $admin = $this->adminUser();
        $staff = User::factory()->create();
        $this->grantMenus($staff, ['repair']);
        $p = ['report_date' => now()->toDateString(), 'location' => '203', 'category' => 'water',
            'sub_category' => '漏水', 'description' => '漏水', 'appoint_period' => 'am',
            'is_agree_proxy' => false, 'contact' => '13800000000', 'is_reported_platform' => false,
            'follower_id' => $admin->id];
        $r = $this->actingAs($staff)->postJson('/api/repairs', $p);
        $rid = $r->json('data.id');
        $todo = Todo::where('source_type', \App\Models\Repair::class)->where('source_id', $rid)->firstOrFail();
        $this->actingAs($admin)->postJson("/api/todos/{$todo->id}/complete")->assertOk();
        $repair = \App\Models\Repair::find($rid);
        $this->assertSame('done', $repair->repair_status->value);
        $this->assertSame($admin->id, $repair->completed_by);
        $this->assertNotNull($repair->completed_at);
    }

    public function test_editing_repair_to_done_records_completer_once(): void
    {
        $admin = $this->adminUser();
        $p = ['report_date' => now()->toDateString(), 'location' => '204', 'category' => 'water',
            'sub_category' => '漏水', 'description' => '编辑完成留痕', 'appoint_period' => 'am',
            'is_agree_proxy' => false, 'contact' => '13800000000', 'is_reported_platform' => false,
            'follower_id' => $admin->id];
        $id = $this->actingAs($admin)->postJson('/api/repairs', $p)->json('data.id');
        $this->actingAs($admin)->putJson("/api/repairs/{$id}", $p + ['repair_status' => 'done'])->assertOk();
        $completedAt = \App\Models\Repair::find($id)->completed_at;
        $this->assertNotNull($completedAt);
        $this->assertSame($admin->id, \App\Models\Repair::find($id)->completed_by);
        $this->actingAs($admin)->putJson("/api/repairs/{$id}", $p + ['repair_status' => 'done'])->assertOk();
        $this->assertEquals($completedAt, \App\Models\Repair::find($id)->completed_at, '重复保存不得覆盖完成时间');
    }

    public function test_repair_done_closes_todo_and_reassignment_never_reopens_it(): void
    {
        $admin = $this->adminUser();
        $other = User::factory()->create();
        $p = ['report_date' => now()->toDateString(), 'location' => '205', 'category' => 'water',
            'sub_category' => '漏水', 'description' => '待办闭环', 'appoint_period' => 'am',
            'is_agree_proxy' => false, 'contact' => '13800000000', 'is_reported_platform' => false,
            'follower_id' => $admin->id];
        $id = $this->actingAs($admin)->postJson('/api/repairs', $p)->json('data.id');
        $todoId = Todo::where('source_type', \App\Models\Repair::class)->where('source_id', $id)->value('id');

        $this->actingAs($admin)->putJson("/api/repairs/{$id}", array_merge($p, ['repair_status' => 'done', 'location' => '206']))->assertOk();
        $this->assertSame('completed', Todo::find($todoId)->status->value, '直接完成报修必须关闭维修待办');
        $this->assertStringContainsString('206', Todo::find($todoId)->title, '改派/编辑应同步待办内容');

        $this->actingAs($admin)->putJson("/api/repairs/{$id}", array_merge($p, ['repair_status' => 'done', 'location' => '207', 'follower_id' => $other->id]))->assertOk();
        $this->assertSame(1, Todo::withTrashed()->where('source_type', \App\Models\Repair::class)->where('source_id', $id)->count(), '已完成报修改派不得生成新待办');
    }

    public function test_new_already_done_repair_does_not_create_pending_todo(): void
    {
        $admin = $this->adminUser();
        $p = ['report_date' => now()->toDateString(), 'location' => '208', 'category' => 'water',
            'sub_category' => '漏水', 'description' => '直接完成', 'appoint_period' => 'am',
            'is_agree_proxy' => false, 'contact' => '13800000000', 'is_reported_platform' => false,
            'follower_id' => $admin->id, 'repair_status' => 'done'];
        $id = $this->actingAs($admin)->postJson('/api/repairs', $p)->json('data.id');
        $this->assertSame(0, Todo::where('source_type', \App\Models\Repair::class)->where('source_id', $id)->count());
    }
}
