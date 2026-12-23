<?php

namespace App\Http\Controllers\Api;

use App\Enums\NoticeStatus;
use App\Enums\TodoStatus;
use App\Http\Controllers\Controller;
use App\Models\AttendanceRecord;
use App\Models\LeaveBalance;
use App\Models\Notice;
use App\Models\Schedule;
use App\Models\Todo;
use App\Models\User;
use App\Support\ApiResponse;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class PersonalCenterController extends Controller
{
    use ApiResponse;

    /** 个人中心始终只统计本人，管理员也不例外。 */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $today = Carbon::today();
        $monthStart = $today->copy()->startOfMonth();
        $workload = $this->workload($user, $monthStart, $today);

        $assigned = Todo::query()->whereHas('assignees', fn ($q) => $q->where('user_id', $user->id));
        $monthly = (clone $assigned)->whereBetween('todos.created_at', [$monthStart, $today->copy()->endOfDay()]);
        $monthTotal = (clone $monthly)->count();
        $monthDone = (clone $monthly)->where('status', TodoStatus::COMPLETED)
            ->whereHas('assignees', fn ($q) => $q->where('user_id', $user->id)->whereNotNull('completed_at'))->count();
        $pending = (clone $assigned)->where('status', TodoStatus::PENDING)->count();
        $weekDone = Todo::query()->where('status', TodoStatus::COMPLETED)
            ->whereHas('assignees', fn ($q) => $q->where('user_id', $user->id)
                ->whereNotNull('completed_at')->whereBetween('completed_at', [$today->copy()->subDays(6)->startOfDay(), $today->copy()->endOfDay()]))->count();

        $byType = Todo::query()->whereHas('assignees', fn ($q) => $q->where('user_id', $user->id))
            ->whereBetween('todos.created_at', [$monthStart, $today->copy()->endOfDay()])
            ->selectRaw('type, COUNT(*) as total')
            ->selectRaw("SUM(CASE WHEN status = 'completed' AND EXISTS (SELECT 1 FROM todo_assignees ta WHERE ta.todo_id = todos.id AND ta.user_id = ? AND ta.completed_at IS NOT NULL) THEN 1 ELSE 0 END) as done", [$user->id])
            ->groupBy('type')->get()
            ->map(fn ($row) => ['type' => $row->type, 'type_label' => $this->typeLabel($row->type), 'total' => (int) $row->total, 'done' => (int) $row->done])
            ->values();

        $recent = Todo::query()->join('todo_assignees', 'todo_assignees.todo_id', '=', 'todos.id')
            ->where('todo_assignees.user_id', $user->id)
            ->whereNotNull('todo_assignees.completed_at')
            ->whereBetween('todo_assignees.completed_at', [$today->copy()->subDays(29)->startOfDay(), $today->copy()->endOfDay()])
            ->orderByDesc('todo_assignees.completed_at')->limit(5)
            ->get(['todos.id', 'todos.title', 'todos.type', 'todo_assignees.completed_at as my_completed_at'])
            ->map(fn ($todo) => ['id' => $todo->id, 'title' => $todo->title, 'type_label' => $this->typeLabel($todo->type), 'completed_at' => $todo->my_completed_at ? Carbon::parse($todo->my_completed_at)->format('Y-m-d H:i') : null]);

        $schedules = Schedule::with('shift')->where('user_id', $user->id)
            ->whereBetween('date', [$monthStart->toDateString(), $today->copy()->endOfDay()])->get();
        $records = AttendanceRecord::where('user_id', $user->id)
            ->whereIn('shift_id', $schedules->pluck('shift_id')->unique())->whereNotNull('check_in_at')->get()
            ->groupBy(fn ($r) => $r->date->toDateString().'-'.$r->shift_id);
        $expected = $actual = $late = $early = $absent = $leave = $ongoing = $normal = 0;
        foreach ($schedules as $schedule) {
            $isLeave = $schedule->status->value === 'leave' || $schedule->leave_id;
            if ($isLeave) { $leave++; continue; }
            $outTime = $schedule->shift->check_out_time;
            $end = $schedule->date->copy()->setTime((int) $outTime->format('H'), (int) $outTime->format('i'), (int) $outTime->format('s'));
            if ($schedule->shift->check_out_time <= $schedule->shift->check_in_time) { $end->addDay(); }
            if ($end->greaterThan(now())) { $ongoing++; continue; }
            $expected++;
            $record = $records->get($schedule->date->toDateString().'-'.$schedule->shift_id)?->first();
            if ($record) {
                $actual++;
                $isLate = $record->late_minutes > 0;
                $isEarly = $record->early_leave_minutes > 0;
                if ($isLate) { $late++; }
                if ($isEarly) { $early++; }
                // 正常 = 有打卡且未迟到未早退（按班次去重，与迟到/早退互斥）
                if (! $isLate && ! $isEarly) { $normal++; }
            } else { $absent++; }
        }

        $week = [];
        for ($i = 0; $i < 7; $i++) {
            $date = $today->copy()->addDays($i);
            $rows = Schedule::with('shift')->where('user_id', $user->id)->whereDate('date', $date->toDateString())
                ->orderBy('shift_id')->get()->map(fn ($s) => [
                    'id' => $s->id,
                    'shift_name' => $s->shift?->name ?? '未设置班次',
                    'shift_time' => $s->shift ? $s->shift->check_in_time?->format('H:i').'-'.$s->shift->check_out_time?->format('H:i') : '—',
                    'on_leave' => $s->status->value === 'leave' || (bool) $s->leave_id,
                ]);
            $week[] = ['date' => $date->toDateString(), 'weekday' => $this->weekday($date), 'schedules' => $rows];
        }

        $todayActivity = $this->todayActivity($user, $today);

        $balance = LeaveBalance::where('user_id', $user->id)->first();
        $latestNotices = Schema::hasTable('notices') ? Notice::with(['reads' => fn ($q) => $q->where('user_id', $user->id)])
            ->where('status', NoticeStatus::PUBLISHED)->orderByDesc('is_pinned')->orderByDesc('published_at')->orderByDesc('id')
            ->limit(10)->get()->map(fn ($n) => [
                'id' => $n->id, 'title' => $n->title,
                'content_summary' => mb_strimwidth(trim(preg_replace('/\s+/u', ' ', strip_tags($n->content))), 0, 80, '…'),
                'published_at' => $n->published_at?->format('Y-m-d H:i'),
                'is_pinned' => $n->is_pinned, 'is_read' => $n->reads->isNotEmpty(),
            ]) : collect();

        return $this->ok([
            'work' => [
                'month' => $monthStart->format('Y-m'), 'month_total' => $monthTotal, 'month_done' => $monthDone,
                'rate' => $monthTotal ? round($monthDone / $monthTotal * 100) : 0,
                'pending' => $pending, 'week_done' => $weekDone, 'by_type' => $byType, 'recent' => $recent,
                'modules' => $workload['modules'], 'statistics' => $workload['statistics'], 'recent_activity' => $workload['recent'],
            ],
            'attendance' => [
                'month' => $monthStart->format('Y-m'), 'expected' => $expected, 'actual' => $actual,
                'late' => $late, 'early' => $early, 'absent' => $absent, 'normal' => $normal, 'leave' => $leave, 'ongoing' => $ongoing,
                'rate' => $expected ? round($actual / $expected * 100) : 0,
                // 迟到早退率 = (迟到班次数 + 早退班次数) / 应到班次；同一班次既迟到又早退计 2 次，故可能 >100%
                'late_early_rate' => $expected ? round(($late + $early) / $expected * 100) : 0,
            ],
            'leave_balance' => $balance ? ['total_days' => $balance->total_days, 'remain_days' => $balance->remain_days] : null,
            'week_schedules' => $week,
            'notices' => $latestNotices,
            'today_activity' => $todayActivity,
        ]);
    }

    /** 当日工作汇总：本人、当日、按发生时间倒序（供工作台右列展示，权限口径与 workload 一致） */
    private function todayActivity(User $user, Carbon $today): array
    {
        $start = $today->copy()->startOfDay();
        $end = $today->copy()->endOfDay();
        $items = [];

        if ($user->hasMenu('visitor')) {
            foreach (\App\Models\VisitorRecord::where('created_by', $user->id)->whereBetween('created_at', [$start, $end])
                ->orderByDesc('created_at')->limit(20)->get() as $row) {
                $items[] = ['title' => '人员来访：'.$row->visitor_name, 'occurred_at' => $row->created_at?->format('Y-m-d H:i')];
            }
        }
        if ($user->hasMenu('work-record')) {
            foreach (\App\Models\WorkRecord::where('created_by', $user->id)->whereBetween('created_at', [$start, $end])
                ->orderByDesc('created_at')->limit(20)->get() as $row) {
                $items[] = ['title' => '工作日志：'.\Illuminate\Support\Str::limit($row->description ?: $row->record_date, 40), 'occurred_at' => $row->created_at?->format('Y-m-d H:i')];
            }
        }
        if (Schema::hasTable('accommodation_events') && ($user->hasMenu('room') || $user->hasMenu('accommodation'))) {
            $actions = ['arrange_checkin' => '安排入住', 'checkin_complete' => '入住办理', 'transfer' => '调宿', 'checkout' => '退宿', 'handover' => '交接'];
            foreach (\App\Models\AccommodationEvent::with('accommodation')->where('operator_id', $user->id)
                ->whereBetween('occurred_at', [$start, $end])->orderByDesc('occurred_at')->limit(20)->get() as $row) {
                $items[] = ['title' => ($actions[$row->action] ?? '住宿办理').'：'.$row->student_name.' '.($row->room_no ?: ''), 'occurred_at' => $row->occurred_at?->format('Y-m-d H:i')];
            }
        }
        if ($user->hasMenu('card')) {
            foreach (\App\Models\RoomCard::where('created_by', $user->id)->whereBetween('created_at', [$start, $end])
                ->orderByDesc('created_at')->limit(20)->get() as $row) {
                $items[] = ['title' => '房卡'.($row->type === 'borrow' ? '借用' : '代售'), 'occurred_at' => $row->created_at?->format('Y-m-d H:i')];
            }
        }
        if ($user->hasMenu('repair') && Schema::hasColumn('repairs', 'completed_at')) {
            foreach (\App\Models\Repair::where('completed_by', $user->id)->whereBetween('completed_at', [$start, $end])
                ->orderByDesc('completed_at')->limit(20)->get() as $row) {
                $items[] = ['title' => '报修完成：'.$row->location, 'occurred_at' => $row->completed_at?->format('Y-m-d H:i')];
            }
        }
        usort($items, fn ($a, $b) => ($b['occurred_at'] ?? '') <=> ($a['occurred_at'] ?? ''));

        return array_slice($items, 0, 20);
    }

    /** 按本人拥有的菜单权限统计本月实际业务量，与待办生成与否无关。 */
    private function workload(User $user, Carbon $monthStart, Carbon $today): array
    {
        $end = $today->copy()->endOfDay();
        $modules = [];
        $recent = [];
        $metric = fn (string $key, string $label, int $count) => ['key' => $key, 'label' => $label, 'count' => $count];

        if ($user->hasMenu('visitor')) {
            $base = \App\Models\VisitorRecord::where('created_by', $user->id)
                ->whereBetween('created_at', [$monthStart, $end]);
            $modules[] = ['key' => 'visitor', 'label' => '人员来访', 'metrics' => [$metric('count', '本月来访', (clone $base)->count())]];
            foreach ((clone $base)->orderByDesc('created_at')->limit(5)->get() as $row) {
                $recent[] = ['id' => 'visitor-'.$row->id, 'title' => '人员来访：'.$row->visitor_name, 'occurred_at' => $row->created_at?->format('Y-m-d H:i')];
            }
        }

        if ($user->hasMenu('work-record')) {
            $base = \App\Models\WorkRecord::where('created_by', $user->id)
                ->whereBetween('created_at', [$monthStart, $end]);
            $modules[] = ['key' => 'work-record', 'label' => '工作日志', 'metrics' => [$metric('count', '本月记录', (clone $base)->count())]];
            foreach ((clone $base)->orderByDesc('created_at')->limit(5)->get() as $row) {
                $recent[] = ['id' => 'work-'.$row->id, 'title' => '工作日志：'.\Illuminate\Support\Str::limit($row->description ?: $row->record_date, 40), 'occurred_at' => $row->created_at?->format('Y-m-d H:i')];
            }
        }

        if (Schema::hasTable('accommodation_events') && ($user->hasMenu('room') || $user->hasMenu('accommodation'))) {
            $actions = ['arrange_checkin' => '安排入住', 'checkin_complete' => '入住办理', 'transfer' => '调宿', 'checkout' => '退宿', 'handover' => '交接'];
            $metrics = [];
            foreach ($actions as $action => $label) {
                $query = \App\Models\AccommodationEvent::where('operator_id', $user->id)
                    ->where('action', $action)->whereBetween('occurred_at', [$monthStart, $end]);
                $count = $action === 'handover' ? (clone $query)->count() : (clone $query)->distinct('student_no')->count('student_no');
                $metrics[] = $metric($action, $label, $count);
            }
            $modules[] = ['key' => 'accommodation', 'label' => '宿舍管理', 'metrics' => $metrics];
            $rows = \App\Models\AccommodationEvent::with('accommodation')->where('operator_id', $user->id)
                ->whereBetween('occurred_at', [$monthStart, $end])->orderByDesc('occurred_at')->limit(5)->get();
            foreach ($rows as $row) {
                $recent[] = ['id' => 'accommodation-'.$row->id, 'title' => ($actions[$row->action] ?? '住宿办理').'：'.$row->student_name.' '.($row->room_no ?: ''), 'occurred_at' => $row->occurred_at?->format('Y-m-d H:i')];
            }
        }

        if ($user->hasMenu('card')) {
            $metrics = [];
            foreach (['borrow' => '借用', 'resell' => '代售'] as $type => $label) {
                $base = \App\Models\RoomCard::where('created_by', $user->id)->where('type', $type)
                    ->whereBetween('created_at', [$monthStart, $end]);
                $metrics[] = $metric($type, $label, (clone $base)->count());
                foreach ((clone $base)->orderByDesc('created_at')->limit(5)->get() as $row) {
                    $recent[] = ['id' => 'card-'.$row->id, 'title' => '房卡'.$label, 'occurred_at' => $row->created_at?->format('Y-m-d H:i')];
                }
            }
            $modules[] = ['key' => 'card', 'label' => '房卡借售', 'metrics' => $metrics];
        }

        if ($user->hasMenu('repair')) {
            $followed = \App\Models\Repair::where('follower_id', $user->id)
                ->where('report_date', '>=', $monthStart->toDateString())
                ->where('report_date', '<', $today->copy()->addDay()->toDateString())->count();
            $completed = Schema::hasColumn('repairs', 'completed_at')
                ? \App\Models\Repair::where('completed_by', $user->id)->whereBetween('completed_at', [$monthStart, $end])->count() : 0;
            $modules[] = ['key' => 'repair', 'label' => '设施报修', 'metrics' => [$metric('followed', '本月跟修', $followed), $metric('completed', '本月完成', $completed)]];
            if (Schema::hasColumn('repairs', 'completed_at')) {
                foreach (\App\Models\Repair::where('completed_by', $user->id)->whereBetween('completed_at', [$monthStart, $end])
                    ->orderByDesc('completed_at')->limit(5)->get() as $row) {
                    $recent[] = ['id' => 'repair-'.$row->id, 'title' => '报修完成：'.$row->location, 'occurred_at' => $row->completed_at?->format('Y-m-d H:i')];
                }
            }
        }

        usort($recent, fn ($a, $b) => ($b['occurred_at'] ?? '') <=> ($a['occurred_at'] ?? ''));

        // 个人中心固定五项工作量（本月、仅本人）。口径独立于 hasMenu 权限，个人中心只统计本人实际做的事。
        $statistics = [
            $metric('work-record', '工作日志', \App\Models\WorkRecord::where('created_by', $user->id)
                ->whereBetween('created_at', [$monthStart, $end])->count()),
            $metric('accommodation', '住宿办理', Schema::hasTable('accommodation_events')
                ? \App\Models\AccommodationEvent::where('operator_id', $user->id)
                    ->whereBetween('occurred_at', [$monthStart, $end])->count() : 0),
            $metric('card', '房卡借售', \App\Models\RoomCard::where('created_by', $user->id)
                ->whereBetween('created_at', [$monthStart, $end])->count()),
            $metric('repair', '设施报修', Schema::hasColumn('repairs', 'completed_at')
                ? \App\Models\Repair::where('completed_by', $user->id)
                    ->whereBetween('completed_at', [$monthStart, $end])->count() : 0),
            $metric('lost-found', '失物招领', Schema::hasTable('lost_founds')
                ? \App\Models\LostFound::where('reporter_id', $user->id)
                    ->whereBetween('created_at', [$monthStart, $end])->count() : 0),
        ];

        return ['modules' => $modules, 'statistics' => $statistics, 'recent' => array_slice($recent, 0, 8)];
    }

    private function typeLabel(string|\App\Enums\TodoType $type): string
    {
        $type = $type instanceof \App\Enums\TodoType ? $type->value : $type;
        return ['repair' => '维修', 'card_return' => '房卡归还', 'handover' => '住宿交接', 'scrap' => '报废提醒', 'qty_mismatch' => '数量不符', 'handover_overdue' => '交接超时', 'consult_transfer' => '咨询移交'][$type] ?? '其他';
    }

    private function weekday(Carbon $date): string
    {
        return ['星期日', '星期一', '星期二', '星期三', '星期四', '星期五', '星期六'][$date->dayOfWeek];
    }
}
