<?php

namespace Tests\Feature;

use App\Models\Repair;
use App\Models\RepairFollow;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 报修/跟修权限（2026-12-31）：填报人本人可编辑自己的；管理员/主管可编辑任何人的且独占删除；跟修人仅可改维修情况 */
class RepairEditPermissionTest extends TestCase
{
    use RefreshDatabase;

    private function staffWithMenu(string ...$keys): User
    {
        return $this->grantMenus(User::factory()->create(), $keys);
    }

    private function makeRepair(int $reporterId, ?int $followerId = null): Repair
    {
        return Repair::create([
            'report_date' => now()->toDateString(), 'location' => '房间号：301', 'category' => 'water',
            'sub_category' => '水龙头', 'description' => '漏水', 'appoint_period' => 'am',
            'is_agree_proxy' => true, 'contact' => '13800000000', 'is_reported_platform' => false,
            'reporter_id' => $reporterId, 'follower_id' => $followerId, 'repair_status' => 'pending',
        ]);
    }

    private function fullEditPayload(): array
    {
        return [
            'report_date' => now()->toDateString(), 'location' => '房间号：302', 'category' => 'water',
            'sub_category' => '水龙头', 'description' => '漏水改', 'appoint_period' => 'pm',
            'is_agree_proxy' => false, 'contact' => '13900000000', 'is_reported_platform' => true,
        ];
    }

    public function test_repair_reporter_can_edit_own_but_cannot_delete(): void
    {
        $reporter = $this->staffWithMenu('repair', 'follow-work');
        $other = $this->staffWithMenu('repair', 'follow-work');
        $mine = $this->makeRepair($reporter->id);
        $others = $this->makeRepair($other->id);

        // 填报人本人：可编辑自己的
        $this->actingAs($reporter)->putJson("/api/repairs/{$mine->id}", $this->fullEditPayload())
            ->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.location', '房间号：302');

        // 删除仅管理员/主管：填报人删除自己的也被拒（工作人员不展示删除按钮）
        $this->actingAs($reporter)->deleteJson("/api/repairs/{$mine->id}")
            ->assertOk()->assertJsonPath('code', 1002)
            ->assertJsonPath('message', '仅管理员/主管可删除报修记录');

        // 其他人：编辑别人的被拒
        $this->actingAs($reporter)->putJson("/api/repairs/{$others->id}", $this->fullEditPayload())
            ->assertOk()->assertJsonPath('code', 1002);
        $this->actingAs($reporter)->deleteJson("/api/repairs/{$others->id}")
            ->assertOk()->assertJsonPath('code', 1002);
        $this->assertNotSoftDeleted('repairs', ['id' => $mine->id]);
    }

    public function test_repair_supervisor_and_admin_can_edit_and_delete_any(): void
    {
        $reporter = $this->staffWithMenu('repair');
        $supervisor = $this->grantMenus(User::factory()->supervisor()->create(), 'repair');
        $repair = $this->makeRepair($reporter->id);

        $this->actingAs($supervisor)->putJson("/api/repairs/{$repair->id}", $this->fullEditPayload())
            ->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($supervisor)->deleteJson("/api/repairs/{$repair->id}")
            ->assertOk()->assertJsonPath('code', 0);
        $this->assertSoftDeleted('repairs', ['id' => $repair->id]);
    }

    public function test_repair_follower_can_only_change_repair_status(): void
    {
        $reporter = $this->staffWithMenu('repair');
        $follower = $this->staffWithMenu('repair');
        $repair = $this->makeRepair($reporter->id, $follower->id);

        // 跟修人单字段改维修情况：允许
        $this->actingAs($follower)->putJson("/api/repairs/{$repair->id}", ['repair_status' => 'done'])
            ->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.repair_status', 'done');

        // 跟修人试图整体编辑（夹带其他字段）：拒绝
        $payload = $this->fullEditPayload() + ['repair_status' => 'processing'];
        $this->actingAs($follower)->putJson("/api/repairs/{$repair->id}", $payload)
            ->assertOk()->assertJsonPath('code', 1002);
        $this->assertSame('done', $repair->fresh()->repair_status->value, '整体编辑被拒后维修情况不变');

        // 非跟修人单字段改维修情况：拒绝（口径不变）
        $other = $this->staffWithMenu('repair');
        $this->actingAs($other)->putJson("/api/repairs/{$repair->id}", ['repair_status' => 'processing'])
            ->assertOk()->assertJsonPath('code', 1002);
    }

    public function test_repair_follow_reporter_can_edit_own_but_cannot_delete(): void
    {
        $reporter = $this->staffWithMenu('repair-follow');
        $other = $this->staffWithMenu('repair-follow');
        $supervisor = $this->grantMenus(User::factory()->supervisor()->create(), 'repair-follow');
        $mine = RepairFollow::create(['type' => 'pole', 'status' => 'pending', 'reporter_id' => $reporter->id, 'check_at' => now()]);
        $others = RepairFollow::create(['type' => 'pole', 'status' => 'pending', 'reporter_id' => $other->id, 'check_at' => now()]);

        // 填报人本人：可编辑自己的
        $this->actingAs($reporter)->putJson("/api/repair-follows/{$mine->id}", [
            'type' => 'pole', 'maintain_content' => '改内容', 'status' => 'done',
        ])->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.maintain_content', '改内容');

        // 删除仅管理员/主管：填报人删除自己的也被拒
        $this->actingAs($reporter)->deleteJson("/api/repair-follows/{$mine->id}")
            ->assertOk()->assertJsonPath('code', 1002)
            ->assertJsonPath('message', '仅管理员/主管可删除跟修记录');

        // 其他人：编辑别人的被拒
        $this->actingAs($reporter)->putJson("/api/repair-follows/{$others->id}", [
            'type' => 'pole', 'maintain_content' => '越权改', 'status' => 'done',
        ])->assertOk()->assertJsonPath('code', 1002);
        $this->assertNotSame('越权改', $others->fresh()->maintain_content);

        // 主管：可编辑/删除任何人的
        $this->actingAs($supervisor)->putJson("/api/repair-follows/{$others->id}", [
            'type' => 'pole', 'maintain_content' => '主管改', 'status' => 'done',
        ])->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($supervisor)->deleteJson("/api/repair-follows/{$others->id}")
            ->assertOk()->assertJsonPath('code', 0);
        $this->assertSoftDeleted('repair_follows', ['id' => $others->id]);
    }
}
