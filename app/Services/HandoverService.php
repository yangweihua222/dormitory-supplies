<?php

namespace App\Services;

use App\Enums\Identity;
use App\Enums\ScheduleStatus;
use App\Enums\TodoStatus;
use App\Enums\TodoType;
use App\Models\DutyLog;
use App\Models\Schedule;
use App\Models\Shift;
use App\Models\Todo;
use App\Models\TodoAssignee;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 值班日志交接公共服务（需求 §3.2.2 接力制）
 * - 交接口径（2026-12-09 用户拍板）：按「点交接的人」当天班次决定接收人——
 *   早班 → 当天晚班人员；晚班 → 次日早班人员。首次与继续交接同一逻辑。
 *   班次名含「早」判早班、含「晚」判晚班；长白班或无排班按点击时刻落在哪一段判定
 *   （落在晚班时间段内算晚班侧，否则算早班侧）。
 * - 目标班次无人排班时兜底：有对应菜单权限的主管/管理员 → 全部管理员。
 * - 首次交接时间（循环转交不重新计时）
 * - 超时提醒懒检查（首次交接满 5 天未完成，同一事项仅提醒一次）
 */
class HandoverService
{
    /** 超时阈值（天）：全局唯一时间阈值 */
    public const OVERDUE_DAYS = 5;

    /**
     * 统一交接接收人解析（首次/继续同一逻辑，2026-12-09 口径）。
     * 以「点交接的人」当天班次为准：早班→当天晚班人员；晚班→次日早班人员。
     * $menuKey 用于兜底时筛有对应菜单权限的主管/管理员（值班日志=dutylog，住宿=accommodation）。
     * 返回 [接收人集合, 来源说明]。
     */
    public function resolveReceivers(User $actor, Carbon $now, string $menuKey = 'dutylog', ?string $requiredMenu = null): array
    {
        $today = $now->copy()->startOfDay();
        $isMorning = $this->actorIsMorning($actor, $now);
        // 早班当天交晚班；晚班次日交早班
        $targetDate = $isMorning ? $today : $today->copy()->addDay();
        $targetKind = $isMorning ? '晚班' : '早班';
        $dayWord = $isMorning ? '当日' : '次日';

        // ① 目标班次当日有排班（非请假）的人：按班次名称匹配（含「早」/「晚」），不剔除本人
        $receivers = Schedule::shiftUsersOn($targetDate, $targetKind);
        // 住宿交接要求接收人同时有对应菜单权限
        if ($receivers->isNotEmpty() && $requiredMenu) {
            $receivers = $receivers->filter(fn ($u) => $u->hasMenu($requiredMenu))->values();
        }
        if ($receivers->isNotEmpty()) {
            return [$receivers, sprintf('%s%s人员', $dayWord, $targetKind)];
        }

        // ② 有对应菜单权限的主管 + 管理员（他们能进对应页面继续交接）
        $users = $this->permittedManagers($menuKey);
        if ($users->isNotEmpty()) {
            return [$users, sprintf('%s无排班人员（%s），转交主管', $dayWord, $targetKind)];
        }

        // ③ 全部管理员（不限菜单权限，至少能在工作台点完成）
        $users = User::withoutBuiltin()
            ->where('identity', Identity::Admin->value)
            ->get();

        return [$users, sprintf('%s无排班人员（%s）且无主管，转交系统管理员', $dayWord, $targetKind)];
    }

    /**
     * 判定点交接的人属于早班侧还是晚班侧。
     * - 当天有排班：班次名含「早」→ 早班侧，含「晚」→ 晚班侧；
     * - 长白班 / 名称不含早晚 / 当天无排班：按点击时刻落段判定——
     *   落在任一「晚班」班次的时间段内算晚班侧，否则算早班侧。
     */
    public function actorIsMorning(User $actor, Carbon $now): bool
    {
        $today = $now->copy()->startOfDay();
        $schedule = Schedule::with('shift')
            ->where('user_id', $actor->id)
            ->whereBetween('date', [$today, $today->copy()->endOfDay()])
            ->where('status', '!=', ScheduleStatus::LEAVE->value)
            ->orderBy('id')
            ->first();

        $name = (string) ($schedule?->shift?->name ?? '');
        if (str_contains($name, '晚')) {
            return false;
        }
        if (str_contains($name, '早')) {
            return true;
        }

        // 长白班 / 无排班 / 其他班次名：按点击时刻落在哪一段
        return ! $this->timeInEveningShift($now);
    }

    /** 点击时刻是否落在任一「晚班」班次的时间段内（支持跨夜：签退<=签到视为跨零点） */
    private function timeInEveningShift(Carbon $now): bool
    {
        $time = $now->format('H:i:s');
        foreach (Shift::where('name', 'like', '%晚%')->get() as $shift) {
            $in = $shift->check_in_time?->format('H:i:s');
            $out = $shift->check_out_time?->format('H:i:s');
            if (! $in || ! $out) {
                continue;
            }
            $crossMidnight = $out <= $in;
            if ($crossMidnight ? ($time >= $in || $time < $out) : ($time >= $in && $time < $out)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 首次交接接收人：以点交接的人（$actor）当天班次为准。
     */
    public function resolveFirstReceivers(DutyLog $log, ?User $actor, Carbon $now): array
    {
        return $this->resolveReceivers($actor ?? $log->creator, $now, 'dutylog');
    }

    /**
     * 继续交接接收人（接力）：以当前接收人（$actor）当天班次为准。
     */
    public function resolveContinueReceivers(User $actor, Carbon $now): array
    {
        return $this->resolveReceivers($actor, $now, 'dutylog');
    }

    /** 日期称谓：当日 / 次日 / 某月某日 */
    private function dayWord(Carbon $date, Carbon $today): string
    {
        if ($date->isSameDay($today)) {
            return '当日';
        }
        if ($date->isSameDay($today->copy()->addDay())) {
            return '次日';
        }

        return $date->format('n月j日');
    }

    /** 日志所属值班日（列表「当班人」、交接/操作权限判定用）：即日志日期本身 */
    public function dutyDateOf(DutyLog $log, ?Carbon $at = null): Carbon
    {
        return $log->log_date->copy()->startOfDay();
    }

    /** 管理员兜底接收人（超时提醒用）：②优先，否则③ */
    public function adminReceivers(): array
    {
        $users = $this->permittedManagers();
        if ($users->isNotEmpty()) {
            return [$users, '有值班日志权限的主管/管理员'];
        }

        $users = User::withoutBuiltin()
            ->where('identity', Identity::Admin->value)
            ->get();

        return [$users, '全体管理员'];
    }

    /** 有指定菜单权限的主管 + 管理员（排除内置超管） */
    private function permittedManagers(string $menuKey = 'dutylog'): Collection
    {
        return User::withoutBuiltin()
            ->whereIn('identity', [Identity::Admin->value, Identity::Supervisor->value])
            ->whereHas('menus', fn ($q) => $q->where('key', $menuKey))
            ->get();
    }

    /**
     * 首次交接时间：取该日志所有 HANDOVER 待办（含软删的历史接力）中最早的 first_handover_at。
     * 循环转交时新待办继承首次值，因此 min 即首次交接时间——不随转交重置。
     */
    public function firstHandoverAt(DutyLog $log): ?Carbon
    {
        $value = Todo::withTrashed()
            ->where('type', TodoType::HANDOVER)
            ->where('source_type', DutyLog::class)
            ->where('source_id', $log->id)
            ->min('first_handover_at');

        return $value ? Carbon::parse($value) : null;
    }

    /** 创建一条交接待办并写入接收人；$sourceLabel 记录派单依据，供详情回显 */
    public function createHandoverTodo(DutyLog $log, Collection $receivers, Carbon $firstAt, ?User $creator, string $sourceLabel = ''): Todo
    {
        // 兜底派单在标题上直接标出来，待办列表里与正常值班交接一眼可分
        $fallbackTag = str_contains($sourceLabel, '无排班人员') ? '（无排班人员）' : '';

        $todo = Todo::create([
            'type' => TodoType::HANDOVER,
            'title' => sprintf(
                '值班日志交接%s：%s %s（%s）',
                $fallbackTag,
                $log->log_date->format('Y-m-d'),
                $log->categoryLabel(),
                $log->creator?->username ?? '未知'
            ),
            'content' => sprintf(
                '日志编号：#%d%s创建人：%s%s派单依据：%s%s处理时限：%d 天（自首次交接起算，超时将提醒值班日志主管与管理员）%s请查阅处理后在待办中点「完成」，或视情况继续交接给下一班。',
                $log->id,
                PHP_EOL,
                $log->creator?->username ?? '—',
                PHP_EOL,
                $sourceLabel ?: '—',
                PHP_EOL,
                self::OVERDUE_DAYS,
                PHP_EOL
            ),
            'status' => TodoStatus::PENDING,
            'source_type' => DutyLog::class,
            'source_id' => $log->id,
            'created_by' => $creator?->id ?? $log->creator_id,
            'first_handover_at' => $firstAt,
        ]);

        foreach ($receivers as $u) {
            TodoAssignee::create(['todo_id' => $todo->id, 'user_id' => $u->id]);
        }

        return $todo;
    }

    /**
     * 超时提醒懒检查：首次交接满 5 天仍未完成 → 给管理员生成一条提醒待办。
     * 同一事项仅提醒一次（按 source_type + source_id + type 幂等，含软删记录）。
     * 返回本次新增条数。
     */
    public function runOverdueCheck(): int
    {
        $logs = DutyLog::query()
            ->where('handoff_done', true)
            ->where('status', '!=', 'done')
            ->get();

        $created = 0;
        $threshold = now()->subDays(self::OVERDUE_DAYS);

        foreach ($logs as $log) {
            $firstAt = $this->firstHandoverAt($log);
            if (! $firstAt || $firstAt->gt($threshold)) {
                continue;
            }

            $exists = Todo::withTrashed()
                ->where('type', TodoType::HANDOVER_OVERDUE)
                ->where('source_type', DutyLog::class)
                ->where('source_id', $log->id)
                ->exists();
            if ($exists) {
                continue;
            }

            [$admins, $sourceLabel] = $this->adminReceivers();
            if ($admins->isEmpty()) {
                continue;
            }

            $deadline = $firstAt->copy()->addDays(self::OVERDUE_DAYS);
            $overdueDays = max(1, (int) $firstAt->diffInDays(now()));

            DB::transaction(function () use ($log, $admins, $firstAt, $deadline, $overdueDays, $sourceLabel) {
                // 当前卡在谁手里：最新一条未完成的交接待办（提醒正文里点名，管理员才知道催谁）
                $current = Todo::with('assignees.user')
                    ->where('type', TodoType::HANDOVER)
                    ->where('source_type', DutyLog::class)
                    ->where('source_id', $log->id)
                    ->where('status', TodoStatus::PENDING)
                    ->orderByDesc('id')
                    ->first();

                $currentTo = $current
                    ? $current->assignees->map(fn ($a) => $a->user?->username)->filter()->implode('、')
                    : '';

                $todo = Todo::create([
                    'type' => TodoType::HANDOVER_OVERDUE,
                    'title' => sprintf(
                        '超时 %d 天未完成（时限 %d 天）：%s %s',
                        $overdueDays,
                        self::OVERDUE_DAYS,
                        $log->log_date->format('Y-m-d'),
                        $log->categoryLabel()
                    ),
                    'content' => implode(PHP_EOL, [
                        sprintf(
                            '超时说明：该值班日志自首次交接起已超过 %d 天处理时限，至今仍未完成，请督促当前接收人尽快处理。',
                            self::OVERDUE_DAYS
                        ),
                        sprintf('日志编号：#%d', $log->id),
                        sprintf('分类：%s（日志日期 %s）', $log->categoryLabel(), $log->log_date->format('Y-m-d')),
                        sprintf('首次交接：%s', $firstAt->format('Y-m-d H:i')),
                        sprintf(
                            '处理时限：%d 天，应于 %s 前完成（当前已超 %d 天）',
                            self::OVERDUE_DAYS,
                            $deadline->format('Y-m-d H:i'),
                            $overdueDays
                        ),
                        sprintf('当前接收人：%s', $currentTo ?: '—'),
                        '',
                        sprintf('派单依据：%s', $sourceLabel),
                        '本提醒由系统自动生成，仅通知一次：处理完毕后点「完成」即可归档。提醒不影响原交接流程，接收人仍可继续转交或标记完成，本条不计入交接链路。',
                    ]),
                    'status' => TodoStatus::PENDING,
                    'source_type' => DutyLog::class,
                    'source_id' => $log->id,
                    'first_handover_at' => $firstAt,
                ]);
                foreach ($admins as $u) {
                    TodoAssignee::create(['todo_id' => $todo->id, 'user_id' => $u->id]);
                }
            });
            $created++;
        }

        return $created;
    }
}
