<?php

namespace App\Services;

use App\Enums\Identity;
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
     * $baseDate 为「应当由哪一天的值班人接手」：首次交接传日志日期与今天的较晚者，接力传操作当天。
     * $excludeUserId 为不应接收的人（首次=日志填写人，接力=当前操作人），避免自己交接给自己。
     * 返回 [接收人集合, 来源说明]。
     */
    public function resolveReceivers(Carbon $baseDate, ?int $excludeUserId = null): array
    {
        $reject = function (Collection $users) use ($excludeUserId): Collection {
            return $excludeUserId
                ? $users->reject(fn ($u) => (int) $u->id === (int) $excludeUserId)->values()
                : $users;
        };

        // ① 当日值班人（班次=值班、非请假）
        $sameDay = Schedule::dutyUsersOn($baseDate);
        if ($sameDay->isNotEmpty()) {
            $others = $reject($sameDay);
            if ($others->isNotEmpty()) {
                return [$others, '当日值班人员'];
            }

            // 当天只有填写人自己值班（日志就是值班人写的）→ 交给下一班，即次日值班人
            $nextDay = $reject(Schedule::dutyUsersOn($baseDate->copy()->addDay()));
            if ($nextDay->isNotEmpty()) {
                return [$nextDay, '次日值班人员（本班由值班人填写，转下一班）'];
            }
        }

        // ② 有「值班日志」菜单权限的主管 + 管理员（他们能进值班日志页继续交接）
        $users = $reject($this->permittedManagers());
        if ($users->isNotEmpty()) {
            return [$users, '有值班日志权限的主管/管理员（无值班排班可接）'];
        }

        // ③ 全部管理员（不限菜单权限，至少能在工作台点完成）
        $users = $reject(User::withoutBuiltin()
            ->where('identity', Identity::Admin->value)
            ->get());

        return [$users, '全体管理员（无值班排班可接）'];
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
        $todo = Todo::create([
            'type' => TodoType::HANDOVER,
            'title' => sprintf(
                '值班日志交接：%s %s（%s）',
                $log->log_date->format('Y-m-d'),
                $log->categoryLabel(),
                $log->creator?->username ?? '未知'
            ),
            'content' => sprintf(
                '日志编号：#%d%s创建人：%s%s派单依据：%s%s请查阅处理后在待办中点「完成」，或视情况继续交接给下一班。',
                $log->id,
                PHP_EOL,
                $log->creator?->username ?? '—',
                PHP_EOL,
                $sourceLabel ?: '—',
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

            DB::transaction(function () use ($log, $admins, $firstAt, $sourceLabel) {
                $todo = Todo::create([
                    'type' => TodoType::HANDOVER_OVERDUE,
                    'title' => sprintf('交接超时提醒：%s %s', $log->log_date->format('Y-m-d'), $log->categoryLabel()),
                    'content' => sprintf(
                        '日志编号：#%d%s首次交接：%s%s已超过 %d 天仍未完成，请督促处理。%s（提醒不影响原交接，可继续转交或完成）',
                        $log->id,
                        PHP_EOL,
                        $firstAt->format('Y-m-d H:i'),
                        PHP_EOL,
                        self::OVERDUE_DAYS,
                        PHP_EOL,
                        $sourceLabel
                    ),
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
