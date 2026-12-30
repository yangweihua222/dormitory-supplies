<?php

namespace Tests\Feature;

use App\Enums\TodoStatus;
use App\Models\Repair;
use App\Models\Todo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RepairReporterTodoTest extends TestCase
{
    use RefreshDatabase;

    private function payload(?int $followerId): array
    {
        return [
            'report_date' => now()->toDateString(),
            'location' => 'A栋301',
            'category' => 'water',
            'sub_category' => '水管漏水',
            'description' => '水管漏水',
            'appoint_period' => 'am',
            'is_agree_proxy' => true,
            'contact' => '13800000000',
            'is_reported_platform' => false,
            'follower_id' => $followerId,
        ];
    }

    public function test_reporter_and_follower_share_todo_but_only_follower_can_complete(): void
    {
        $reporter = $this->grantMenus($this->staffUser(), ['repair', 'dashboard']);
        $follower = $this->staffUser();
        $response = $this->actingAs($reporter)->postJson('/api/repairs', $this->payload($follower->id));
        $response->assertOk()->assertJsonPath('code', 0);
        $repairId = $response->json('data.id');

        $todo = Todo::where('source_type', Repair::class)->where('source_id', $repairId)->sole();
        $this->assertEqualsCanonicalizing([$reporter->id, $follower->id], $todo->assignees->pluck('user_id')->all());

        $reporterFeed = $this->actingAs($reporter)->getJson('/api/todos');
        $reporterFeed->assertOk()->assertJsonPath('data.list.0.id', $todo->id)
            ->assertJsonPath('data.list.0.can_complete', false);
        $this->actingAs($reporter)->postJson("/api/todos/{$todo->id}/complete")
            ->assertOk()->assertJsonPath('code', 1002);
        $this->actingAs($reporter)->postJson('/api/todos/complete-all', ['ids' => [$todo->id]])
            ->assertOk()->assertJsonPath('data.affected', 0);
        $this->assertSame('pending', $todo->refresh()->status->value);

        $this->actingAs($follower)->getJson('/api/todos')
            ->assertOk()->assertJsonPath('data.list.0.can_complete', true);
        $this->actingAs($follower)->postJson("/api/todos/{$todo->id}/complete")->assertOk();
        $this->assertSame(TodoStatus::COMPLETED, $todo->refresh()->status);
        $this->assertSame('done', Repair::findOrFail($repairId)->repair_status->value);
        $this->actingAs($reporter)->getJson('/api/todos')->assertJsonPath('data.total', 0);
    }

    public function test_reporter_receives_read_only_todo_when_no_follower_is_selected(): void
    {
        $reporter = $this->grantMenus($this->staffUser(), ['repair', 'dashboard']);
        $response = $this->actingAs($reporter)->postJson('/api/repairs', $this->payload(null));
        $response->assertOk();
        $todo = Todo::where('source_type', Repair::class)->where('source_id', $response->json('data.id'))->sole();

        $this->assertSame([$reporter->id], $todo->assignees->pluck('user_id')->all());
        $this->actingAs($reporter)->getJson('/api/todos')
            ->assertOk()->assertJsonPath('data.list.0.can_complete', false);
    }

    public function test_reassigning_follower_updates_recipients_and_completion_permission(): void
    {
        $admin = $this->adminUser();
        $oldFollower = $this->staffUser();
        $newFollower = $this->staffUser();
        $response = $this->actingAs($admin)->postJson('/api/repairs', $this->payload($oldFollower->id));
        $repairId = $response->json('data.id');
        $todo = Todo::where('source_type', Repair::class)->where('source_id', $repairId)->sole();

        $this->actingAs($admin)->putJson("/api/repairs/{$repairId}", $this->payload($newFollower->id))->assertOk();
        $this->assertEqualsCanonicalizing([$admin->id, $newFollower->id], $todo->refresh()->assignees->pluck('user_id')->all());
        $this->actingAs($oldFollower)->postJson("/api/todos/{$todo->id}/complete")
            ->assertOk()->assertJsonPath('code', 1002);
        $this->actingAs($newFollower)->postJson("/api/todos/{$todo->id}/complete")->assertOk();
    }

    public function test_admin_cannot_complete_repair_todo_unless_admin_is_the_follower(): void
    {
        $reporter = $this->grantMenus($this->staffUser(), ['repair']);
        $follower = $this->staffUser();
        $admin = $this->adminUser();
        $response = $this->actingAs($reporter)->postJson('/api/repairs', $this->payload($follower->id));
        $todo = Todo::where('source_type', Repair::class)->where('source_id', $response->json('data.id'))->sole();

        $this->actingAs($admin)->postJson("/api/todos/{$todo->id}/complete")
            ->assertOk()->assertJsonPath('code', 1002);
        $this->actingAs($admin)->postJson('/api/todos/complete-all', ['ids' => [$todo->id]])
            ->assertOk()->assertJsonPath('data.affected', 0);
        $this->assertSame('pending', $todo->refresh()->status->value);
    }
}
