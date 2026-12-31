<?php

namespace Tests\Feature;

use App\Enums\TodoType;
use App\Models\Todo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 跨模块业务链路 + 身份边界：
 * - 请假审批三身份边界
 * - 待办可见范围：管理员看全部、员工看本人
 */
class BusinessChainTest extends TestCase
{
    use RefreshDatabase;

    // ===== 请假审批身份边界 =====

    public function test_leave_approval_permission_three_identities(): void
    {
        $admin = $this->adminUser();
        $supervisor = User::factory()->supervisor()->create();
        $this->grantMenus($supervisor, ['leave']);
        $staff = User::factory()->create();
        $this->grantMenus($staff, ['leave']);

        $applicant = User::factory()->create();
        $leave = \App\Models\Leave::create([
            'user_id' => $applicant->id, 'applied_at' => now()->toDateString(),
            'type' => 'personal', 'reason' => '事假',
            'start_date' => now()->addDays(2)->toDateString(),
            'end_date' => now()->addDays(3)->toDateString(),
            'approve_status' => 'pending',
        ]);

        // 普通员工不能审批（业务码 3003，HTTP 200）
        $this->actingAs($staff)->postJson("/api/leaves/{$leave->id}/approve")
            ->assertOk()->assertJsonPath('code', 3003);
        // 主管也不能审批（非管理员）
        $this->actingAs($supervisor)->postJson("/api/leaves/{$leave->id}/approve")
            ->assertOk()->assertJsonPath('code', 3003);
        $this->assertSame('pending', $leave->fresh()->approve_status->value);
        // 管理员可以
        $this->actingAs($admin)->postJson("/api/leaves/{$leave->id}/approve")
            ->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('approved', $leave->fresh()->approve_status->value);
    }

    // ===== 待办可见范围 =====

    public function test_todo_visibility_admin_sees_all_staff_sees_own(): void
    {
        $admin = $this->adminUser();
        $u1 = User::factory()->create();
        $u2 = User::factory()->create();
        $mk = function (User $assignee) use ($admin) {
            $t = Todo::create(['type' => TodoType::HANDOVER, 'title' => 't', 'status' => 'pending',
                'source_type' => \App\Models\Accommodation::class, 'source_id' => 1, 'created_by' => $admin->id]);
            $t->assignees()->create(['user_id' => $assignee->id]);
            return $t;
        };
        $t1 = $mk($u1);
        $t2 = $mk($u2);

        $adminFeed = $this->actingAs($admin)->getJson('/api/todos?size=20')->json('data');
        $adminIds = collect($adminFeed['items'] ?? $adminFeed['list'] ?? $adminFeed)->pluck('id')->all();
        $this->assertContains($t1->id, $adminIds);
        $this->assertContains($t2->id, $adminIds, '管理员看全部');

        $u1Feed = $this->actingAs($u1)->getJson('/api/todos?size=20')->json('data');
        $u1Ids = collect($u1Feed['items'] ?? $u1Feed['list'] ?? $u1Feed)->pluck('id')->all();
        $this->assertContains($t1->id, $u1Ids);
        $this->assertNotContains($t2->id, $u1Ids, '员工只看本人');
    }
}
