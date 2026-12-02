<?php

namespace Tests\Feature;

use App\Models\Menu;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 用户管理 + 登录 + 菜单权限 全覆盖
 * 覆盖：三种身份登录、超管保护、密码留空/改密、权限即时生效、软删禁止登录、筛选、人员字典口径。
 */
class UserManagementCoverageTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'username' => '测试员工',
            'employee_no' => '3001',
            'phone' => '13900003001',
            'identity' => 'staff',
            'password' => 'pass-123456',
            'menu_keys' => ['dashboard'],
        ], $overrides);
    }

    public function test_three_identities_can_login_and_get_own_profile(): void
    {
        $admin = User::factory()->admin()->create(['employee_no' => '2001', 'password' => 'pass-123456']);
        $supervisor = User::factory()->supervisor()->create(['employee_no' => '2002', 'password' => 'pass-123456']);
        $staff = User::factory()->create(['employee_no' => '2003', 'password' => 'pass-123456']);

        $cases = [[$admin, 'admin', true], [$supervisor, 'supervisor', false], [$staff, 'staff', false]];

        foreach ($cases as [$user, $identity, $isAdmin]) {
            $res = $this->postJson('/api/login', [
                'employee_no' => $user->employee_no,
                'password' => 'pass-123456',
            ]);

            $res->assertOk()
                ->assertJsonPath('code', 0)
                ->assertJsonPath('data.identity', $identity)
                ->assertJsonPath('data.is_admin', $isAdmin)
                ->assertJsonMissing(['password']);
        }
    }

    public function test_user_menu_required_for_user_management(): void
    {
        $staff = $this->staffUser();

        $this->actingAs($staff)->getJson('/api/users')->assertStatus(403)->assertJsonPath('code', 1002);
        $this->actingAs($staff)->getJson('/api/menus')->assertStatus(403)->assertJsonPath('code', 1002);
    }

    public function test_super_admin_cannot_be_edited_or_deleted_by_others(): void
    {
        $super = User::factory()->admin()->create([
            'employee_no' => User::BUILTIN_EMPLOYEE_NO,
            'username' => '系统管理员',
        ]);
        $admin = $this->adminUser();

        $this->actingAs($admin)->putJson("/api/users/{$super->id}", $this->payload([
            'employee_no' => User::BUILTIN_EMPLOYEE_NO,
            'identity' => 'admin',
            'username' => '被改名',
            'menu_keys' => ['dashboard'],
        ]))->assertOk()->assertJsonPath('code', 3005);

        $this->actingAs($admin)->deleteJson("/api/users/{$super->id}")
            ->assertOk()->assertJsonPath('code', 3005);

        $this->assertSame('系统管理员', $super->fresh()->username);
    }

    public function test_super_admin_edits_self_and_keeps_builtin_identity(): void
    {
        $this->seedMenus();
        $super = User::factory()->admin()->create([
            'employee_no' => User::BUILTIN_EMPLOYEE_NO,
            'username' => '系统管理员',
        ]);

        $res = $this->actingAs($super)->putJson("/api/users/{$super->id}", $this->payload([
            'employee_no' => 'admin',
            'identity' => 'admin',
            'username' => '超级管理员',
            'menu_keys' => ['dashboard'],
        ]));

        $res->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.employee_no', User::BUILTIN_EMPLOYEE_NO)
            ->assertJsonPath('data.identity', 'admin')
            ->assertJsonPath('data.is_super', true);

        // 超管菜单永远全开，不受勾选影响
        $this->assertCount(count(self::MENU_KEYS), $res->json('data.menu_keys'));
    }

    public function test_blank_password_keeps_old_password_and_new_password_takes_effect(): void
    {
        $admin = $this->adminUser();
        $created = $this->actingAs($admin)->postJson('/api/users', $this->payload(['employee_no' => '3010']));
        $created->assertOk()->assertJsonPath('code', 0);
        $id = $created->json('data.id');

        // 密码留空：沿用旧密码
        $this->actingAs($admin)->putJson("/api/users/{$id}", $this->payload([
            'employee_no' => '3010',
            'username' => '改名后',
            'password' => '',
        ]))->assertOk()->assertJsonPath('code', 0);

        $this->postJson('/api/login', ['employee_no' => '3010', 'password' => 'pass-123456'])
            ->assertOk()->assertJsonPath('code', 0);

        // 设置新密码：新密码生效、旧密码失效
        $this->actingAs($admin)->putJson("/api/users/{$id}", $this->payload([
            'employee_no' => '3010',
            'password' => 'new-pass-888',
        ]))->assertOk()->assertJsonPath('code', 0);

        $this->postJson('/api/login', ['employee_no' => '3010', 'password' => 'new-pass-888'])
            ->assertOk()->assertJsonPath('code', 0);

        $this->postJson('/api/login', ['employee_no' => '3010', 'password' => 'pass-123456'])
            ->assertStatus(422)->assertJsonPath('code', 1004);
    }

    public function test_menu_permission_grant_and_revoke_take_effect_immediately(): void
    {
        $admin = $this->adminUser();
        $created = $this->actingAs($admin)->postJson('/api/users', $this->payload([
            'employee_no' => '3011',
            'menu_keys' => ['dashboard'],
        ]));
        $id = $created->json('data.id');
        $user = User::findOrFail($id);

        $this->actingAs($user)->getJson('/api/attendance')->assertStatus(403);

        // 勾上「考勤统计」→ 立即可访问
        $this->actingAs($admin)->putJson("/api/users/{$id}", $this->payload([
            'employee_no' => '3011',
            'menu_keys' => ['attendance'],
        ]))->assertOk()->assertJsonPath('code', 0);

        $this->actingAs($user->fresh())->getJson('/api/attendance')->assertOk()->assertJsonPath('code', 0);

        // 收回 → 立即 403
        $this->actingAs($admin)->putJson("/api/users/{$id}", $this->payload([
            'employee_no' => '3011',
            'menu_keys' => ['dashboard'],
        ]))->assertOk();

        $this->actingAs($user->fresh())->getJson('/api/attendance')->assertStatus(403);
    }

    public function test_soft_deleted_user_cannot_login(): void
    {
        $admin = $this->adminUser();
        $created = $this->actingAs($admin)->postJson('/api/users', $this->payload(['employee_no' => '3012']));
        $id = $created->json('data.id');

        $this->actingAs($admin)->deleteJson("/api/users/{$id}")->assertOk()->assertJsonPath('code', 0);
        $this->assertSoftDeleted('users', ['id' => $id]);

        $this->postJson('/api/login', ['employee_no' => '3012', 'password' => 'pass-123456'])
            ->assertStatus(422)->assertJsonPath('code', 1004);
    }

    public function test_keyword_and_identity_filters(): void
    {
        $admin = $this->adminUser();
        User::factory()->supervisor()->create(['username' => '王主管', 'employee_no' => '4001']);
        User::factory()->create(['username' => '李员工', 'employee_no' => '4002']);

        $byIdentity = $this->actingAs($admin)->getJson('/api/users?identity=supervisor');
        $byIdentity->assertOk()->assertJsonPath('code', 0);
        $names = collect($byIdentity->json('data.list'))->pluck('username')->all();
        $this->assertContains('王主管', $names);
        $this->assertNotContains('李员工', $names);

        $byKeyword = $this->actingAs($admin)->getJson('/api/users?keyword=4002');
        $byKeyword->assertOk();
        $this->assertSame(['李员工'], collect($byKeyword->json('data.list'))->pluck('username')->all());

        $byName = $this->actingAs($admin)->getJson('/api/users?keyword=王主');
        $byName->assertOk();
        $this->assertSame(['王主管'], collect($byName->json('data.list'))->pluck('username')->all());
    }

    public function test_user_options_excludes_builtin_and_deleted(): void
    {
        User::factory()->admin()->create([
            'employee_no' => User::BUILTIN_EMPLOYEE_NO,
            'username' => '系统管理员',
        ]);
        $alive = User::factory()->create(['username' => '在职员工']);
        $removed = User::factory()->create(['username' => '已删除员工']);
        $removed->delete();

        $res = $this->actingAs($this->staffUser())->getJson('/api/users/options');
        $res->assertOk()->assertJsonPath('code', 0);

        $names = collect($res->json('data'))->pluck('username')->all();
        $this->assertContains('在职员工', $names);
        $this->assertNotContains('系统管理员', $names);
        $this->assertNotContains('已删除员工', $names);
        $this->assertNotContains($alive->username, ['系统管理员']);
    }

    public function test_user_store_rejects_duplicate_employee_no_and_unknown_menu(): void
    {
        $admin = $this->adminUser();
        $this->actingAs($admin)->postJson('/api/users', $this->payload(['employee_no' => '3020']))
            ->assertOk()->assertJsonPath('code', 0);

        $this->actingAs($admin)->postJson('/api/users', $this->payload(['employee_no' => '3020']))
            ->assertStatus(422)->assertJsonPath('message', '该工号已存在');

        $this->actingAs($admin)->postJson('/api/users', $this->payload([
            'employee_no' => '3021',
            'menu_keys' => ['not-exists-menu'],
        ]))->assertStatus(422);
    }

    /**
     * 现状记录（风险点，非缺陷断言）：主管只要被勾选「用户管理」菜单，
     * 就可以创建任意身份账号（含管理员），系统未做身份升级限制。
     */
    public function test_supervisor_with_user_menu_can_create_admin_account(): void
    {
        $this->seedMenus();
        $supervisor = $this->grantMenus(User::factory()->supervisor()->create(), 'user');

        $res = $this->actingAs($supervisor)->postJson('/api/users', $this->payload([
            'employee_no' => '3030',
            'username' => '主管建的管理员',
            'identity' => 'admin',
            'menu_keys' => ['user'],
        ]));

        $res->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.identity', 'admin');
        $this->assertSame(1, Menu::where('key', 'user')->count());
    }
}
