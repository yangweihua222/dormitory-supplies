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
        $expected = $actual = $late = $early = $absent = $leave = $ongoing = 0;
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
                if ($record->late_minutes > 0) { $late++; }
                if ($record->early_leave_minutes > 0) { $early++; }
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

        $balance = LeaveBalance::where('user_id', $user->id)->first();
        $latestNotices = Schema::hasTable('notices') ? Notice::with(['reads' => fn ($q) => $q->where('user_id', $user->id)])
            ->where('status', NoticeStatus::PUBLISHED)->orderByDesc('is_pinned')->orderByDesc('published_at')->orderByDesc('id')
            ->limit(3)->get()->map(fn ($n) => [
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
            ],
            'attendance' => [
                'month' => $monthStart->format('Y-m'), 'expected' => $expected, 'actual' => $actual,
                'late' => $late, 'early' => $early, 'absent' => $absent, 'leave' => $leave, 'ongoing' => $ongoing,
                'rate' => $expected ? round($actual / $expected * 100) : 0,
            ],
            'leave_balance' => $balance ? ['total_days' => $balance->total_days, 'remain_days' => $balance->remain_days] : null,
            'week_schedules' => $week,
            'notices' => $latestNotices,
        ]);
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
