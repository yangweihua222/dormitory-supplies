<?php

namespace App\Http\Controllers\Api;

use App\Enums\NoticeStatus;
use App\Enums\TodoStatus;
use App\Http\Controllers\Controller;
use App\Models\AttendanceRecord;
use App\Models\AutoScheduleRestDay;
use App\Models\Holiday;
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

    /**
     * 当月值班日历（个人中心卡片，全员只读可见）。
     * 与 /api/schedules/calendar 返回结构一致，但不挂 menu:schedule，
     * 让无「值班日历」菜单权限的员工也能在个人中心看到当月全员排班。
     * GET /api/me/duty-calendar?year=YYYY&month=M
     */
    public function dutyCalendar(Request $request): JsonResponse
    {
        $year = (int) $request->input('year', Carbon::now()->year);
        $month = (int) $request->input('month', Carbon::now()->month);
        if ($year < 2000 || $year > 2100 || $month < 1 || $month > 12) {
            return $this->fail(422, '月份参数无效');
        }

        $start = Carbon::create($year, $month, 1)->startOfMonth();
        $end = $start->copy()->endOfMonth();

        $schedules = Schedule::with(['user', 'shift'])
            ->whereBetween('date', [$start->format('Y-m-d'), $end->format('Y-m-d')])
            ->get()
            ->groupBy(fn ($s) => $s->date->format('Y-m-d'));

        // 与菜单值班日历保持一致：假期标注、自动排班休息人员。
        $restDays = AutoScheduleRestDay::with('user')
            ->whereBetween('date', [$start->format('Y-m-d'), $end->format('Y-m-d')])
            ->get()->groupBy(fn ($rest) => $rest->date->format('Y-m-d'));
        $holidays = Holiday::overlapping($start->format('Y-m-d'), $end->format('Y-m-d'))
            ->orderBy('start_date')->orderBy('id')->get();

        $days = [];
        for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
            $dateStr = $date->format('Y-m-d');
            $daySchedules = $schedules->get($dateStr, collect());
            $sorted = $daySchedules->sortBy(fn ($s) => $s->shift?->check_in_time)->values();
            $dayHolidays = $holidays->filter(fn (Holiday $h) => $h->containsDate($dateStr))->pluck('name')->all();
            $scheduledUserIds = $daySchedules->pluck('user_id')->map(fn ($id) => (int) $id)->all();
            $restMembers = $dayHolidays ? [] : $restDays->get($dateStr, collect())
                ->filter(fn ($rest) => $rest->user && ! in_array((int) $rest->user_id, $scheduledUserIds, true))
                ->unique('user_id')->sortBy('user_id')
                ->map(fn ($rest) => [
                    'user_id' => $rest->user_id,
                    'username' => $rest->user?->username,
                ])->values()->all();
            $days[] = [
                'date' => $dateStr,
                'holiday' => $dayHolidays ? implode('、', $dayHolidays) : null,
                'rest_members' => $restMembers,
                'cells' => $sorted->map(fn ($s) => [
                    'id' => $s->id,
                    'user_id' => $s->user_id,
                    'username' => $s->user?->username,
                    'shift_id' => $s->shift_id,
                    'shift_name' => $s->shift?->name,
                    'status' => $s->status->value,
                    'status_label' => $s->status->label(),
                ])->toArray(),
            ];
        }

        return $this->ok(['year' => $year, 'month' => $month, 'days' => $days]);
    }

    /** 当日工作汇总：本人、当日、按发生时间倒序（供工作台右列展示，权限口径与 workload 一致） */
    private function todayActivity(User $user, Carbon $today): array
    {
        $start = $today->copy()->startOfDay();
        $end = $today->copy()->endOfDay();
        $items = [];
        // 统一条目结构：type/type_label/title/occurred_at/detail，detail 为「字段名 => 值」列表
        $act = fn (string $type, string $typeLabel, string $title, ?string $occurredAt, array $detail): array => [
            'type' => $type,
            'type_label' => $typeLabel,
            'title' => $title,
            'occurred_at' => $occurredAt,
            'detail' => array_values(array_filter($detail, fn ($d) => $d['value'] !== null && $d['value'] !== '')),
        ];

        if ($user->hasMenu('visitor')) {
            foreach (\App\Models\VisitorRecord::where('created_by', $user->id)->whereBetween('created_at', [$start, $end])
                ->orderByDesc('created_at')->limit(20)->get() as $row) {
                $items[] = $act('visitor', '人员来访', '人员来访：'.$row->visitor_name, $row->created_at?->format('Y-m-d H:i:s'), [
                    ['label' => '来访人', 'value' => $row->visitor_name],
                    ['label' => '证件号', 'value' => $row->id_number],
                    ['label' => '联系电话', 'value' => $row->phone],
                    ['label' => '来访事由', 'value' => $row->purpose],
                    ['label' => '来访日期', 'value' => trim(($row->visit_date?->format('Y-m-d') ?: '').' '.($row->visit_time ?: ''))],
                    ['label' => '离开时间', 'value' => $row->leave_time],
                    ['label' => '备注', 'value' => $row->remark],
                ]);
            }
        }
        if ($user->hasMenu('work-record')) {
            foreach (\App\Models\WorkRecord::where('created_by', $user->id)->whereBetween('created_at', [$start, $end])
                ->orderByDesc('created_at')->limit(20)->get() as $row) {
                $items[] = $act('work_record', '工作日志', '工作日志：'.\Illuminate\Support\Str::limit($row->description ?: $row->record_date, 40), $row->created_at?->format('Y-m-d H:i:s'), [
                    ['label' => '记录日期', 'value' => $row->record_date?->format('Y-m-d')],
                    ['label' => '日志类型', 'value' => $row->type?->label()],
                    ['label' => '工作内容', 'value' => $row->description],
                    ['label' => '处理情况', 'value' => $row->handling],
                ]);
            }
        }
        if (Schema::hasTable('accommodation_events') && ($user->hasMenu('room') || $user->hasMenu('accommodation'))) {
            // 当日工作汇总只收本人当天「办结」的住宿动作；handover 是发起移交、生成待办给下一班，
            // 事项尚未办结且待办仍在列表中，故不进入本汇总（当月交接统计仍按 handover 事件独立计）。
            $actions = ['arrange_checkin' => '安排入住', 'checkin_complete' => '入住办理', 'transfer' => '调宿', 'checkout' => '退宿'];
            foreach (\App\Models\AccommodationEvent::with('accommodation')->where('operator_id', $user->id)
                ->where('action', '!=', 'handover')
                ->whereBetween('occurred_at', [$start, $end])->orderByDesc('occurred_at')->limit(20)->get() as $row) {
                $actionLabel = $actions[$row->action] ?? '住宿办理';
                $items[] = $act('accommodation', '住宿办理', $actionLabel.'：'.$row->student_name.' '.($row->room_no ?: ''), $row->occurred_at?->format('Y-m-d H:i:s'), [
                    ['label' => '办理类型', 'value' => $actionLabel],
                    ['label' => '学生姓名', 'value' => $row->student_name],
                    ['label' => '学号', 'value' => $row->student_no],
                    ['label' => '房间号', 'value' => $row->room_no],
                    ['label' => '办理明细', 'value' => $row->detail],
                ]);
            }
        }
        // 先取本人当天点完成的待办（来访离开、房卡归还），供下方去重与补齐共用。
        // 口径：本人、当日、todo 已完成，与上方业务记录属同一「本人当日」口径。
        $doneTodos = \App\Models\TodoAssignee::with(['todo' => fn ($q) => $q->select('id', 'type', 'title', 'content', 'source_type', 'source_id', 'status')])
            ->where('user_id', $user->id)
            ->whereBetween('completed_at', [$start, $end])
            ->whereHas('todo', fn ($q) => $q->where('status', \App\Enums\TodoStatus::COMPLETED))
            ->get();
        // 当天已办结「房卡归还」的房卡 id：房卡登记分支需跳过它们，避免同卡当借当还出「房卡借用/代售」+「房卡归还」两条。
        $returnedCardIds = $doneTodos->filter(fn ($a) => $a->todo && $a->todo->getRawOriginal('type') === 'card_return')
            ->pluck('todo.source_id')->all();

        if ($user->hasMenu('card')) {
            foreach (\App\Models\RoomCard::where('created_by', $user->id)->whereBetween('created_at', [$start, $end])
                ->orderByDesc('created_at')->limit(20)->get() as $row) {
                // 当天借出且当天已归还：由下方「房卡归还」补齐统一出一条，不再重复出登记条目
                if (in_array($row->id, $returnedCardIds, true)) {
                    continue;
                }
                $who = trim(($row->student_no ?: '').' '.($row->name ?: ''));
                $items[] = $act('room_card', '房卡'.$row->type->label(), '房卡'.$row->type->label().($who !== '' ? '：'.$who : ''), $row->created_at?->format('Y-m-d H:i:s'), [
                    ['label' => '房卡类型', 'value' => $row->type->label()],
                    ['label' => '学号', 'value' => $row->student_no],
                    ['label' => '姓名', 'value' => $row->name],
                    ['label' => '联系方式', 'value' => $row->contact],
                    ['label' => '数量', 'value' => $row->quantity],
                    ['label' => '发生时间', 'value' => $row->happened_at?->format('Y-m-d H:i')],
                ]);
            }
        }
        $completedRepairIds = [];
        if ($user->hasMenu('repair') && Schema::hasColumn('repairs', 'completed_at')) {
            foreach (\App\Models\Repair::where('completed_by', $user->id)->whereBetween('completed_at', [$start, $end])
                ->orderByDesc('completed_at')->limit(20)->get() as $row) {
                $completedRepairIds[] = $row->id;
                $items[] = $act('repair', '报修完成', '报修完成：'.$row->location, $row->completed_at?->format('Y-m-d H:i:s'), [
                    ['label' => '报修地点', 'value' => $row->location],
                    ['label' => '报修类别', 'value' => trim((($row->category?->label()) ?: '').' '.($row->sub_category ?: ''))],
                    ['label' => '故障描述', 'value' => $row->description],
                    ['label' => '报修日期', 'value' => $row->report_date?->format('Y-m-d')],
                    ['label' => '联系电话', 'value' => $row->contact],
                    ['label' => '完成时间', 'value' => $row->completed_at?->format('Y-m-d H:i')],
                ]);
            }
        }

        // 补齐「当天点击完成」的待办：所有类型都进入当日工作汇总。
        // 来访离开 / 房卡归还 / 维修完成优先使用上方业务记录，按标题去重；其余类型在这里统一兜底，
        // 避免来源记录缺失、被删除或本人没有对应菜单权限时，待办完成后汇总却没有条目。
        $existingTitles = array_column($items, 'title');
        foreach ($doneTodos as $assignee) {
            $todo = $assignee->todo;
            if (! $todo) {
                continue;
            }
            $type = $todo->getRawOriginal('type');
            $at = $assignee->completed_at?->format('Y-m-d H:i:s');
            $detail = [];
            if ($type === 'visitor') {
                $visitor = \App\Models\VisitorRecord::find($todo->source_id);
                $name = $visitor?->visitor_name;
                if (! $name || in_array('人员来访：'.$name, $existingTitles, true)) {
                    continue;
                }
                $typeLabel = '来访离开';
                $title = '来访离开：'.$name;
                $detail = [
                    ['label' => '来访人', 'value' => $name],
                    ['label' => '证件号', 'value' => $visitor->id_number],
                    ['label' => '联系电话', 'value' => $visitor->phone],
                    ['label' => '来访事由', 'value' => $visitor->purpose],
                    ['label' => '离开时间', 'value' => $visitor->leave_time ?: $at],
                    ['label' => '备注', 'value' => $visitor->remark],
                ];
            } elseif ($type === 'card_return') {
                $card = \App\Models\RoomCard::find($todo->source_id);
                if (! $card) {
                    continue;
                }
                $who = trim(($card->student_no ?: '').' '.($card->name ?: ''));
                $typeLabel = '房卡归还';
                $title = '房卡归还'.($who !== '' ? '：'.$who : '');
                $detail = [
                    ['label' => '房卡类型', 'value' => $card->type->label()],
                    ['label' => '学号', 'value' => $card->student_no],
                    ['label' => '姓名', 'value' => $card->name],
                    ['label' => '联系方式', 'value' => $card->contact],
                    ['label' => '数量', 'value' => $card->quantity],
                    ['label' => '归还时间', 'value' => $at],
                ];
            } else {
                $typeLabel = $todo->type->label().'完成';
                $title = $type === 'repair'
                    ? preg_replace('/^维修待办：/', '维修完成：', $todo->title)
                    : $todo->title;
                // 同一次维修可能同时有报修完成记录和待办完成记录：按来源 ID 去重。
                // 不同维修即使地点、类别相同也各自保留，不能只按标题合并。
                if ($type === 'repair') {
                    if (in_array((int) $todo->source_id, $completedRepairIds, true)) {
                        continue;
                    }
                } elseif (in_array($title, $existingTitles, true)) {
                    continue;
                }
            }
            if ($type !== 'repair' && in_array($title, $existingTitles, true)) {
                continue;
            }
            if ($todo->content) {
                $detail[] = ['label' => '事项说明', 'value' => $todo->content];
            }
            $items[] = $act($type === 'visitor' ? 'visitor_leave' : $type, $typeLabel, $title, $at, $detail);
            if ($type === 'repair') {
                $completedRepairIds[] = (int) $todo->source_id;
            } else {
                $existingTitles[] = $title;
            }
        }

        // 排序键精确到秒，避免同分钟内依赖 $items 拼接顺序造成视觉乱序
        usort($items, fn ($a, $b) => ($b['occurred_at'] ?? '') <=> ($a['occurred_at'] ?? ''));

        // 返回给前端仍保持 Y-m-d H:i（卡片只显示时分）
        $items = array_map(fn ($a) => [
            'type' => $a['type'],
            'type_label' => $a['type_label'],
            'title' => $a['title'],
            'occurred_at' => $a['occurred_at'] ? substr($a['occurred_at'], 0, 16) : null,
            'detail' => $a['detail'],
        ], $items);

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
