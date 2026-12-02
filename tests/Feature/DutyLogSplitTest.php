<?php

namespace Tests\Feature;

use App\Enums\Identity;
use App\Models\DutyLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 值班日志拆分：值班日志(dutylog) / 值班记录(dutyrecord) 共用接口。
 *  - 两个权限任一通过
 *  - 值班记录页按创建人筛选
 *  - 创建人下拉返回全部人员（含超管）
 *  - 数据范围：工作人员只看自己录入的日志，管理员与主管看全部
 */
class DutyLogSplitTest extends TestCase
{
    use RefreshDatabase;

    private function makeLog(User $creator, string $date, string $category = 'reception'): DutyLog
    {
        return DutyLog::create([
            'log_date' => $date,
            'category' => $category,
            'creator_id' => $creator->id,
            'status' => 'pending',
            'detail' => ['visitor' => '测试来访', 'consult_type' => '电话接听',
                'matter_type' => '咨询类', 'matter' => '测试内容', 'need_transfer' => false, 'done' => false],
        ]);
    }

    /** 只勾 dutyrecord 的用户能访问值班日志接口（双 key 任一通过） */
    public function test_dutyrecord_only_user_can_access_shared_endpoints(): void
    {
        $user = $this->grantMenus(User::factory()->create(), 'dutyrecord');

        $this->actingAs($user)->getJson('/api/duty-logs')->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($user)->getJson('/api/duty-logs/schema')->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($user)->getJson('/api/duty-logs/creators')->assertOk()->assertJsonPath('code', 0);
    }

    /** 只勾 dutylog 的用户仍正常（向后兼容） */
    public function test_dutylog_only_user_still_works(): void
    {
        $user = $this->grantMenus(User::factory()->create(), 'dutylog');
        $this->makeLog($user, now()->toDateString());

        $this->actingAs($user)->getJson('/api/duty-logs')
            ->assertOk()->assertJsonPath('data.total', 1);
    }

    /** 两个权限都没有 → 403 */
    public function test_user_without_either_permission_is_rejected(): void
    {
        $user = $this->staffUser();
        $this->actingAs($user)->getJson('/api/duty-logs')
            ->assertStatus(403)->assertJsonPath('code', 1002);
    }

    /** 按创建人筛选：只返回该人创建的日志 */
    public function test_filter_by_creator(): void
    {
        $admin = $this->adminUser();
        $a = User::factory()->create(['username' => '张三']);
        $b = User::factory()->create(['username' => '李四']);
        $this->makeLog($a, '2026-12-01');
        $this->makeLog($a, '2026-12-02');
        $this->makeLog($b, '2026-12-02');

        $res = $this->actingAs($admin)->getJson('/api/duty-logs?creator_id='.$a->id);
        $res->assertOk()->assertJsonPath('data.total', 2);
        foreach ($res->json('data.list') as $row) {
            $this->assertSame($a->id, $row['creator_id']);
        }
    }

    /** 创建人下拉列出全部人员：含超管、含没录过日志的人，超管置顶 */
    public function test_creators_lists_all_users(): void
    {
        $super = User::factory()->create([
            'employee_no' => User::BUILTIN_EMPLOYEE_NO,
            'username' => '系统管理员',
            'identity' => Identity::Admin,
        ]);
        $normal = User::factory()->create(['username' => '王五']);
        User::factory()->create(['username' => '赵六']);
        $this->makeLog($super, '2026-12-02');
        $this->makeLog($normal, '2026-12-02');

        $res = $this->actingAs($this->adminUser())->getJson('/api/duty-logs/creators');
        $res->assertOk();
        $names = collect($res->json('data'))->pluck('username')->all();
        $this->assertContains('系统管理员', $names);
        $this->assertContains('王五', $names);
        // 没有日志的人也要出现，便于提前按人筛选
        $this->assertContains('赵六', $names);
        // 超管置顶
        $this->assertSame('系统管理员', $names[0]);
    }

    /** 数据范围：工作人员只看自己录入的日志 */
    public function test_staff_only_sees_own_logs(): void
    {
        $staff = $this->grantMenus(
            User::factory()->create(['identity' => Identity::Staff, 'username' => '工作人员']),
            'dutyrecord'
        );
        $other = User::factory()->create(['username' => '同事']);
        $this->makeLog($staff, '2026-12-01');
        $this->makeLog($other, '2026-12-01');
        $this->makeLog($other, '2026-12-02');

        $res = $this->actingAs($staff)->getJson('/api/duty-logs');
        $res->assertOk()->assertJsonPath('data.total', 1);
        $this->assertSame($staff->id, $res->json('data.list.0.creator_id'));

        // 即便显式按他人筛选，也拿不到他人日志
        $res2 = $this->actingAs($staff)->getJson('/api/duty-logs?creator_id='.$other->id);
        $res2->assertOk()->assertJsonPath('data.total', 0);
    }

    /** 数据范围：主管看全部日志 */
    public function test_supervisor_sees_all_logs(): void
    {
        $supervisor = $this->grantMenus(
            User::factory()->create(['identity' => Identity::Supervisor, 'username' => '主管']),
            'dutyrecord'
        );
        $other = User::factory()->create();
        $this->makeLog($supervisor, '2026-12-01');
        $this->makeLog($other, '2026-12-02');

        $this->actingAs($supervisor)->getJson('/api/duty-logs')
            ->assertOk()->assertJsonPath('data.total', 2);
    }

    /** 数据范围：管理员看全部日志 */
    public function test_admin_sees_all_logs(): void
    {
        $admin = $this->adminUser();
        $other = User::factory()->create();
        $this->makeLog($admin, '2026-12-01');
        $this->makeLog($other, '2026-12-02');

        $this->actingAs($admin)->getJson('/api/duty-logs')
            ->assertOk()->assertJsonPath('data.total', 2);
    }
}
