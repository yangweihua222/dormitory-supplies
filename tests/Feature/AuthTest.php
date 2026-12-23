<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_api_returns_401_with_unified_json(): void
    {
        $res = $this->getJson('/api/me');

        $res->assertStatus(401)
            ->assertJsonPath('code', 1001)
            ->assertJsonPath('message', '未登录或登录已过期');
    }

    public function test_login_with_valid_credentials(): void
    {
        $user = User::factory()->create(['employee_no' => '1001', 'password' => 'secret-123']);

        $res = $this->postJson('/api/login', [
            'employee_no' => '1001',
            'password' => 'secret-123',
        ]);

        $res->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.username', $user->username);
    }

    public function test_login_with_wrong_password(): void
    {
        User::factory()->create(['employee_no' => '1002', 'password' => 'secret-123']);

        $res = $this->postJson('/api/login', [
            'employee_no' => '1002',
            'password' => 'wrong-password',
        ]);

        $res->assertStatus(422)
            ->assertJsonPath('code', 1004)
            ->assertJsonPath('message', '工号或密码错误');
    }

    public function test_login_validation_error_format(): void
    {
        $res = $this->postJson('/api/login', []);

        $res->assertStatus(422)
            ->assertJsonPath('code', 2001);
    }

    public function test_logout_invalidates_session(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);
        $this->postJson('/api/logout')->assertOk()->assertJsonPath('code', 0);

        $this->getJson('/api/me')->assertStatus(401);
    }

    public function test_me_returns_current_user_without_password(): void
    {
        $user = User::factory()->create(['employee_no' => '1003']);

        $res = $this->actingAs($user)->getJson('/api/me');

        $res->assertOk()
            ->assertJsonPath('data.employee_no', '1003')
            ->assertJsonMissing(['password']);
    }

    public function test_change_password_requires_authentication(): void
    {
        $this->postJson('/api/me/password', [
            'current_password' => 'secret-123',
            'new_password' => 'new-secret-456',
            'new_password_confirmation' => 'new-secret-456',
        ])->assertStatus(401)->assertJsonPath('code', 1001);
    }

    public function test_change_password_rejects_wrong_current_password(): void
    {
        $user = User::factory()->create(['password' => 'secret-123']);

        $this->actingAs($user)->postJson('/api/me/password', [
            'current_password' => 'wrong-password',
            'new_password' => 'new-secret-456',
            'new_password_confirmation' => 'new-secret-456',
        ])->assertStatus(422)
            ->assertJsonPath('code', 2001)
            ->assertJsonPath('message', '原密码不正确');
    }

    public function test_change_password_rejects_same_or_unconfirmed_password(): void
    {
        $user = User::factory()->create(['password' => 'secret-123']);

        $this->actingAs($user)->postJson('/api/me/password', [
            'current_password' => 'secret-123',
            'new_password' => 'secret-123',
            'new_password_confirmation' => 'secret-123',
        ])->assertStatus(422)
            ->assertJsonPath('code', 2001)
            ->assertJsonPath('message', '新密码不能与原密码相同');

        $this->actingAs($user)->postJson('/api/me/password', [
            'current_password' => 'secret-123',
            'new_password' => 'new-secret-456',
            'new_password_confirmation' => 'mismatch',
        ])->assertStatus(422)
            ->assertJsonPath('code', 2001)
            ->assertJsonPath('message', '两次输入的新密码不一致');
    }

    public function test_change_password_success_keeps_logged_in_and_rotates_csrf(): void
    {
        $user = User::factory()->create(['employee_no' => '1004', 'password' => 'secret-123']);

        $res = $this->actingAs($user)->postJson('/api/me/password', [
            'current_password' => 'secret-123',
            'new_password' => 'new-secret-456',
            'new_password_confirmation' => 'new-secret-456',
        ]);

        $res->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('message', '密码修改成功')
            ->assertJsonStructure(['data' => ['csrf_token']]);

        // 保持登录：会话仍有效，且新密码生效、旧密码失效
        $this->getJson('/api/me')->assertOk()->assertJsonPath('code', 0);
        $this->assertTrue(Hash::check('new-secret-456', $user->fresh()->password));
        $this->assertFalse(Hash::check('secret-123', $user->fresh()->password));

        $this->postJson('/api/login', ['employee_no' => '1004', 'password' => 'secret-123'])
            ->assertStatus(422)->assertJsonPath('code', 1004);
        $this->postJson('/api/login', ['employee_no' => '1004', 'password' => 'new-secret-456'])
            ->assertOk()->assertJsonPath('code', 0);
    }
}
