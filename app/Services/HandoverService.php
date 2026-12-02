<?php

namespace App\Services;

use App\Enums\Identity;
use App\Enums\ScheduleStatus;
use App\Enums\ShiftType;
use App\Enums\TodoStatus;
use App\Enums\TodoType;
use App\Models\DutyLog;
use App\Models\Schedule;
use App\Models\Todo;
use App\Models\TodoAssignee;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 值班日志交接公共服务（需求 §3.2.2 接力制）
 * - 三级兜底解析接收人：当日值班人 → 有 dutylog 权限的主管/管理员 → 全部管理员
 *   值班班次 22:00–08:00 跨夜，排班日期为开始日，因此「日志当天排值班的人」就是当晚接班的人。
 * - 首次交接时间（循环转交不重新计时）
 * - 超时提醒懒检查（首次交接满 5 天未完成，同一事项仅提醒一次）
 */
class HandoverService
{
    /** 超时阈值（天）：全局唯一时间阈值 */
    public const OVERDUE_DAYS = 5;

    /**
     * 三级兜底解析交接接收人。
     * $baseDate 为「应当由哪一天的值班人接手」：首次交接传目标班次日，接力传操作人班次的次日。
     * $excludeUserId 为不应接收的人（首次=日志填写人，接力=当前操作人），避免自己交接给自己。
     * $today 用于生成「当日 / 次日 / 某月某日」的称谓，便于详情与待办里看出派单依据。
     * 返回 [接收人集合, 来源说明]。
     */
    public function resolveReceivers(Carbon $baseDate, ?int $excludeUserId = null, ?Carbon $today = null): array
    {
        $today = $today ? $today->copy()->startOfDay() : Carbon::today();
        $dayWord = $this->dayWord($baseDate, $today);

        $reject = function (Collection $users) use ($excludeUserId): Collection {
            return $excludeUserId
                ? $users->reject(fn ($u) => (int) $u->id === (int) $excludeUserId)->values()
                : $users;
        };

        // ① 该日值班人（班次=值班、非请假）
        $sameDay = Schedule::dutyUsersOn($baseDate);
        if ($sameDay->isNotEmpty()) {
            $others = $reject($sameDay);
            if ($others->isNotEmpty()) {
                return [$others, $this->dutyDayLabel($baseDate, $today)];
            }

            // 当天只有填写人自己值班（日志就是值班人写的）→ 交给下一班，即次日值班人
            $nextDay = $reject(Schedule::dutyUsersOn($baseDate->copy()->addDay()));
            if ($nextDay->isNotEmpty()) {
                return [$nextDay, $this->dutyDayLabel($baseDate->copy()->addDay(), $today)];
            }
        }

        // ② 有「值班日志」菜单权限的主管 + 管理员（他们能进值班日志页继续交接）
        $users = $reject($this->permittedManagers());
        if ($users->isNotEmpty()) {
            return [$users, sprintf('%s无值班人员，转交值班日志主管', $dayWord)];
        }

        // ③ 全部管理员（不限菜单权限，至少能在工作台点完成）
        $users = $reject(User::withoutBuiltin()
            ->where('identity', Identity::Admin->value)
            ->get());

        return [$users, sprintf('%s无值班人员且无值班日志主管，转交系统管理员', $dayWord)];
    }

    /**
     * 首次交接接收人：区分「值班人本人填写」与「他人代填」，并处理跨夜班次跨天。
     *
     * 值班班次 22:00–08:00 跨夜，排班日期记的是开始日：
     *  - 22:00–24:00 提交：日志日 = 当天，下一班 = 次日值班人；
     *  - 00:00–08:00 提交：已跨天，但填写人仍在昨晚那班内，日志归属昨日，
     *    此时「顺延下一班」= 系统当日（今天）的值班人，不能算成明天。
     *  - 值班人自己填写的日志不派给同班其他人，直接顺延下一班；
     *    非值班人（管理员/主管代填）才派给该班当班人员。
     *  - 补填历史日志：下一班已过，按今天在岗的值班人派单。
     */
    public function resolveFirstReceivers(DutyLog $log, ?User $actor, Carbon $now): array
    {
        $today = $now->copy()->startOfDay();
        [$dutyDate, $overnight] = $this->dutyContextOf($log, $now);
        $dutyUserIds = Schedule::dutyUsersOn($dutyDate)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        // 填写人或当前操作人是该值班日的值班人 → 本人填的日志，顺延下一班
        $creatorIsDuty = in_array((int) $log->creator_id, $dutyUserIds, true)
            || ($actor && in_array((int) $actor->id, $dutyUserIds, true));

        $targetDate = ($creatorIsDuty ? $dutyDate->copy()->addDay() : $dutyDate->copy())->max($today);

        [$receivers, $label] = $this->resolveReceivers($targetDate, (int) $log->creator_id, $today);

        // 命中值班排班分支时补一句原因（兜底分支的文案本身已说明「无值班人员」）
        if ($creatorIsDuty && $receivers->isNotEmpty() && str_ends_with($label, '值班人员')) {
            $reason = match (true) {
                $overnight => '跨夜班凌晨提交，顺延至今日班',
                $dutyDate->lt($today) => '补填历史日志，派今日在岗',
                default => '值班人本人填写，顺延下一班',
            };
            $label = sprintf('%s（%s：%s）', $label, $reason, $targetDate->format('n月j日'));
        }

        return [$receivers, $label];
    }

    /**
     * 继续交接接收人（接力）：按操作人所在班次顺延下一班，与首次交接同一套逻辑。
     *  - 值班人接力 → 其班次的下一班（不转给同班其他同事）
     *  - 非值班人（兜底接手的主管/管理员）→ 转交给今日在岗值班人
     *  - 仍无人值班 → 三级兜底
     */
    public function resolveContinueReceivers(User $actor, Carbon $now): array
    {
        $today = $now->copy()->startOfDay();
        $dutyDate = $this->actorDutyDate($actor, $now);

        $targetDate = ($dutyDate ? $dutyDate->copy()->addDay() : $today->copy())->max($today);

        [$receivers, $label] = $this->resolveReceivers($targetDate, (int) $actor->id, $today);

        if ($dutyDate && $receivers->isNotEmpty() && str_ends_with($label, '值班人员')) {
            $label = sprintf('%s（交接人顺延下一班：%s）', $label, $targetDate->format('n月j日'));
        }

        return [$receivers, $label];
    }

    /** 操作人此刻所属的值班日：优先昨晚开始的跨夜班（凌晨仍在班内），其次今天的值班排班 */
    private function actorDutyDate(User $actor, Carbon $now): ?Carbon
    {
        $overnight = $this->ongoingOvernightDutyDate((int) $actor->id, $now);
        if ($overnight) {
            return $overnight;
        }

        $today = $now->copy()->startOfDay();

        return Schedule::dutyUsersOn($today)->contains('id', (int) $actor->id) ? $today : null;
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

    /** 目标值班日的称谓：当日值班人员 / 次日值班人员 / 某月某日值班人员 */
    private function dutyDayLabel(Carbon $date, Carbon $today): string
    {
        return $this->dayWord($date, $today).'值班人员';
    }

    /**
     * 日志所属值班日（班次开始日）+ 是否为跨夜凌晨提交。
     * log_date 为今天、且填写人此刻仍在昨晚开始的跨夜值班中 → 归属昨日并标记跨夜。
     * 其余情况（补填历史、日期被手动改成别的天）以日志日期为准。
     *
     * @return array{0: Carbon, 1: bool}
     */
    private function dutyContextOf(DutyLog $log, Carbon $now): array
    {
        $logDate = $log->log_date->copy()->startOfDay();

        if (! $logDate->isSameDay($now)) {
            return [$logDate, false];
        }

        $ongoing = $this->ongoingOvernightDutyDate((int) $log->creator_id, $now);
        if ($ongoing) {
            return [$ongoing, true];
        }

        return [$logDate, false];
    }

    /**
     * 对外：日志所属值班日（列表「当班人」、交接/操作权限判定用）。
     * 以创建时刻为基准——凌晨提交的跨夜日志归属前一晚那个班。
     */
    public function dutyDateOf(DutyLog $log, ?Carbon $at = null): Carbon
    {
        return $this->dutyContextOf($log, $at ?? $log->created_at ?? now())[0];
    }

    /** 此刻是否仍处于「昨日开始、今日结束」的跨夜值班中；是则返回昨日（班次开始日） */
    private function ongoingOvernightDutyDate(int $userId, Carbon $now): ?Carbon
    {
        $yesterday = $now->copy()->startOfDay()->subDay();

        $schedule = Schedule::with('shift')
            ->where('user_id', $userId)
            ->whereDate('date', $yesterday->toDateString())
            ->where('status', '!=', ScheduleStatus::LEAVE->value)
            ->whereHas('shift', fn ($q) => $q->where('type', ShiftType::DUTY->value))
            ->first();

        $shift = $schedule?->shift;
        if (! $shift) {
            return null;
        }

        $start = $yesterday->copy()->setTimeFrom($shift->check_in_time);
        $end = $yesterday->copy()->setTimeFrom($shift->check_out_time);
        if ($end->lte($start)) {
            $end->addDay(); // 跨夜班：签退落在次日
        }

        return $now->betweenIncluded($start, $end) ? $yesterday : null;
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

    /** 有 dutylog 菜单权限的主管 + 管理员（排除内置超管） */
    private function permittedManagers(): Collection
    {
        return User::withoutBuiltin()
            ->whereIn('identity', [Identity::Admin->value, Identity::Supervisor->value])
            ->whereHas('menus', fn ($q) => $q->where('key', 'dutylog'))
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
        $fallbackTag = str_contains($sourceLabel, '无值班人员') ? '（无值班人员）' : '';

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
