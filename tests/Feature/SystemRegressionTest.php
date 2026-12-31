<?php

namespace Tests\Feature;

use App\Enums\Identity;
use App\Models\Accommodation;
use App\Models\PublicOrderRecord;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\Shift;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 全开放功能系统回归测试（构造数据 + 增/改/删/查/统计 + 多角色切换 + 每日6点生成）。
 *
 * 覆盖当前 DISABLED_MENU_KEYS 之外全部开放模块：
 * 用户/班次/排班/考勤/请假/假勤/房源/住宿/房卡/报修/入室安全检查/公共秩序/
 * 消防志愿/消防培训/通知公告/工作台统计/工作统计/个人备忘总结/待办。
 * 角色：admin / supervisor / staff / security。
 *
 * 每个用例自造数据（RefreshDatabase 隔离），互不依赖。
 */
class SystemRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** 造一个内保人员并授予 public-order 权限 */
    private function securityUser(string $no = 'S9001'): User
    {
        $u = User::factory()->create(['employee_no' => $no, 'identity' => Identity::Security]);

        return $this->grantMenus($u, 'public-order');
    }

    // ==================== 1. 认证 / 字典 / 角色 ====================

    public function test_auth_dicts_and_four_identities(): void
    {
        $staff = $this->staffUser();
        $res = $this->actingAs($staff)->getJson('/api/dicts');
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertCount(4, $res->json('data.identity'));
        $this->assertSame(
            ['admin', 'supervisor', 'staff', 'security'],
            collect($res->json('data.identity'))->pluck('value')->all()
        );

        $me = $this->actingAs($staff)->getJson('/api/me');
        $me->assertOk()->assertJsonPath('data.id', $staff->id);
    }

    // ==================== 2. 用户管理 CRUD + 排序 + 权限 ====================

    public function test_user_management_full_crud_and_created_at_sort(): void
    {
        $admin = $this->adminUser();

        $created = $this->actingAs($admin)->postJson('/api/users', [
            'username' => '系统测试员工', 'employee_no' => 'T9001',
            'phone' => '13900000001', 'identity' => 'staff',
            'password' => '123456', 'menu_keys' => ['dashboard'],
        ]);
        $created->assertOk()->assertJsonPath('code', 0);
        $id = $created->json('data.id');
        $this->assertNotEmpty($id);

        $list = $this->actingAs($admin)->getJson('/api/users?keyword=T9001');
        $list->assertOk();
        $this->assertTrue(collect($list->json('data.list'))->contains('employee_no', 'T9001'));

        // 排序：超管置顶，其余按创建时间正序（先建排前）
        $second = $this->actingAs($admin)->postJson('/api/users', [
            'username' => '系统测试员工2', 'employee_no' => 'T9002',
            'identity' => 'staff', 'password' => '123456', 'menu_keys' => ['dashboard'],
        ])->json('data.id');
        $order = collect($this->actingAs($admin)->getJson('/api/users?pageSize=100')->json('data.list'))
            ->pluck('employee_no')->all();
        $this->assertSame($admin->employee_no, $order[0], '超管必须置顶');
        $t1 = array_search('T9001', $order, true);
        $t2 = array_search('T9002', $order, true);
        $this->assertLessThan($t2, $t1, '先创建的用户应排在后面创建的用户之前');

        $this->actingAs($admin)->putJson("/api/users/{$id}", [
            'username' => '系统测试员工改', 'employee_no' => 'T9001',
            'identity' => 'staff', 'menu_keys' => ['dashboard'],
        ])->assertOk()->assertJsonPath('data.username', '系统测试员工改');

        $this->actingAs($admin)->deleteJson("/api/users/{$second}")
            ->assertOk()->assertJsonPath('code', 0);
        $this->assertSoftDeleted('users', ['id' => $second]);

        $staff = $this->staffUser();
        $this->actingAs($staff)->getJson('/api/users')->assertStatus(403);
    }

    // ==================== 3. 班次 CRUD ====================

    public function test_shift_full_crud(): void
    {
        $admin = $this->adminUser();
        $created = $this->actingAs($admin)->postJson('/api/shifts', [
            'name' => '系统测试班', 'check_in_time' => '08:00:00', 'check_out_time' => '17:00:00',
        ]);
        $created->assertOk()->assertJsonPath('code', 0);
        $id = $created->json('data.id');

        $this->actingAs($admin)->getJson('/api/shifts')->assertOk()->assertJsonPath('code', 0);

        $this->actingAs($admin)->putJson("/api/shifts/{$id}", [
            'name' => '系统测试班改', 'check_in_time' => '09:00:00', 'check_out_time' => '18:00:00',
        ])->assertOk()->assertJsonPath('data.name', '系统测试班改');

        $this->actingAs($admin)->deleteJson("/api/shifts/{$id}")
            ->assertOk()->assertJsonPath('code', 0);

        $this->actingAs($admin)->postJson('/api/shifts', [
            'name' => '坏班次', 'check_in_time' => '8:00', 'check_out_time' => '17:00',
        ])->assertStatus(422);
    }

    // ==================== 4. 排班 CRUD + 批量 + 角色 ====================

    public function test_schedule_full_crud_batch_and_roles(): void
    {
        $admin = $this->adminUser();
        $staff = $this->grantMenus(User::factory()->create(), ['schedule']);
        $shift = Shift::factory()->create();

        $created = $this->actingAs($admin)->postJson('/api/schedules', [
            'user_id' => $staff->id, 'date' => '2026-12-20', 'shift_id' => $shift->id,
        ]);
        $created->assertOk()->assertJsonPath('code', 0);
        $id = $created->json('data.id');

        $this->actingAs($admin)->getJson('/api/schedules')->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($admin)->getJson('/api/schedules/calendar?year=2026&month=12')
            ->assertOk()->assertJsonPath('code', 0);

        $this->actingAs($admin)->putJson("/api/schedules/{$id}", [
            'user_id' => $staff->id, 'date' => '2026-12-21', 'shift_id' => $shift->id,
        ])->assertOk()->assertJsonPath('code', 0);

        $batch = $this->actingAs($admin)->postJson('/api/schedules/batch', [
            'user_ids' => [$staff->id], 'start_date' => '2026-12-22',
            'end_date' => '2026-12-24', 'shift_id' => $shift->id,
        ]);
        $batch->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.created', 3);

        $this->actingAs($admin)->deleteJson("/api/schedules/{$id}")
            ->assertOk()->assertJsonPath('code', 0);

        // staff 只读：给自己排班也被拒（1002）
        $this->actingAs($staff)->postJson('/api/schedules', [
            'user_id' => $staff->id, 'date' => '2026-12-25', 'shift_id' => $shift->id,
        ])->assertOk()->assertJsonPath('code', 1002);
    }

    // ==================== 5. 考勤签到/签退/统计 + 数据范围 ====================

    public function test_attendance_sign_in_out_stats_and_scope(): void
    {
        Carbon::setTestNow('2026-12-16 09:00:00');
        $admin = $this->adminUser();
        $shift = Shift::factory()->create([
            'check_in_time' => '08:00:00', 'check_out_time' => '17:00:00',
        ]);
        Schedule::factory()->create([
            'user_id' => $admin->id, 'shift_id' => $shift->id, 'date' => '2026-12-16',
        ]);

        $in = $this->actingAs($admin)->postJson('/api/attendance/sign-in');
        $in->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('09:00:00', $in->json('data.check_in_at'));

        Carbon::setTestNow('2026-12-16 17:00:00');
        $out = $this->actingAs($admin)->postJson('/api/attendance/sign-out', [
            'returned_cards' => 0, 'returned_keys' => 0, 'is_confirmed' => true,
        ]);
        $out->assertOk()->assertJsonPath('code', 0);

        $this->actingAs($admin)->getJson('/api/attendance/today')
            ->assertOk()->assertJsonPath('code', 0);

        $this->actingAs($admin)->getJson('/api/attendance?start_date=2026-12-16&end_date=2026-12-16')
            ->assertOk()->assertJsonPath('code', 0);
        $stats = $this->actingAs($admin)->getJson('/api/attendance/stats?start_date=2026-12-16&end_date=2026-12-16');
        $stats->assertOk()->assertJsonPath('code', 0);
        $this->assertArrayHasKey('expected', $stats->json('data'));

        // 数据范围：staff 只看本人
        $staff = $this->grantMenus(User::factory()->create(), ['attendance']);
        Schedule::factory()->create([
            'user_id' => $staff->id, 'shift_id' => $shift->id, 'date' => '2026-12-16',
        ]);
        $staffList = $this->actingAs($staff)->getJson('/api/attendance?start_date=2026-12-16&end_date=2026-12-16');
        $staffList->assertOk();
        foreach ($staffList->json('data.list') as $row) {
            $this->assertSame($staff->id, $row['user_id'], 'staff 只能看到本人考勤');
        }
    }

    // ==================== 6. 请假 CRUD + 审批 + 假勤管理 ====================

    public function test_leave_full_crud_approval_and_balance(): void
    {
        $admin = $this->adminUser();
        $staff = User::factory()->create();

        $bal = $this->actingAs($admin)->postJson('/api/leave-balances', [
            'user_id' => $staff->id, 'total_days' => 10, 'remain_days' => 10,
        ]);
        $bal->assertOk()->assertJsonPath('code', 0);
        $balId = $bal->json('data.id');
        $this->actingAs($admin)->putJson("/api/leave-balances/{$balId}", [
            'user_id' => $staff->id, 'total_days' => 12, 'remain_days' => 12,
        ])->assertOk()->assertJsonPath('code', 0);

        $created = $this->actingAs($admin)->postJson('/api/leaves', [
            'user_id' => $staff->id, 'applied_at' => '2026-12-16 09:00:00',
            'type' => 'personal', 'start_date' => '2026-12-20', 'end_date' => '2026-12-21',
            'reason' => '系统测试事假',
            'substitute_user_id' => User::factory()->create()->id,
        ]);
        $created->assertOk()->assertJsonPath('code', 0);
        $id = $created->json('data.id');

        $this->actingAs($admin)->getJson('/api/leaves')->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($admin)->putJson("/api/leaves/{$id}", [
            'user_id' => $staff->id, 'applied_at' => '2026-12-16 09:00:00',
            'type' => 'personal', 'start_date' => '2026-12-20', 'end_date' => '2026-12-22',
            'reason' => '系统测试事假改',
            'substitute_user_id' => User::factory()->create()->id,
        ])->assertOk()->assertJsonPath('code', 0);

        $this->actingAs($admin)->postJson("/api/leaves/{$id}/approve")
            ->assertOk()->assertJsonPath('code', 0);
        $this->assertDatabaseHas('leaves', ['id' => $id, 'approve_status' => 'approved']);

        $this->actingAs($admin)->deleteJson("/api/leave-balances/{$balId}")
            ->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($admin)->deleteJson("/api/leaves/{$id}")
            ->assertOk()->assertJsonPath('code', 0);

        // 审批权限：staff 不可审批
        $leave2 = $this->actingAs($admin)->postJson('/api/leaves', [
            'user_id' => $staff->id, 'applied_at' => '2026-12-16 09:00:00',
            'type' => 'sick', 'start_date' => '2026-12-23', 'end_date' => '2026-12-23',
            'substitute_user_id' => User::factory()->create()->id,
        ])->json('data.id');
        $staffWithMenu = $this->grantMenus($staff, ['leave']);
        $this->actingAs($staffWithMenu)->postJson("/api/leaves/{$leave2}/approve")
            ->assertOk()->assertJsonPath('code', 3003);
    }

    // ==================== 7. 房源 CRUD ====================

    public function test_room_full_crud_and_grid(): void
    {
        $admin = $this->adminUser();
        $created = $this->actingAs($admin)->postJson('/api/rooms', [
            'room_no' => 'SYS301', 'beds' => 4, 'floor' => 3,
        ]);
        $created->assertOk()->assertJsonPath('code', 0);
        $id = $created->json('data.id');

        $this->actingAs($admin)->getJson('/api/rooms')->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($admin)->getJson('/api/rooms/grid')->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($admin)->getJson("/api/rooms/{$id}/beds")->assertOk()->assertJsonPath('code', 0);

        $this->actingAs($admin)->putJson("/api/rooms/{$id}", [
            'room_no' => 'SYS301', 'beds' => 6, 'floor' => 3,
        ])->assertOk()->assertJsonPath('code', 0);

        $this->actingAs($admin)->postJson('/api/rooms', [
            'room_no' => 'SYS301', 'beds' => 2, 'floor' => 3,
        ])->assertStatus(422);

        $this->actingAs($admin)->deleteJson("/api/rooms/{$id}")
            ->assertOk()->assertJsonPath('code', 0);
    }

    // ==================== 8. 住宿 CRUD + 调宿 + 退宿 ====================

    public function test_accommodation_full_crud_transfer_checkout(): void
    {
        $admin = $this->adminUser();
        $room = Room::create(['room_code' => 'ACC401', 'room_no' => 'ACC401', 'type' => 'dorm', 'beds' => 4, 'floor' => 4]);
        $room2 = Room::create(['room_code' => 'ACC402', 'room_no' => 'ACC402', 'type' => 'dorm', 'beds' => 4, 'floor' => 4]);

        $created = $this->actingAs($admin)->postJson('/api/accommodations', [
            'room_id' => $room->id, 'student_no' => 'SYS10001', 'name' => '系统测试学生',
            'gender' => 'male', 'biz_type' => 'checkin',
        ]);
        $created->assertOk()->assertJsonPath('code', 0);
        $id = $created->json('data.id');

        $this->actingAs($admin)->getJson('/api/accommodations')->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($admin)->getJson('/api/accommodations/people')->assertOk()->assertJsonPath('code', 0);

        $this->actingAs($admin)->putJson("/api/accommodations/{$id}", [
            'room_id' => $room->id, 'student_no' => 'SYS10001', 'name' => '系统测试学生改',
            'gender' => 'male', 'biz_type' => 'checkin',
        ])->assertOk()->assertJsonPath('code', 0);

        // 调宿：原地更新，不产生第二条
        $before = Accommodation::count();
        $this->actingAs($admin)->postJson("/api/accommodations/{$id}/transfer", [
            'room_id' => $room2->id, 'check_in_at' => '2026-12-16', 'bed_no' => 2,
        ])->assertOk()->assertJsonPath('code', 0);
        $this->assertSame($before, Accommodation::count(), '调宿应原地更新，不新增记录');
        $this->assertDatabaseHas('accommodation_flows', ['accommodation_id' => $id]);

        $this->actingAs($admin)->postJson("/api/accommodations/{$id}/checkout", [
            'check_out_at' => '2026-12-20',
        ])->assertOk()->assertJsonPath('code', 0);

        $this->actingAs($admin)->deleteJson("/api/accommodations/{$id}")
            ->assertOk()->assertJsonPath('code', 0);
    }

    // ==================== 9. 房卡 CRUD 三类型 + 待办联动 ====================

    public function test_room_card_three_types_crud_and_todo(): void
    {
        $admin = $this->adminUser();
        $room = Room::create(['room_code' => 'CARD501', 'room_no' => 'CARD501', 'type' => 'dorm', 'beds' => 4, 'floor' => 5]);

        $borrow = $this->actingAs($admin)->postJson('/api/room-cards', [
            'type' => 'borrow', 'happened_at' => '2026-12-16', 'room_id' => $room->id,
            'student_no' => 'SYS20001', 'total_card' => 'CARD501', 'name' => '张三',
            'contact' => '13800000000', 'is_returned' => false,
        ]);
        $borrow->assertOk()->assertJsonPath('code', 0);
        $borrowId = $borrow->json('data.id');
        $this->assertDatabaseHas('todos', ['source_type' => 'App\\Models\\RoomCard', 'source_id' => $borrowId]);

        $this->actingAs($admin)->getJson('/api/room-cards')->assertOk()->assertJsonPath('code', 0);

        $this->actingAs($admin)->putJson("/api/room-cards/{$borrowId}", [
            'type' => 'borrow', 'happened_at' => '2026-12-16', 'room_id' => $room->id,
            'student_no' => 'SYS20001', 'total_card' => 'CARD501', 'name' => '张三',
            'contact' => '13800000000', 'is_returned' => true,
        ])->assertOk()->assertJsonPath('code', 0);

        $resell = $this->actingAs($admin)->postJson('/api/room-cards', [
            'type' => 'resell', 'happened_at' => '2026-12-16', 'room_id' => $room->id,
            'student_no' => 'SYS20002', 'contact' => '13800000001',
            'pay_method' => 'wechat', 'quantity' => 2,
        ]);
        $resell->assertOk()->assertJsonPath('code', 0);

        $checkout = $this->actingAs($admin)->postJson('/api/room-cards', [
            'type' => 'checkout', 'happened_at' => '2026-12-16', 'room_id' => $room->id,
            'student_no' => 'SYS20003', 'quantity' => 1,
            'is_returned' => true, 'card_status' => 'disabled',
        ]);
        $checkout->assertOk()->assertJsonPath('code', 0);

        $this->actingAs($admin)->deleteJson("/api/room-cards/{$borrowId}")
            ->assertOk()->assertJsonPath('code', 0);
    }

    // ==================== 10. 报修 CRUD + 状态流转 + 待办联动 ====================

    public function test_repair_full_crud_status_flow_and_todo(): void
    {
        $admin = $this->adminUser();
        $follower = User::factory()->supervisor()->create(['username' => '徐长东']);

        $created = $this->actingAs($admin)->postJson('/api/repairs', [
            'report_date' => '2026-12-16', 'location' => 'SYS-101',
            'category' => 'water', 'sub_category' => '漏水', 'description' => '系统测试报修',
            'appoint_period' => 'am', 'is_agree_proxy' => false, 'contact' => '13800000000',
            'is_reported_platform' => false, 'follower_id' => $follower->id,
        ]);
        $created->assertOk()->assertJsonPath('code', 0);
        $id = $created->json('data.id');
        $this->assertDatabaseHas('todos', ['source_type' => 'App\\Models\\Repair', 'source_id' => $id]);

        $this->actingAs($admin)->getJson('/api/repairs')->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($admin)->getJson('/api/repairs/export-rows')->assertOk()->assertJsonPath('code', 0);

        $this->actingAs($admin)->putJson("/api/repairs/{$id}", [
            'report_date' => '2026-12-16', 'location' => 'SYS-101',
            'category' => 'water', 'sub_category' => '漏水', 'description' => '系统测试报修改',
            'appoint_period' => 'pm', 'is_agree_proxy' => false, 'contact' => '13800000000',
            'is_reported_platform' => false, 'follower_id' => $follower->id,
        ])->assertOk()->assertJsonPath('code', 0);

        $followerWithMenu = $this->grantMenus($follower, ['repair']);
        $this->actingAs($followerWithMenu)->putJson("/api/repairs/{$id}", [
            'repair_status' => 'done',
        ])->assertOk()->assertJsonPath('code', 0);
        $this->assertDatabaseHas('repairs', ['id' => $id, 'repair_status' => 'done']);

        $this->actingAs($admin)->deleteJson("/api/repairs/{$id}")
            ->assertOk()->assertJsonPath('code', 0);
    }

    public function test_repair_todo_goes_to_reporter_and_selected_follower(): void
    {
        $admin = $this->adminUser();
        $xu = User::factory()->create(['username' => '徐长东']);
        $wang = User::factory()->create(['username' => '小王']);
        $li = User::factory()->create(['username' => '小李']);

        $base = [
            'report_date' => '2026-12-29', 'location' => 'A栋301室', 'category' => 'water',
            'sub_category' => '漏水', 'description' => '水管漏水', 'appoint_period' => 'am',
            'is_agree_proxy' => false, 'contact' => '13800000000', 'is_reported_platform' => false,
        ];
        $id = $this->actingAs($admin)->postJson('/api/repairs', $base + ['follower_id' => $wang->id])
            ->assertOk()->assertJsonPath('code', 0)->json('data.id');

        $todo = \App\Models\Todo::where('source_type', \App\Models\Repair::class)
            ->where('source_id', $id)->firstOrFail();
        $assignees = $todo->assignees()->pluck('user_id')->all();
        $this->assertEqualsCanonicalizing([$admin->id, $wang->id], $assignees);
        $this->assertNotContains($xu->id, $assignees);

        // 改派跟修人：填报人保留，跟修人跟着变
        $this->actingAs($admin)->putJson("/api/repairs/{$id}", $base + ['follower_id' => $li->id])
            ->assertOk()->assertJsonPath('code', 0);
        $this->assertEqualsCanonicalizing([$admin->id, $li->id], $todo->assignees()->pluck('user_id')->all());

        // 取消跟修人：待办保留给填报人，但不可完成
        $this->actingAs($admin)->putJson("/api/repairs/{$id}", $base + ['follower_id' => null])
            ->assertOk()->assertJsonPath('code', 0);
        $this->assertSame([$admin->id], $todo->assignees()->pluck('user_id')->all());
        $this->assertFalse(\App\Models\Todo::canOperate($admin, $todo->fresh()));

        // options 不再提供固定通知名单与默认跟修人
        $this->actingAs($admin)->getJson('/api/repairs/options')->assertOk()
            ->assertJsonMissingPath('data.repair_recipients')
            ->assertJsonMissingPath('data.default_follower_id');
    }

    // ==================== 11. 入室安全检查 CRUD（房间维度 + 勾选项回显）====================

    public function test_room_safety_check_full_crud_and_checkbox_roundtrip(): void
    {
        $admin = $this->adminUser();
        $room = Room::create(['room_code' => 'SAFE601', 'room_no' => 'SAFE601', 'type' => 'dorm', 'beds' => 4, 'floor' => 6]);

        $payload = [
            'category' => 'dorm_fire', 'check_date' => '2026-12-16', 'room_id' => $room->id,
            'inspector_ids' => [$admin->id], 'result' => 'abnormal', 'rectify' => 'pending',
            'private_wiring' => true, 'strip_overload' => true, 'power_off' => true,
            'high_wattage' => true, 'other_appliance' => true,
            'trash_at_door' => true, 'smoke_blocked' => true,
            'remark' => '系统测试隐患', 'rectify_measure' => '限期整改',
        ];
        $created = $this->actingAs($admin)->postJson('/api/safety-checks', $payload);
        $created->assertOk()->assertJsonPath('code', 0);
        $id = $created->json('data.id');

        // 7 个勾选项全部落库（回归「全选后只剩其他」bug）
        $this->assertDatabaseHas('safety_checks', [
            'id' => $id, 'private_wiring' => 1, 'strip_overload' => 1, 'power_off' => 1,
            'high_wattage' => 1, 'other_appliance' => 1, 'trash_at_door' => 1, 'smoke_blocked' => 1,
            'rectify_measure' => '限期整改',
        ]);

        $list = $this->actingAs($admin)->getJson("/api/room-safety/checks?room_id={$room->id}");
        $list->assertOk()->assertJsonPath('code', 0);
        $row = collect($list->json('data.list'))->firstWhere('id', $id);
        $this->assertNotNull($row);
        foreach (['private_wiring', 'strip_overload', 'power_off', 'high_wattage',
                  'trash_at_door', 'smoke_blocked'] as $f) {
            $this->assertTrue((bool) $row['fire_items'][$f]['value'], "勾选项 {$f} 应在列表回显");
        }
        $this->assertTrue((bool) $row['other_appliance'], '勾选项 other_appliance 应在列表回显');
        $this->actingAs($admin)->getJson("/api/room-safety/checks/{$id}")
            ->assertOk()->assertJsonPath('data.id', $id);
        $this->actingAs($admin)->getJson('/api/room-safety/grid')->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($admin)->getJson('/api/room-safety/options')->assertOk()->assertJsonPath('code', 0);

        $this->actingAs($admin)->putJson("/api/safety-checks/{$id}", array_merge($payload, [
            'remark' => '系统测试隐患改', 'private_wiring' => false,
        ]))->assertOk()->assertJsonPath('code', 0);
        $this->assertDatabaseHas('safety_checks', ['id' => $id, 'private_wiring' => 0]);

        $this->actingAs($admin)->deleteJson("/api/safety-checks/{$id}")
            ->assertOk()->assertJsonPath('code', 0);
    }

    // ==================== 12. 公共秩序：每日6点定时生成 + 补齐 + 勾选 + 角色 ====================

    public function test_public_order_daily_six_am_generation_and_backfill(): void
    {
        Carbon::setTestNow('2026-12-16 06:00:00');
        $sec = $this->securityUser();
        $this->artisan('qiantai:generate-public-order-records')->assertSuccessful();
        $res = $this->actingAs($sec)->getJson('/api/public-order/records');
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertCount(1, $res->json('data.list'));
        $this->assertSame('2026-12-16', $res->json('data.list.0.record_date'));
        $this->assertFalse($res->json('data.list.0.morning'));
        $this->assertSame('pending', $res->json('data.list.0.status'));

        // 幂等：同一天 6 点后再次进入不重复生成
        Carbon::setTestNow('2026-12-16 06:05:00');
        $this->artisan('qiantai:generate-public-order-records')->assertSuccessful();
        $this->assertSame(1, PublicOrderRecord::where('user_id', $sec->id)->count());

        // 调度中断 2 天，第 3 天 6 点定时补齐 3 条（12-17/18/19），全未勾选
        Carbon::setTestNow('2026-12-19 06:00:00');
        $this->artisan('qiantai:generate-public-order-records')->assertSuccessful();
        $res2 = $this->actingAs($sec)->getJson('/api/public-order/records');
        $dates = collect($res2->json('data.list'))->pluck('record_date')->sort()->values()->all();
        $this->assertSame(['2026-12-16', '2026-12-17', '2026-12-18', '2026-12-19'], $dates);
        foreach ($res2->json('data.list') as $row) {
            $this->assertFalse($row['morning']);
            $this->assertFalse($row['noon']);
            $this->assertFalse($row['evening']);
        }

        // 勾选：三次全勾=完成
        $todayId = PublicOrderRecord::where('user_id', $sec->id)
            ->where('record_date', '2026-12-19')->value('id');
        $res3 = $this->actingAs($sec)->putJson("/api/public-order/records/{$todayId}", [
            'morning' => true, 'noon' => true, 'evening' => true,
        ]);
        $res3->assertOk()->assertJsonPath('data.status', 'done');
    }

    public function test_public_order_backfill_cap_and_role_scope(): void
    {
        Carbon::setTestNow('2026-12-01 06:00:00');
        $sec = $this->securityUser();
        $this->artisan('qiantai:generate-public-order-records')->assertSuccessful(); // 建 12-01
        Carbon::setTestNow('2026-12-20 06:00:00'); // 距上次 19 天，补 19 条 + 原 1 = 20
        $this->artisan('qiantai:generate-public-order-records')->assertSuccessful();
        $c1 = PublicOrderRecord::where('user_id', $sec->id)->count();
        $this->assertSame(20, $c1);

        Carbon::setTestNow('2027-01-25 06:00:00'); // 距上次 36 天，最多补 30 条
        $this->artisan('qiantai:generate-public-order-records')->assertSuccessful();
        $c2 = PublicOrderRecord::where('user_id', $sec->id)->count();
        $this->assertSame(50, $c2); // 20 + 30

        // 角色范围：内保只看本人；admin 看全部
        $sec2 = $this->securityUser('S9002');
        $this->artisan('qiantai:generate-public-order-records')->assertSuccessful();
        $own = $this->actingAs($sec2)->getJson('/api/public-order/records');
        foreach ($own->json('data.list') as $row) {
            $this->assertSame($sec2->id, $row['user_id']);
        }

        $admin = $this->adminUser();
        $this->grantMenus($admin, 'public-order');
        $all = $this->actingAs($admin)->getJson('/api/public-order/records?pageSize=100');
        $all->assertOk()->assertJsonPath('code', 0);
        $this->assertGreaterThanOrEqual($c2 + 1, $all->json('data.total'));
    }

    // ==================== 13. 消防志愿 / 消防培训 CRUD ====================

    public function test_fire_volunteer_and_training_full_crud(): void
    {
        $admin = $this->adminUser();

        $vol = $this->actingAs($admin)->postJson('/api/fire-volunteers', [
            'student_name' => '系统测试志愿者', 'student_no' => 'SYS30001',
            'service_date' => '2026-12-16', 'service_content' => '消防宣传', 'service_hours' => 2,
        ]);
        $vol->assertOk()->assertJsonPath('code', 0);
        $volId = $vol->json('data.id');
        $this->actingAs($admin)->getJson('/api/fire-volunteers')->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($admin)->putJson("/api/fire-volunteers/{$volId}", [
            'student_name' => '系统测试志愿者改', 'student_no' => 'SYS30001',
            'service_date' => '2026-12-16', 'service_content' => '消防宣传', 'service_hours' => 3,
        ])->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($admin)->deleteJson("/api/fire-volunteers/{$volId}")
            ->assertOk()->assertJsonPath('code', 0);

        $tr = $this->actingAs($admin)->postJson('/api/fire-trainings', [
            'train_date' => '2026-12-16', 'trainer_name' => '系统测试讲师',
            'train_content' => '消防培训', 'train_hours' => 1.5,
        ]);
        $tr->assertOk()->assertJsonPath('code', 0);
        $trId = $tr->json('data.id');
        $this->actingAs($admin)->getJson('/api/fire-trainings')->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($admin)->putJson("/api/fire-trainings/{$trId}", [
            'train_date' => '2026-12-16', 'trainer_name' => '系统测试讲师改',
            'train_content' => '消防培训', 'train_hours' => 2,
        ])->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($admin)->deleteJson("/api/fire-trainings/{$trId}")
            ->assertOk()->assertJsonPath('code', 0);
    }

    // ==================== 14. 通知公告 CRUD + 发布/撤回/置顶 + 阅读 ====================

    public function test_notice_full_crud_publish_pin_and_read(): void
    {
        $admin = $this->adminUser();
        $created = $this->actingAs($admin)->postJson('/api/notices', [
            'title' => '系统测试公告', 'content' => '公告正文', 'is_pinned' => false,
        ]);
        $created->assertOk()->assertJsonPath('code', 0);
        $id = $created->json('data.id');
        $this->assertDatabaseHas('notices', ['id' => $id, 'status' => 'draft']);

        $this->actingAs($admin)->postJson("/api/notices/{$id}/publish")
            ->assertOk()->assertJsonPath('code', 0);
        $this->assertDatabaseHas('notices', ['id' => $id, 'status' => 'published']);

        $staff = $this->grantMenus(User::factory()->create(), ['notice']);
        $this->actingAs($staff)->getJson('/api/notices')->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($staff)->getJson("/api/notices/{$id}")->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($staff)->postJson("/api/notices/{$id}/read")->assertOk()->assertJsonPath('code', 0);

        $this->actingAs($admin)->postJson("/api/notices/{$id}/pin", ['is_pinned' => true])
            ->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($admin)->postJson("/api/notices/{$id}/withdraw")
            ->assertOk()->assertJsonPath('code', 0);

        $this->actingAs($admin)->putJson("/api/notices/{$id}", [
            'title' => '系统测试公告改', 'content' => '公告正文改',
        ])->assertOk()->assertJsonPath('code', 0);

        $this->actingAs($admin)->deleteJson("/api/notices/{$id}")
            ->assertOk()->assertJsonPath('code', 0);
    }

    // ==================== 15. 工作台 / 工作统计 / 个人中心统计 ====================

    public function test_dashboard_work_stats_and_personal_center(): void
    {
        $admin = $this->adminUser();

        $dash = $this->actingAs($admin)->getJson('/api/dashboard');
        $dash->assertOk()->assertJsonPath('code', 0);
        $this->assertArrayHasKey('stats', $dash->json('data'));
        $this->assertArrayHasKey('quick_entries', $dash->json('data'));
        $this->assertNotNull($dash->json('data.stats'));

        $stats = $this->actingAs($admin)->getJson('/api/work/stats?year=2026');
        $stats->assertOk()->assertJsonPath('code', 0);
        $data = $stats->json('data');
        foreach (['volunteer', 'training', 'safety', 'duty'] as $key) {
            $this->assertArrayHasKey($key, $data, "工作统计应含 {$key}");
        }
        $this->actingAs($admin)->getJson('/api/work/assess-stats?year=2026&mode=year')
            ->assertOk()->assertJsonPath('code', 0);

        $staff = $this->staffUser();
        $staffDash = $this->actingAs($staff)->getJson('/api/dashboard');
        $staffDash->assertOk()->assertJsonPath('code', 0);
        $this->assertNull($staffDash->json('data.stats'));

        $this->actingAs($staff)->getJson('/api/me/center')->assertOk()->assertJsonPath('code', 0);
    }

    // ==================== 16. 个人备忘 / 工作总结 CRUD（本人隔离）====================

    public function test_memo_and_summary_crud_with_owner_isolation(): void
    {
        $admin = $this->adminUser();
        $other = User::factory()->create();

        $memo = $this->actingAs($admin)->postJson('/api/me/memos', [
            'title' => '系统测试备忘', 'content' => '内容', 'is_pinned' => true,
        ]);
        $memo->assertOk()->assertJsonPath('code', 0);
        $memoId = $memo->json('data.id');
        $this->actingAs($admin)->getJson('/api/me/memos')->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($admin)->putJson("/api/me/memos/{$memoId}", [
            'title' => '系统测试备忘改', 'content' => '内容改',
        ])->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($other)->putJson("/api/me/memos/{$memoId}", [
            'title' => '越权', 'content' => '越权',
        ])->assertOk()->assertJsonPath('code', 1002);
        $this->actingAs($admin)->deleteJson("/api/me/memos/{$memoId}")
            ->assertOk()->assertJsonPath('code', 0);

        $sum = $this->actingAs($admin)->postJson('/api/me/summaries', [
            'title' => '系统测试总结', 'description' => '本周工作', 'photo_type' => 'work',
            'period_type' => 'week', 'period_start' => '2026-12-10', 'period_end' => '2026-12-16',
        ]);
        $sum->assertOk()->assertJsonPath('code', 0);
        $sumId = $sum->json('data.id');
        $this->actingAs($admin)->getJson('/api/me/summaries')->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($admin)->putJson("/api/me/summaries/{$sumId}", [
            'title' => '系统测试总结改', 'description' => '本周工作改', 'photo_type' => 'work',
        ])->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($admin)->deleteJson("/api/me/summaries/{$sumId}")
            ->assertOk()->assertJsonPath('code', 0);
    }

    // ==================== 17. 待办完成（跨模块共用）====================

    public function test_todo_feed_and_complete(): void
    {
        $admin = $this->adminUser();
        $room = Room::create(['room_code' => 'TODO701', 'room_no' => 'TODO701', 'type' => 'dorm', 'beds' => 4, 'floor' => 7]);

        $this->actingAs($admin)->postJson('/api/room-cards', [
            'type' => 'borrow', 'happened_at' => '2026-12-16', 'room_id' => $room->id,
            'student_no' => 'SYS40001', 'total_card' => 'TODO701', 'name' => '李四',
            'contact' => '13800000000', 'is_returned' => false,
        ])->assertOk()->assertJsonPath('code', 0);

        $feed = $this->actingAs($admin)->getJson('/api/todos');
        $feed->assertOk()->assertJsonPath('code', 0);
        $this->assertNotEmpty($feed->json('data.list'), '借卡未还应生成待办');
        $todoId = \App\Models\Todo::where('source_type', 'App\\Models\\RoomCard')->value('id');
        $this->assertNotNull($todoId, '借卡未还应生成待办');

        $this->actingAs($admin)->postJson("/api/todos/{$todoId}/complete")
            ->assertOk()->assertJsonPath('code', 0);
        $this->assertDatabaseHas('todos', ['id' => $todoId, 'status' => 'completed']);

        $this->actingAs($admin)->postJson('/api/todos/complete-all')
            ->assertOk()->assertJsonPath('code', 0);
    }
}
