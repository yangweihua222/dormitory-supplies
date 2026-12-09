<?php

namespace App\Services;

use App\Enums\Identity;
use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use App\Models\Shift;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * 交接接收人解析公共服务（值班日志功能下线后，现仅服务住宿交接）
 * - 交接口径（2026-12-09 用户拍板）：按「点交接的人」当天班次决定接收人——
 *   早班 → 当天晚班人员；晚班 → 次日早班人员。
 *   班次名含「早」判早班、含「晚」判晚班；长白班或无排班按点击时刻落在哪一段判定
 *   （落在晚班时间段内算晚班侧，否则算早班侧）。
 * - 目标班次无人排班时兜底：有对应菜单权限的主管/管理员 → 全部管理员。
 */
class HandoverService
{
    /**
     * 统一交接接收人解析（首次/继续同一逻辑，2026-12-09 口径）。
     * 以「点交接的人」当天班次为准：早班→当天晚班人员；晚班→次日早班人员。
     * $menuKey 用于兜底时筛有对应菜单权限的主管/管理员（住宿=accommodation）。
     * 返回 [接收人集合, 来源说明]。
     */
    public function resolveReceivers(User $actor, Carbon $now, string $menuKey = 'accommodation', ?string $requiredMenu = null): array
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

    /** 有指定菜单权限的主管 + 管理员（排除内置超管） */
    private function permittedManagers(string $menuKey = 'accommodation'): Collection
    {
        return User::withoutBuiltin()
            ->whereIn('identity', [Identity::Admin->value, Identity::Supervisor->value])
            ->whereHas('menus', fn ($q) => $q->where('key', $menuKey))
            ->get();
    }
}
