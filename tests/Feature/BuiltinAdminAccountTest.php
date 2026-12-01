<?php

namespace Tests\Feature;

use App\Enums\Identity;
use App\Models\Menu;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 超级管理员（内置工号 admin）规则：
 *  - 可登录、在用户管理列表可见、带 is_super / is_builtin 标记
 *  - 权限全开：不依赖菜单勾选，任意 menu:xxx 路由放行、/me 返回全部菜单
 *  - 本人可编辑自己（含改密码），工号/身份锁定；他人不可编辑
 *  - 不可删除（后端硬拦截）
 *  - 不出现在任何选人下拉
 *  - 不接收系统自动派发的待办
 */
class BuiltinAdminAccountTest extends TestCase
{
    use RefreshDatabase;

    private function builtin(): User
    {
        return User::factory()->create([
            'employee_no' => User::BUILTIN_EMPLOYEE_NO,
            'username' => '系统管理员',
            'identity' => Identity::Admin,
            'password' => bcrypt('12345678'),
        ]);
    }

    public function test_builtin_constant_and_helper(): void
    {
        $u = $this->builtin();
        $this->assertSame('admin', User::BUILTIN_EMPLOYEE_NO);
        $this->assertTrue($u->isBuiltin());
        $this->assertFalse(User::factory()->create(['employee_no' => '1001'])->isBuiltin());
    }

    public function test_builtin_can_login(): void
    {
        $this->builtin();
        $res = $this->postJson('/api/login', [
            'employee_no' => 'admin',
            'password' => '12345678',
        ]);
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('admin', $res->json('data.employee_no'));
    }

    public function test_builtin_visible_in_user_list_with_flag(): void
    {
        $this->builtin();
        $admin = $this->adminUser();
        $res = $this->actingAs($admin)->getJson('/api/users');
        $res->assertOk()->assertJsonPath('code', 0);
        // 超管固定置顶（工号 admin 是字母，若不特殊处理会排在数字工号之后）
        $this->assertSame('admin', $res->json('data.list.0.employee_no'));
        $builtinRow = collect($res->json('data.list'))->firstWhere('employee_no', 'admin');
        $this->assertNotNull($builtinRow);
        $this->assertTrue($builtinRow['is_builtin']);
        $this->assertTrue($builtinRow['is_super']);
        $normalRow = collect($res->json('data.list'))->firstWhere('employee_no', $admin->employee_no);
        $this->assertFalse($normalRow['is_builtin']);
        $this->assertFalse($normalRow['is_super']);
    }

    /** 超级管理员权限全开：未勾选任何菜单，hasMenu/menuKeys 仍然全放行 */
    public function test_super_admin_has_all_menu_permissions_without_grants(): void
    {
        $u = $this->builtin(); // 工厂默认无菜单勾选
        $this->assertSame([], $u->menus()->pluck('key')->all());
        $this->assertTrue($u->hasMenu('user'));
        $this->assertTrue($u->hasMenu('work'));
        $this->assertTrue($u->hasMenu('any-future-key'));

        foreach (Menu::pluck('key') as $key) {
            $this->assertContains($key, $u->menuKeys());
        }
    }

    /** /me 下发 is_super 标记与全部菜单（侧边栏据此全开） */
    public function test_me_returns_super_flag_and_all_menus(): void
    {
        $u = $this->builtin();
        $menuCount = Menu::count();
        $this->assertGreaterThan(0, $menuCount);

        $res = $this->actingAs($u)->getJson('/api/me');
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertTrue($res->json('data.is_super'));
        $this->assertCount($menuCount, $res->json('data.menus'));
    }

    /** 超级管理员本人可编辑自己（含改密码），工号/身份锁定 */
    public function test_super_admin_can_edit_self_with_locked_employee_no(): void
    {
        $u = $this->builtin();
        Menu::updateOrCreate(['key' => 'dashboard'], ['label' => '工作台', 'sort' => 1]);
        $res = $this->actingAs($u)->putJson('/api/users/'.$u->id, [
            'username' => '改名超管',
            'employee_no' => 'hacked',
            'identity' => 'staff',
            'password' => 'newpass123',
            'menu_keys' => ['dashboard'],
        ]);
        $res->assertOk()->assertJsonPath('code', 0);
        $fresh = $u->fresh();
        $this->assertSame('改名超管', $fresh->username);
        $this->assertSame('admin', $fresh->employee_no);
        $this->assertSame('admin', $fresh->identity->value);

        // 新密码可登录
        $this->postJson('/api/login', ['employee_no' => 'admin', 'password' => 'newpass123'])
            ->assertOk()->assertJsonPath('code', 0);
    }

    /** 他人不可编辑超级管理员 */
    public function test_other_admin_cannot_edit_super_admin(): void
    {
        $u = $this->builtin();
        $admin = $this->adminUser();
        $res = $this->actingAs($admin)->putJson('/api/users/'.$u->id, [
            'username' => '被篡改',
            'employee_no' => 'admin',
            'identity' => 'admin',
            'menu_keys' => ['dashboard'],
        ]);
        $res->assertOk()->assertJsonPath('code', 3005);
        $this->assertSame('系统管理员', $u->fresh()->username);
    }

    public function test_super_admin_cannot_be_deleted(): void
    {
        $u = $this->builtin();
        $admin = $this->adminUser();
        $res = $this->actingAs($admin)->deleteJson('/api/users/'.$u->id);
        $res->assertOk()->assertJsonPath('code', 3005);
        $this->assertNotNull(User::find($u->id));
    }

    /** 6 处选人下拉均不含内置账号 */
    public function test_builtin_excluded_from_all_picker_dropdowns(): void
    {
        $this->builtin();
        $normal = User::factory()->create(['username' => '普通员工', 'employee_no' => '1001']);
        $admin = $this->adminUser();

        // 1. users/options
        $res = $this->actingAs($admin)->getJson('/api/users/options');
        $this->assertFalse(collect($res->json('data'))->contains('employee_no', 'admin'));
        $this->assertTrue(collect($res->json('data'))->contains('username', '普通员工'));

        // 2. leaves/options
        $res = $this->actingAs($admin)->getJson('/api/leaves/options');
        $this->assertFalse(collect($res->json('data.users'))->contains('employee_no', 'admin'));

        // 3. leave-balances/options
        $res = $this->actingAs($admin)->getJson('/api/leave-balances/options');
        $this->assertFalse(collect($res->json('data'))->contains('employee_no', 'admin'));

        // 4. repairs/options
        $res = $this->actingAs($admin)->getJson('/api/repairs/options');
        $this->assertFalse(collect($res->json('data.followers'))->contains('name', '系统管理员'));

        // 5. material-stocks/options
        $res = $this->actingAs($admin)->getJson('/api/material-stocks/options');
        $this->assertNotContains('系统管理员', $res->json('data.managers'));

        // 6. safety-checks/options
        $res = $this->actingAs($admin)->getJson('/api/safety-checks/options');
        $this->assertFalse(collect($res->json('data.users'))->contains('name', '系统管理员'));
    }

    public function test_builtin_excluded_from_repair_todo_recipients(): void
    {
        $this->builtin();
        $admin = $this->adminUser(); // 工号来自 factory，非 admin
        $ids = User::repairTodoRecipients()->all();
        $this->assertContains($admin->id, $ids);
        $this->assertNotContains(User::where('employee_no', 'admin')->value('id'), $ids);
    }
}
