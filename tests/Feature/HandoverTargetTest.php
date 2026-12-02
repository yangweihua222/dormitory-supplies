<?php

namespace Tests\Feature;

use App\Models\DutyLog;
use App\Models\Schedule;
use App\Models\Shift;
use App\Models\Todo;
use App\Models\TodoAssignee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 交接待办的派发对象（需求口径）：只派给日志当天「班次类型 = 值班」的人，
 * 而不是当天所有排班人员；当天无人值班时按三级兜底（有权限主管/管理员 → 全体管理员）。
 */
class HandoverTargetTest extends TestCase
{
    use RefreshDatabase;

    /** 造一条今天的值班日志（创建人 = 交接人本人，保证有交接权限） */
    private function dutyLogBy(User $creator): DutyLog
    {
        return DutyLog::create([
            'log_date' => now()->toDateString(),
            'category' => 'reception',
            'detail' => [
                'visitor' => '测试来访', 'consult_type' => '电话接听', 'matter' => '测试事项',
                'matter_type' => '咨询类', 'contact' => '13800000000', 'need_transfer' => false,
                'done' => false, 'transfer_to_user_id' => null,
            ],
            'creator_id' => $creator->id,
            'status' => 'normal',
            'handoff_done' => false,
        ]);
    }

    /** shifts.name 有唯一约束，按类型复用同一个班次 */
    private function shiftOf(string $type): Shift
    {
        return $type === 'duty'
            ? Shift::firstOrCreate(['name' => '值班'], ['check_in_time' => '22:00:00', 'check_out_time' => '08:00:00', 'type' => 'duty'])
            : Shift::firstOrCreate(['name' => '早班'], ['check_in_time' => '08:00:00', 'check_out_time' => '17:00:00', 'type' => 'normal']);
    }

    /** 给某人在当天排一个班：duty = 值班班次，normal = 正常班 */
    private function scheduleToday(User $user, string $type, string $status = 'normal'): Schedule
    {
        $shift = $this->shiftOf($type);

        return Schedule::create([
            'user_id' => $user->id,
            'date' => now()->toDateString(),
            'shift_id' => $shift->id,
            'status' => $status,
        ]);
    }

    public function test_handover_only_assigns_to_same_day_duty_shift_user(): void
    {
        $operator = $this->staffUser();
        $this->grantMenus($operator, ['dutylog']);

        $dutyPerson = User::factory()->create(['username' => '值班人']);
        $normalPerson = User::factory()->create(['username' => '正常班人']);

        $this->scheduleToday($dutyPerson, 'duty');
        $this->scheduleToday($normalPerson, 'normal');

        $log = $this->dutyLogBy($operator);

        $res = $this->actingAs($operator)->postJson("/api/duty-logs/{$log->id}/handover");
        $res->assertOk()->assertJsonPath('code', 0);

        // 待办只派给值班人，正常班的人不应收到
        $todo = Todo::where('source_type', DutyLog::class)->where('source_id', $log->id)->firstOrFail();
        $assignees = TodoAssignee::where('todo_id', $todo->id)->pluck('user_id')->all();

        $this->assertSame([$dutyPerson->id], $assignees);
        $this->assertStringContainsString('值班人', $res->json('message'));
        $this->assertStringNotContainsString('正常班人', $res->json('message'));
    }

    public function test_handover_falls_back_to_admins_when_same_day_has_normal_shift_only(): void
    {
        $admin = $this->adminUser();
        $operator = $this->staffUser();
        $this->grantMenus($operator, ['dutylog']);

        $normalPerson = User::factory()->create();
        $this->scheduleToday($normalPerson, 'normal');

        $log = $this->dutyLogBy($operator);
        $this->actingAs($operator)->postJson("/api/duty-logs/{$log->id}/handover")->assertOk();

        $todo = Todo::where('source_type', DutyLog::class)->where('source_id', $log->id)->firstOrFail();
        $assignees = TodoAssignee::where('todo_id', $todo->id)->pluck('user_id')->all();

        // 当天只有正常班 → 兜底管理员，正常班的人不收
        $this->assertSame([$admin->id], $assignees);
    }

    public function test_handover_skips_duty_user_on_leave(): void
    {
        $admin = $this->adminUser();
        $operator = $this->staffUser();
        $this->grantMenus($operator, ['dutylog']);

        $dutyPerson = User::factory()->create();
        $this->scheduleToday($dutyPerson, 'duty', 'leave');

        $log = $this->dutyLogBy($operator);
        $this->actingAs($operator)->postJson("/api/duty-logs/{$log->id}/handover")->assertOk();

        $todo = Todo::where('source_type', DutyLog::class)->where('source_id', $log->id)->firstOrFail();
        $assignees = TodoAssignee::where('todo_id', $todo->id)->pluck('user_id')->all();

        // 值班人请假（不在岗）→ 不派给他，兜底管理员
        $this->assertSame([$admin->id], $assignees);
    }

    public function test_duty_users_on_deduplicates_multiple_schedules(): void
    {
        $person = User::factory()->create();
        $this->scheduleToday($person, 'duty');
        $this->scheduleToday($person, 'duty');

        $users = Schedule::dutyUsersOn(now());

        $this->assertSame([$person->id], $users->pluck('id')->all());
    }
}
