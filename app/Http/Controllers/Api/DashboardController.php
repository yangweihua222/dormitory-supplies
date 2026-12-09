<?php

namespace App\Http\Controllers\Api;

use App\Enums\TodoStatus;
use App\Enums\TodoType;
use App\Http\Controllers\Controller;
use App\Models\Accommodation;
use App\Models\AttendanceRecord;
use App\Models\Menu;
use App\Models\Schedule;
use App\Models\Todo;
use App\Models\User;
use App\Support\ApiResponse;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class DashboardController extends Controller
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $today = Carbon::today();

        // 1. 快速入口：按权限过滤的全部菜单项，并挂载当前可见的未完成待办数量
        $pendingCounts = $this->pendingTodoCounts($user);
        $quickEntries = $this->quickEntries($user, $pendingCounts);

        // 2. 今日排班与签到状态
        $signInfo = $this->todaySignInfo($user, $today);

        // 3. 今日值班人员（当天全部排班人员按班次分组）
        $dutyUsers = $this->todayDutyUsers($today);

        // 4. 待办：数据范围按需求 §1.1
        $todos = $this->todos($user);

        // 5. 管理员额外统计
        $stats = $user->isAdmin() ? $this->adminStats($today) : null;

        return $this->ok([
            'date' => $today->format('Y-m-d'),
            'weekday' => $this->weekday($today),
            'quick_entries' => $quickEntries,
            'sign_info' => $signInfo,
            'duty_users' => $dutyUsers,
            'todos' => $todos,
            'stats' => $stats,
        ]);
    }

    /**
     * 快捷入口：是否展示、顺序、名称和图标均由 menus 表控制，
     * is_quick_entry=true 且当前用户有该菜单权限时才展示。
     */

    /** 快捷入口待办角标：复用待办流的可见范围，仅统计未完成；交接按来源模块归类。 */
    private function pendingTodoCounts(User $user): array
    {
        $counts = Todo::query()
            ->visibleTo($user)
            ->where('status', TodoStatus::PENDING)
            ->where(function ($q) {
                $q->where(function ($repair) {
                    $repair->where('type', TodoType::REPAIR)
                        ->orWhere('type', TodoType::CARD_RETURN);
                })
                    ->orWhere(function ($handover) {
                        $handover->where('type', TodoType::HANDOVER)
                            ->where('source_type', Accommodation::class);
                    });
            })
            ->selectRaw('type, COUNT(*) as aggregate')
            ->groupBy('type')
            ->pluck('aggregate', 'type');

        return [
            'accommodation' => (int) $counts->get(TodoType::HANDOVER->value, 0),
            'card' => (int) $counts->get(TodoType::CARD_RETURN->value, 0),
            'repair' => (int) $counts->get(TodoType::REPAIR->value, 0),
        ];
    }

    private function quickEntries(User $user, array $pendingCounts): array
    {
        $keys = $user->menuKeys();
        // 快捷入口名单、顺序和展示信息全部来自菜单表，不再维护代码白名单。
        // 兼容 SQL 尚未执行的旧库：字段不存在时回退历史入口，避免工作台 500。
        $query = Menu::query()->whereNull('parent_id');
        if (Schema::hasColumn('menus', 'is_quick_entry')) {
            $query->where('is_quick_entry', true);
        } else {
            $query->whereIn('key', [
                'attendance', 'shift', 'schedule', 'visitor', 'work-record',
                'leave', 'leavebalance', 'room', 'safety', 'volunteer', 'training',
                'accommodation', 'card', 'repair', 'material', 'inbound', 'outbound',
                'assess', 'assess-appeal', 'peer-review', 'user',
            ]);
        }
        $menus = $query->whereIn('key', $keys)
            ->orderBy('sort')
            ->orderBy('id')
            ->get(['key', 'label', 'icon']);

        $entries = $menus->map(fn ($menu) => [
            'key' => $menu->key,
            'label' => $menu->label,
            'icon' => $menu->icon,
            'pending_count' => $pendingCounts[$menu->key] ?? 0,
        ])->values()->all();

        return $entries;
    }

    private function todaySignInfo(User $user, Carbon $today): array
    {
        // 当天无排班时回看昨日夜班：跨零点期间仍显示该班次状态（可补签）
        $schedule = Schedule::findSignableSchedule($user->id, $today);

        $record = null;
        if ($schedule) {
            $record = AttendanceRecord::with('shift')
                ->where('user_id', $user->id)
                ->where('date', $schedule->date)
                ->where('shift_id', $schedule->shift_id)
                ->first();
        }

        $leave = $schedule && ($schedule->status->value === 'leave' || $schedule->leave_id);

        $status = '今日无排班';
        if ($leave) {
            $status = '请假';
        } elseif ($record && $record->check_in_at) {
            $status = $record->check_out_at ? '已签退' : '已签到';
        } elseif ($schedule) {
            $status = '未签到';
        }

        $planIn = $schedule?->shift?->check_in_time?->format('H:i:s') ?? '—';
        $planOut = $schedule?->shift?->check_out_time?->format('H:i:s') ?? '—';

        // 跨天班次（签退早于签到，签退落在次日）：与班次类型无关，按时间判定
        if ($schedule && $schedule->shift
            && $schedule->shift->check_out_time->format('H:i:s') <= $schedule->shift->check_in_time->format('H:i:s')) {
            $planOut = '次日'.$planOut;
        }

        // 回看昨日夜班（过零点补签场景）：计划签到标注 "昨日"
        if ($schedule && $schedule->date->toDateString() !== $today->toDateString()) {
            $planIn = '昨日'.$planIn;
        }

        return [
            'shift_name' => $schedule?->shift?->name ?? '—',
            'plan_check_in' => $planIn,
            'plan_check_out' => $planOut,
            'check_in_at' => $record?->check_in_at?->format('H:i:s') ?? '—',
            'check_out_at' => $record?->check_out_at?->format('H:i:s') ?? '—',
            'status' => $status,
            'record_id' => $record?->id,
            'schedule_id' => $schedule?->id,
            'shift_id' => $schedule?->shift_id,
            'returned_cards' => $record?->returned_cards ?? 0,
            'returned_keys' => $record?->returned_keys ?? 0,
        ];
    }

    /**
     * 今日值班人员：当天全部排班人员按班次分组（2026-12-03 口径：不再只取 duty 类型班次）。
     */
    private function todayDutyUsers(Carbon $today): array
    {
        return Schedule::with(['user', 'shift'])
            ->whereDate('date', $today->toDateString())
            ->where('status', '!=', 'leave')
            ->orderBy('shift_id')
            ->get()
            ->groupBy(fn ($s) => $s->shift?->name ?? '未排班次')
            ->map(fn ($group, $shiftName) => [
                'shift_name' => $shiftName,
                'shift_time' => $group->first()?->shift
                    ? sprintf('%s-%s',
                        $group->first()->shift->check_in_time?->format('H:i'),
                        $group->first()->shift->check_out_time?->format('H:i'))
                    : '—',
                'users' => $group->pluck('user')->filter()->unique('id')->values()
                    ->map(fn ($u) => ['id' => $u->id, 'name' => $u->username])->all(),
            ])
            ->values()
            ->all();
    }

    /** 待办：与 /api/todos 共用 Todo::feed()，避免首屏与分页两套口径 */
    private function todos(User $user): array
    {
        return Todo::feed($user, 1);
    }

    private function adminStats(Carbon $today): array
    {
        $monthStart = $today->copy()->startOfMonth();
        $monthEnd = $today->copy()->endOfMonth();

        // 交接统计口径=所有交接操作：type=HANDOVER 即计入，不区分来源模块
        // ——住宿交接及将来其他模块的交接都算；超时提醒待办（HANDOVER_OVERDUE）独立 type 不计入。
        $handoverTotal = Todo::where('type', TodoType::HANDOVER)
            ->whereBetween('created_at', [$monthStart, $monthEnd])
            ->count();

        // 分子与分母统一按「本月创建的交接」口径：分子在分母集合内再筛已完成，
        // 保证 已完成 ≤ 总数、完成率恒 ≤100%（否则跨月「上月建、本月完成」会让分子越界）。
        $handoverDone = Todo::where('type', TodoType::HANDOVER)
            ->where('status', TodoStatus::COMPLETED)
            ->whereBetween('created_at', [$monthStart, $monthEnd])
            ->count();

        // 今日已签人数：今日有签到记录且未签退，或已签退都算
        $signedCount = AttendanceRecord::where('date', $today)
            ->whereNotNull('check_in_at')
            ->distinct('user_id')
            ->count('user_id');

        return [
            'handover_total' => $handoverTotal,
            'handover_done' => $handoverDone,
            'handover_rate' => $handoverTotal > 0 ? round($handoverDone / $handoverTotal * 100) : 0,
            'signed_count' => $signedCount,
        ];
    }

    private function weekday(Carbon $date): string
    {
        return ['星期日', '星期一', '星期二', '星期三', '星期四', '星期五', '星期六'][$date->dayOfWeek];
    }
}
