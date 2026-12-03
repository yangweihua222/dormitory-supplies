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
 * 交接待办的派发对象（2026-12-03 口径）：首次交接与继续交接同一逻辑，
 * 派给「次日全部有班次（排班）的人员」——不按班次类型筛选、不剔除本人
 * （哪怕次日仍是交接人自己也照派）；次日无人排班时按兜底
 * （有 dutylog 权限的主管/管理员 → 全体管理员）。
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

    /** shifts.name 有唯一约束，按名称复用同一个班次 */
    private function shiftOf(string $name): Shift
    {
        return Shift::firstOrCreate(['name' => $name], [
            'check_in_time' => $name === '值班' ? '22:00:00' : '08:00:00',
            'check_out_time' => $name === '值班' ? '08:00:00' : '17:00:00',
        ]);
    }

    /** 给某人排班：$date 为 Y-m-d 日期 */
    private function scheduleOn(User $user, string $date, string $shiftName = '值班', string $status = 'normal'): Schedule
    {
        $shift = $this->shiftOf($shiftName);

        return Schedule::create([
            'user_id' => $user->id,
            'date' => $date,
            'shift_id' => $shift->id,
            'status' => $status,
        ]);
    }

    public function test_handover_assigns_to_next_day_all_scheduled_users(): void
    {
        $operator = $this->staffUser();
        $this->grantMenus($operator, ['dutylog']);

        $tomorrow = now()->addDay()->toDateString();
        $nightPerson = User::factory()->create(['username' => '夜班人']);
        $dayPerson = User::factory()->create(['username' => '白班人']);

        // 次日两种班次都排班：只要有班次就算，不再挑班次类型
        $this->scheduleOn($nightPerson, $tomorrow, '值班');
        $this->scheduleOn($dayPerson, $tomorrow, '早班');

        $log = $this->dutyLogBy($operator);

        $res = $this->actingAs($operator)->postJson("/api/duty-logs/{$log->id}/handover");
        $res->assertOk()->assertJsonPath('code', 0);

        $todo = Todo::where('source_type', DutyLog::class)->where('source_id', $log->id)->firstOrFail();
        $assignees = TodoAssignee::where('todo_id', $todo->id)->pluck('user_id')->sort()->values()->all();

        $this->assertSame([$nightPerson->id, $dayPerson->id], $assignees);
        $this->assertStringContainsString('夜班人', $res->json('message'));
        $this->assertStringContainsString('白班人', $res->json('message'));
        $this->assertStringContainsString('次日', $res->json('message'));
    }

    public function test_handover_includes_self_when_scheduled_next_day(): void
    {
        $operator = $this->staffUser();
        $this->grantMenus($operator, ['dutylog']);

        // 明天还是自己值班 → 照样派给自己
        $tomorrow = now()->addDay()->toDateString();
        $this->scheduleOn($operator, $tomorrow, '值班');

        $log = $this->dutyLogBy($operator);
        $this->actingAs($operator)->postJson("/api/duty-logs/{$log->id}/handover")->assertOk();

        $todo = Todo::where('source_type', DutyLog::class)->where('source_id', $log->id)->firstOrFail();
        $assignees = TodoAssignee::where('todo_id', $todo->id)->pluck('user_id')->all();

        $this->assertSame([$operator->id], $assignees);
    }

    public function test_handover_falls_back_to_admins_when_next_day_has_no_schedule(): void
    {
        $admin = $this->adminUser();
        $operator = $this->staffUser();
        $this->grantMenus($operator, ['dutylog']);

        // 次日无人排班 → 兜底管理员
        $log = $this->dutyLogBy($operator);
        $this->actingAs($operator)->postJson("/api/duty-logs/{$log->id}/handover")->assertOk();

        $todo = Todo::where('source_type', DutyLog::class)->where('source_id', $log->id)->firstOrFail();
        $assignees = TodoAssignee::where('todo_id', $todo->id)->pluck('user_id')->all();

        $this->assertSame([$admin->id], $assignees);
        $this->assertStringContainsString('无排班人员', $this->adminNoticeFallback($log->id));
    }

    public function test_handover_skips_scheduled_user_on_leave(): void
    {
        $admin = $this->adminUser();
        $operator = $this->staffUser();
        $this->grantMenus($operator, ['dutylog']);

        // 次日有人排班但请假（不在岗）→ 不派给他，兜底管理员
        $tomorrow = now()->addDay()->toDateString();
        $person = User::factory()->create();
        $this->scheduleOn($person, $tomorrow, '值班', 'leave');

        $log = $this->dutyLogBy($operator);
        $this->actingAs($operator)->postJson("/api/duty-logs/{$log->id}/handover")->assertOk();

        $todo = Todo::where('source_type', DutyLog::class)->where('source_id', $log->id)->firstOrFail();
        $assignees = TodoAssignee::where('todo_id', $todo->id)->pluck('user_id')->all();

        $this->assertSame([$admin->id], $assignees);
    }

    public function test_duty_users_on_deduplicates_multiple_schedules(): void
    {
        $person = User::factory()->create();
        $this->scheduleOn($person, now()->toDateString(), '值班');
        $this->scheduleOn($person, now()->toDateString(), '早班');

        $users = Schedule::dutyUsersOn(now());

        $this->assertSame([$person->id], $users->pluck('id')->all());
    }

    /** 从待办正文里取派单依据（兜底场景的文案断言用） */
    private function adminNoticeFallback(int $logId): string
    {
        $todo = Todo::where('source_type', DutyLog::class)->where('source_id', $logId)->firstOrFail();

        return preg_match('/派单依据：(.+)/u', (string) $todo->content, $m) ? trim($m[1]) : '';
    }
}
