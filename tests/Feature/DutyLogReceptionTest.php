<?php

namespace Tests\Feature;

use App\Enums\TodoType;
use App\Models\DutyLog;
use App\Models\Todo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 前台接待（原电话接听 + 咨询接待合并）字段口径与移交待办派发 */
class DutyLogReceptionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $staff;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->adminUser();
        $this->staff = $this->grantMenus(User::factory()->create(), 'dutylog');
        $this->other = $this->grantMenus(User::factory()->create(), 'dutylog');
    }

    private function payload(array $override = [], array $detailOverride = []): array
    {
        return array_merge([
            'log_date' => now()->toDateString(),
            'creator_id' => $this->admin->id,
            'status' => 'pending',
            'category' => 'reception',
            'detail' => array_merge([
                'visitor' => '张三',
                'consult_type' => '电话接听',
                'matter' => '咨询本月排班安排',
                'matter_type' => '咨询类',
                'contact' => null,
                'need_transfer' => true,
                'done' => false,
                'transfer_to_user_id' => $this->staff->id,
            ], $detailOverride),
        ], $override);
    }

    public function test_schema_only_exposes_merged_reception_category(): void
    {
        $res = $this->actingAs($this->admin)->getJson('/api/duty-logs/schema')->assertOk();

        $schema = $res->json('data');
        $this->assertArrayHasKey('reception', $schema);
        $this->assertArrayNotHasKey('phone', $schema);
        $this->assertArrayNotHasKey('visit', $schema);
        $this->assertSame(['电话接听', '线上咨询', '线下来访'], $schema['reception']['fields']['consult_type']['options']);
        $this->assertSame(['咨询类', '投诉类'], $schema['reception']['fields']['matter_type']['options']);
        $this->assertSame('user', $schema['reception']['fields']['transfer_to_user_id']['type']);
    }

    public function test_store_creates_transfer_todo_for_selected_user_and_syncs_status(): void
    {
        $this->actingAs($this->admin)->postJson('/api/duty-logs', $this->payload())->assertOk();

        $log = DutyLog::firstOrFail();
        $this->assertSame('reception', $log->category);
        $this->assertSame('pending', $log->status);

        $todo = Todo::where('type', TodoType::CONSULT_TRANSFER)->firstOrFail();
        $this->assertSame($log->id, $todo->source_id);
        $this->assertStringContainsString('张三', $todo->title);
        $this->assertStringContainsString('咨询本月排班安排', $todo->content);
        $this->assertSame([$this->staff->id], $todo->assignees->pluck('user_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_done_true_overrides_top_status(): void
    {
        $this->actingAs($this->admin)
            ->postJson('/api/duty-logs', $this->payload([], ['done' => true]))
            ->assertOk();

        $this->assertSame('done', DutyLog::firstOrFail()->status);
    }

    public function test_edit_reassigns_todo_and_cancel_transfer_removes_it(): void
    {
        $this->actingAs($this->admin)->postJson('/api/duty-logs', $this->payload())->assertOk();
        $log = DutyLog::firstOrFail();

        $this->actingAs($this->admin)->putJson(
            "/api/duty-logs/{$log->id}",
            $this->payload([], ['transfer_to_user_id' => $this->other->id, 'matter' => '改派给其他人'])
        )->assertOk();

        $todo = Todo::where('type', TodoType::CONSULT_TRANSFER)->firstOrFail();
        $this->assertSame([$this->other->id], $todo->assignees->pluck('user_id')->map(fn ($id) => (int) $id)->all());
        $this->assertStringContainsString('改派给其他人', $todo->content);
        $this->assertSame(1, Todo::where('type', TodoType::CONSULT_TRANSFER)->count());

        $this->actingAs($this->admin)->putJson(
            "/api/duty-logs/{$log->id}",
            $this->payload([], ['need_transfer' => false])
        )->assertOk();

        $this->assertSame(0, Todo::where('type', TodoType::CONSULT_TRANSFER)->count());
        $this->assertNull(DutyLog::firstOrFail()->detail['transfer_to_user_id']);
    }

    public function test_deleting_log_removes_its_transfer_todo(): void
    {
        $this->actingAs($this->admin)->postJson('/api/duty-logs', $this->payload())->assertOk();
        $log = DutyLog::firstOrFail();
        $todo = Todo::where('type', TodoType::CONSULT_TRANSFER)->firstOrFail();

        $this->actingAs($this->admin)->deleteJson("/api/duty-logs/{$log->id}")->assertOk();

        $this->assertSoftDeleted('todos', ['id' => $todo->id]);
        $this->assertDatabaseMissing('todo_assignees', ['todo_id' => $todo->id]);
    }

    public function test_completing_transfer_todo_marks_log_done(): void
    {
        $this->actingAs($this->admin)->postJson('/api/duty-logs', $this->payload())->assertOk();
        $log = DutyLog::firstOrFail();
        $todo = Todo::where('type', TodoType::CONSULT_TRANSFER)->firstOrFail();

        $this->actingAs($this->admin)->postJson("/api/todos/{$todo->id}/complete")->assertOk();

        $log->refresh();
        $this->assertSame('done', $log->status);
        $this->assertTrue($log->detail['done']);
    }

    public function test_validation_requires_assignee_when_transfer_needed(): void
    {
        $this->actingAs($this->admin)
            ->postJson('/api/duty-logs', $this->payload([], ['transfer_to_user_id' => null]))
            ->assertStatus(422)
            ->assertJsonPath('message', '请选择移交部门/联系人');
    }

    public function test_validation_rejects_invalid_radio_option(): void
    {
        $this->actingAs($this->admin)
            ->postJson('/api/duty-logs', $this->payload([], ['matter_type' => '其他类']))
            ->assertStatus(422);
    }
}
