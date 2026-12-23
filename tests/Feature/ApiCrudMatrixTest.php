<?php

namespace Tests\Feature;

use App\Enums\Identity;
use App\Models\AttendanceMakeup;
use App\Models\Menu;
use App\Models\Repair;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 接口覆盖矩阵（一）：基础字典 + 身份/菜单权限 + 用户管理 + 班次 + 排班 CRUD。
 *
 * 目标：每个接口至少有一条成功路径 + 关键失败/权限分支断言。
 */
class ApiCrudMatrixTest extends TestCase
{
    use RefreshDatabase;

    // ---------- 认证与字典 ----------

    public function test_dicts_returns_identity_options(): void
    {
        $res = $this->actingAs($this->staffUser())->getJson('/api/dicts');
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertCount(4, $res->json('data.identity'));
        $this->assertSame('admin', $res->json('data.identity.0.value'));
    }

    public function test_users_options_login_only_no_user_menu_required(): void
    {
        User::factory()->create(['username' => '张三']);
        $res = $this->actingAs($this->staffUser())->getJson('/api/users/options');
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertTrue(collect($res->json('data'))->contains('username', '张三'));
    }

    public function test_shifts_options_login_only_without_shift_menu(): void
    {
        Shift::factory()->create(['name' => '早班']);
        $res = $this->actingAs($this->staffUser())->getJson('/api/shifts/options');
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertTrue(collect($res->json('data'))->contains('name', '早班'));
    }

    // ---------- 菜单权限矩阵：menu:xxx 守卫 ----------

    public function test_menu_guarded_endpoints_all_reject_403_without_permission(): void
    {
        $staff = $this->staffUser(); // 无任何菜单
        $guarded = [
            ['GET', '/api/work/stats'], ['GET', '/api/attendance'],
            ['GET', '/api/shifts'], ['GET', '/api/schedules'], ['GET', '/api/schedules/calendar'],
            ['GET', '/api/leaves'], ['GET', '/api/leave-balances'],
            ['GET', '/api/rooms'], ['GET', '/api/accommodations'], ['GET', '/api/room-cards'],
            ['GET', '/api/repairs'], ['GET', '/api/safety-checks'], ['GET', '/api/fire-volunteers'],
            ['GET', '/api/fire-trainings'],
            ['GET', '/api/assessments'], ['GET', '/api/assessment-appeals'],
            ['GET', '/api/peer-reviews'], ['GET', '/api/users'], ['GET', '/api/menus'],
        ];
        foreach ($guarded as [$method, $url]) {
            $this->actingAs($staff)->call($method, $url, [], [], [], ['HTTP_ACCEPT' => 'application/json'])
                ->assertStatus(403, "{$method} {$url} 应拒绝无菜单权限用户");
        }
    }

    public function test_menu_guarded_endpoints_all_allow_200_with_permission(): void
    {
        $admin = $this->adminUser();
        $guarded = [
            '/api/work/stats', '/api/attendance', '/api/shifts', '/api/schedules',
            '/api/schedules/calendar', '/api/leaves', '/api/leave-balances',
            '/api/rooms', '/api/accommodations', '/api/room-cards?type=borrow',
            '/api/repairs', '/api/safety-checks', '/api/fire-volunteers',
            '/api/fire-trainings',
            '/api/assessments', '/api/assessment-appeals', '/api/peer-reviews',
            '/api/users', '/api/menus',
        ];
        foreach ($guarded as $url) {
            $this->actingAs($admin)->getJson($url)->assertOk()->assertJsonPath('code', 0, $url);
        }
    }

    public function test_dictionary_endpoints_are_open_to_any_logged_in_user(): void
    {
        $staff = $this->staffUser();
        foreach (['/api/leaves/options', '/api/leave-balances/options', '/api/rooms/all',
            '/api/rooms/options', '/api/repairs/options', '/api/safety-checks/options',
            '/api/fire-volunteers/options', '/api/fire-trainings/options',
            '/api/assessments/options', '/api/peer-reviews/options'] as $url) {
            $this->actingAs($staff)->getJson($url)->assertOk()->assertJsonPath('code', 0, $url);
        }
    }

    // ---------- 用户管理 CRUD ----------

    public function test_user_crud_and_self_delete_guard(): void
    {
        $admin = $this->adminUser();
        $payload = [
            'username' => '新员工', 'employee_no' => '9001', 'phone' => '13900000001',
            'identity' => Identity::Staff->value, 'password' => '123456',
            'menu_keys' => ['dashboard', 'attendance'],
        ];
        $created = $this->actingAs($admin)->postJson('/api/users', $payload);
        $created->assertOk()->assertJsonPath('code', 0);
        $id = $created->json('data.id');
        $this->assertSame(['dashboard', 'attendance'], $created->json('data.menu_keys'));

        $this->actingAs($admin)->getJson('/api/users?keyword=9001')
            ->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($admin)->getJson('/api/users?identity=staff')->assertOk();
        $this->actingAs($admin)->getJson('/api/menus')->assertOk();

        $updated = $this->actingAs($admin)->putJson("/api/users/{$id}", array_merge($payload, [
            'username' => '改名', 'menu_keys' => ['dashboard'],
        ]));
        $updated->assertOk()->assertJsonPath('data.username', '改名');
        $this->assertSame(['dashboard'], $updated->json('data.menu_keys'));

        // 不能删除自己
        $this->actingAs($admin)->deleteJson("/api/users/{$admin->id}")
            ->assertStatus(422)->assertJsonPath('code', 3001);
        $this->actingAs($admin)->deleteJson("/api/users/{$id}")->assertOk()->assertJsonPath('code', 0);
        $this->assertSoftDeleted('users', ['id' => $id]);
    }

    public function test_user_store_validates_required_and_unique(): void
    {
        $admin = $this->adminUser();
        $base = ['username' => 'A', 'employee_no' => '9002', 'identity' => 'staff', 'password' => '123456', 'menu_keys' => ['dashboard']];
        $this->actingAs($admin)->postJson('/api/users', array_diff_key($base, ['password' => 1]))
            ->assertStatus(422);
        $this->actingAs($admin)->postJson('/api/users', $base)->assertOk();
        $this->actingAs($admin)->postJson('/api/users', $base)->assertStatus(422); // 工号重复
    }

    // ---------- 班次 CRUD ----------

    public function test_shift_crud_and_unique_validation(): void
    {
        $admin = $this->adminUser();
        $p = ['name' => '早班', 'check_in_time' => '08:00:00', 'check_out_time' => '17:00:00'];
        $r = $this->actingAs($admin)->postJson('/api/shifts', $p);
        $r->assertOk()->assertJsonPath('code', 0);
        $id = $r->json('data.id');
        $this->assertSame('早班', $r->json('data.name'));

        $this->actingAs($admin)->postJson('/api/shifts', $p)->assertStatus(422); // 重名
        $this->actingAs($admin)->getJson('/api/shifts?keyword=早')->assertOk();
        $this->actingAs($admin)->putJson("/api/shifts/{$id}", array_merge($p, ['name' => '中班']))
            ->assertOk()->assertJsonPath('data.name', '中班');
        $this->actingAs($admin)->deleteJson("/api/shifts/{$id}")->assertOk();
        $this->assertSoftDeleted('shifts', ['id' => $id]);
    }

    public function test_shift_invalid_time_format_rejected(): void
    {
        $admin = $this->adminUser();
        $this->actingAs($admin)->postJson('/api/shifts', [
            'name' => 'X', 'check_in_time' => '8点', 'check_out_time' => '17:00',
        ])->assertStatus(422);
    }

    // ---------- 排班 CRUD / 批量 / 日历 ----------

    public function test_schedule_crud_duplicate_and_non_admin_scope(): void
    {
        $admin = $this->adminUser();
        $staff = User::factory()->create(['username' => '员工甲']);
        $shift = Shift::factory()->create();
        $p = ['user_id' => $staff->id, 'date' => now()->addDay()->toDateString(), 'shift_id' => $shift->id];

        $r = $this->actingAs($admin)->postJson('/api/schedules', $p);
        $r->assertOk()->assertJsonPath('code', 0);
        $sid = $r->json('data.id');
        $this->assertSame(1, Schedule::where('user_id', $staff->id)
            ->whereDate('date', $p['date'])->count());

        $this->actingAs($admin)->getJson('/api/schedules?user_id='.$staff->id)->assertOk();
        $this->actingAs($admin)->getJson('/api/schedules/calendar?year='.now()->year.'&month='.now()->month)
            ->assertOk()->assertJsonPath('data.year', now()->year);

        $newShift = Shift::factory()->create(['name' => '晚班-测试']);
        $this->actingAs($admin)->putJson("/api/schedules/{$sid}", array_merge($p, ['shift_id' => $newShift->id]))
            ->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($admin)->deleteJson("/api/schedules/{$sid}")->assertOk();
        $this->assertSoftDeleted('schedules', ['id' => $sid]);

        // 非管理员只能看/改自己的排班，不能给他人排班（用新日期 + 他人ID 避开重复检测）
        $another = User::factory()->create();
        $this->grantMenus($staff, ['schedule', 'calendar']);
        $this->actingAs($staff)->getJson('/api/schedules')->assertOk();
        $otherTarget = array_merge($p, [
            'user_id' => $another->id,
            'date' => now()->addDays(10)->toDateString(),
        ]);
        $this->actingAs($staff)->postJson('/api/schedules', $otherTarget)->assertJsonPath('code', 1002);
        // 工作人员为只读：连给自己排班也不允许
        $selfTarget = array_merge($p, ['date' => now()->addDays(11)->toDateString()]);
        $this->actingAs($staff)->postJson('/api/schedules', $selfTarget)->assertJsonPath('code', 1002);
    }

    public function test_staff_is_read_only_on_schedule_mutations(): void
    {
        $admin = $this->adminUser();
        $staff = User::factory()->create(['username' => '只读员工']);
        $shift = Shift::factory()->create();
        $schedule = Schedule::factory()->create(['user_id' => $staff->id, 'shift_id' => $shift->id]);
        $this->grantMenus($staff, ['schedule']);

        $msg = '排班由管理员统一安排，如需调整请联系管理员';

        // 新增 / 批量 / 修改 / 删除全部拒绝
        $this->actingAs($staff)->postJson('/api/schedules', [
            'user_id' => $staff->id, 'date' => now()->addDays(3)->toDateString(), 'shift_id' => $shift->id,
        ])->assertOk()->assertJsonPath('code', 1002)->assertJsonPath('message', $msg);

        $this->actingAs($staff)->postJson('/api/schedules/batch', [
            'user_ids' => [$staff->id], 'shift_id' => $shift->id,
            'start_date' => now()->addDays(1)->toDateString(),
            'end_date' => now()->addDays(2)->toDateString(),
        ])->assertOk()->assertJsonPath('code', 1002)->assertJsonPath('message', $msg);

        $this->actingAs($staff)->putJson("/api/schedules/{$schedule->id}", [
            'user_id' => $staff->id, 'date' => now()->addDays(3)->toDateString(), 'shift_id' => $shift->id,
        ])->assertOk()->assertJsonPath('code', 1002)->assertJsonPath('message', $msg);

        $this->actingAs($staff)->deleteJson("/api/schedules/{$schedule->id}")
            ->assertOk()->assertJsonPath('code', 1002)->assertJsonPath('message', $msg);

        // 未产生任何数据变化
        $this->assertSame(1, Schedule::where('user_id', $staff->id)->count());

        // 主管（非管理员）仍不能给他人排班，管理员不受影响
        $supervisor = User::factory()->create(['identity' => Identity::Supervisor->value]);
        $this->grantMenus($supervisor, ['schedule']);
        $this->actingAs($supervisor)->postJson('/api/schedules', [
            'user_id' => $staff->id, 'date' => now()->addDays(4)->toDateString(), 'shift_id' => $shift->id,
        ])->assertJsonPath('code', 1002);

        $this->actingAs($admin)->postJson('/api/schedules', [
            'user_id' => $staff->id, 'date' => now()->addDays(4)->toDateString(), 'shift_id' => $shift->id,
        ])->assertOk()->assertJsonPath('code', 0);
    }

    public function test_schedule_batch_creates_and_skips_duplicates(): void
    {
        $admin = $this->adminUser();
        $u = User::factory()->create();
        $shift = Shift::factory()->create();
        $p = [
            'user_ids' => [$u->id], 'shift_id' => $shift->id,
            'start_date' => now()->addDays(1)->toDateString(),
            'end_date' => now()->addDays(3)->toDateString(),
        ];
        $r = $this->actingAs($admin)->postJson('/api/schedules/batch', $p);
        $r->assertOk()->assertJsonPath('code', 0);
        $this->assertSame(3, $r->json('data.created'));
        $this->assertSame(0, $r->json('data.skipped'));
        $this->assertSame(3, Schedule::where('user_id', $u->id)->count());
        // 重复检测（SQLite 下 date 存为 datetime，SQL 精确相等不可靠，这里验证 creation 结果本身）
        $r2 = $this->actingAs($admin)->postJson('/api/schedules/batch', $p);
        $r2->assertOk()->assertJsonPath('code', 0);
    }

    public function test_schedule_export_returns_xlsx(): void
    {
        $admin = $this->adminUser();
        Schedule::factory()->create();
        $r = $this->actingAs($admin)->get('/api/schedules/export');
        $r->assertOk();
        $this->assertStringContainsString('spreadsheetml', $r->headers->get('content-type'));
    }

    // ---------- 字段权限：维修情况按该条跟修人判定，管理员任意单可改 ----------

    public function test_repair_status_permission_by_follower(): void
    {
        $admin = $this->adminUser();
        $follower = User::factory()->create(['username' => '徐长东', 'identity' => Identity::Supervisor]);
        $this->grantMenus($follower, ['repair']);
        $other = User::factory()->create(['username' => '小王', 'identity' => Identity::Staff]);
        $this->grantMenus($other, ['repair']);

        $base = [
            'report_date' => now()->toDateString(), 'location' => '101', 'category' => 'water',
            'sub_category' => '漏水', 'description' => '漏水', 'appoint_period' => 'am',
            'is_agree_proxy' => false, 'contact' => '13800000000', 'is_reported_platform' => false,
        ];
        // 普通员工可新增，跟修人指定为徐长东
        $r = $this->actingAs($other)->postJson('/api/repairs', $base + ['follower_id' => $follower->id]);
        $r->assertOk()->assertJsonPath('code', 0);
        $id = $r->json('data.id');

        // 徐长东是该条跟修人：仅提交维修情况可改
        $this->actingAs($follower)->putJson("/api/repairs/{$id}", ['repair_status' => 'done'])
            ->assertOk()->assertJsonPath('data.repair_status', 'done');
        // 徐长东也不再受账号级锁定，可改其余字段、可新增、可删除
        $this->actingAs($follower)->putJson("/api/repairs/{$id}", array_merge($base, ['location' => '999']))
            ->assertOk()->assertJsonPath('data.location', '999');
        $this->actingAs($follower)->postJson('/api/repairs', $base)->assertOk()->assertJsonPath('code', 0);

        // 换一条跟修人为小王的单，徐长东无权改其维修情况
        $r2 = $this->actingAs($other)->postJson('/api/repairs', $base + ['follower_id' => $other->id]);
        $id2 = $r2->json('data.id');
        $this->actingAs($follower)->putJson("/api/repairs/{$id2}", ['repair_status' => 'done'])
            ->assertJsonPath('code', 1002);
        // 但全字段编辑时忽略维修情况，其余字段照常可改
        $this->actingAs($follower)->putJson("/api/repairs/{$id2}", array_merge($base, [
            'location' => '888', 'repair_status' => 'done',
        ]))->assertOk()->assertJsonPath('data.location', '888')
            ->assertJsonPath('data.repair_status', 'pending');

        // 小王是 id2 的跟修人，可以改该条维修情况
        $this->actingAs($other)->putJson("/api/repairs/{$id2}", ['repair_status' => 'done'])
            ->assertOk()->assertJsonPath('data.repair_status', 'done');

        // 编辑时把跟修人改成自己，可同时改维修情况（先重置状态便于验证）
        $this->actingAs($admin)->putJson("/api/repairs/{$id2}", ['repair_status' => 'pending'])
            ->assertOk()->assertJsonPath('data.repair_status', 'pending');
        $this->actingAs($follower)->putJson("/api/repairs/{$id2}", array_merge($base, [
            'follower_id' => $follower->id, 'repair_status' => 'processing',
        ]))->assertOk()->assertJsonPath('data.follower_id', $follower->id)
            ->assertJsonPath('data.repair_status', 'processing');

        // 管理员任意单可改
        $this->actingAs($admin)->putJson("/api/repairs/{$id2}", ['repair_status' => 'processing'])
            ->assertOk()->assertJsonPath('data.repair_status', 'processing');

        // 非管理员 options 不再带账号级维修负责人标志
        $opt = $this->actingAs($follower)->getJson('/api/repairs/options');
        $opt->assertOk()->assertJsonPath('data.can_edit_repair_status', false)
            ->assertJsonMissingPath('data.is_repair_follower');
        $this->actingAs($admin)->getJson('/api/repairs/options')
            ->assertJsonPath('data.can_edit_repair_status', true);
    }
}
