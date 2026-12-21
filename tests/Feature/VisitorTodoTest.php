<?php

namespace Tests\Feature;

use App\Console\Commands\FinalizeVisitorLeaveTimeCommand;
use App\Enums\TodoStatus;
use App\Enums\TodoType;
use App\Models\Todo;
use App\Models\User;
use App\Models\VisitorRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VisitorTodoTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $override = []): array
    {
        return array_merge([
            'visit_date' => '2026-12-20', 'visit_time' => '09:00', 'visitor_name' => '王访客',
            'id_card_photo' => 'test_photo_placeholder.jpg',
            'id_number' => '110101199001011234', 'phone' => '13800138000', 'purpose' => '洽谈',
        ], $override);
    }

    public function test_create_sends_pending_todo_to_creator(): void
    {
        $user = $this->grantMenus(User::factory()->create(), 'visitor');
        $res = $this->actingAs($user)->postJson('/api/visitor-records', $this->payload())->assertOk();
        $id = $res->json('data.id');

        $record = VisitorRecord::find($id);
        $this->assertSame(VisitorRecord::STATUS_PENDING, $record->status);
        $this->assertNull($record->leave_time); // 不再默认 22:00

        $todo = Todo::where('type', TodoType::VISITOR)
            ->where('source_type', VisitorRecord::class)->where('source_id', $id)->first();
        $this->assertNotNull($todo);
        $this->assertSame(TodoStatus::PENDING, $todo->status);
        $this->assertTrue($todo->assignees()->where('user_id', $user->id)->exists());
    }

    public function test_completing_todo_marks_visitor_completed_and_fills_leave_time(): void
    {
        $user = $this->grantMenus(User::factory()->create(), ['visitor']);
        $id = $this->actingAs($user)->postJson('/api/visitor-records', $this->payload())->json('data.id');
        $todo = Todo::where('type', TodoType::VISITOR)->where('source_id', $id)->first();

        $this->actingAs($user)->postJson("/api/todos/{$todo->id}/complete")->assertOk();

        $record = VisitorRecord::find($id);
        $this->assertSame(VisitorRecord::STATUS_COMPLETED, $record->status);
        $this->assertNotEmpty($record->leave_time); // 完成时刻作为离开时间
    }

    public function test_manual_leave_time_is_kept_when_completed(): void
    {
        $user = $this->grantMenus(User::factory()->create(), 'visitor');
        $id = $this->actingAs($user)->postJson('/api/visitor-records', $this->payload(['leave_time' => '15:30']))->json('data.id');
        $todo = Todo::where('type', TodoType::VISITOR)->where('source_id', $id)->first();

        $this->actingAs($user)->postJson("/api/todos/{$todo->id}/complete")->assertOk();

        $this->assertSame('15:30', VisitorRecord::find($id)->leave_time);
    }

    public function test_edit_status_completed_fills_leave_time_and_revokes_todo(): void
    {
        $user = $this->grantMenus(User::factory()->create(), 'visitor');
        $id = $this->actingAs($user)->postJson('/api/visitor-records', $this->payload())->json('data.id');

        $this->actingAs($user)->putJson("/api/visitor-records/{$id}", $this->payload(['status' => 'completed']))->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $record = VisitorRecord::find($id);
        $this->assertNotEmpty($record->leave_time);
        $this->assertFalse(Todo::where('type', TodoType::VISITOR)->where('source_id', $id)
            ->where('status', TodoStatus::PENDING)->exists());
    }

    public function test_overdue_command_locks_leave_time_and_completion_keeps_it(): void
    {
        $user = $this->grantMenus(User::factory()->create(), 'visitor');
        $id = $this->actingAs($user)->postJson('/api/visitor-records', $this->payload(['visit_date' => '2026-12-19']))->json('data.id');
        // 模拟另填一条手动离开时间的记录：不应被兜底
        $manualId = $this->actingAs($user)->postJson('/api/visitor-records', $this->payload(['visit_date' => '2026-12-19', 'leave_time' => '18:00', 'visitor_name' => '手动客']))->json('data.id');

        $this->artisan(FinalizeVisitorLeaveTimeCommand::class)->assertExitCode(0);

        $locked = VisitorRecord::find($id);
        $this->assertSame('22:00', $locked->leave_time);
        $this->assertTrue((bool) $locked->leave_time_locked);
        $this->assertSame(VisitorRecord::STATUS_PENDING, $locked->status);
        $this->assertSame('18:00', VisitorRecord::find($manualId)->leave_time);

        // 之后再改成完成：离开时间不动（仍 22:00）
        $todo = Todo::where('type', TodoType::VISITOR)->where('source_id', $id)->first();
        $this->actingAs($user)->postJson("/api/todos/{$todo->id}/complete")->assertOk();
        $locked->refresh();
        $this->assertSame(VisitorRecord::STATUS_COMPLETED, $locked->status);
        $this->assertSame('22:00', $locked->leave_time);
    }

    public function test_delete_revokes_visitor_todo(): void
    {
        $user = $this->grantMenus(User::factory()->create(), 'visitor');
        $id = $this->actingAs($user)->postJson('/api/visitor-records', $this->payload())->json('data.id');
        $this->actingAs($user)->deleteJson("/api/visitor-records/{$id}")->assertOk();
        $this->assertFalse(Todo::where('type', TodoType::VISITOR)->where('source_id', $id)->exists());
    }
}
