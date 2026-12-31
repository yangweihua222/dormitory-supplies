<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Enums\Identity;
use App\Enums\MakeupStatus;
use App\Models\AttendanceMakeup;
use App\Models\AttendanceRecord;
use App\Models\Schedule;
use App\Models\Shift;
use App\Models\User;
use App\Support\ApiResponse;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;

class AttendanceController extends Controller
{
    use ApiResponse;

    /**
     * 考勤记录列表
     * GET /api/attendance
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        // Carbon 绑定（而非裸字符串）：SQLite 的 date 列存完整时间串，裸字符串比较会漏行
        $startDate = Carbon::parse($request->input('start_date', Carbon::today()->subDays(6)->toDateString()));
        $endDate = Carbon::parse($request->input('end_date', Carbon::today()->toDateString()));

        $query = Schedule::with(['user', 'shift'])
            ->leftJoin('attendance_records', function ($join) {
                $join->on('attendance_records.user_id', '=', 'schedules.user_id')
                    ->on('attendance_records.date', '=', 'schedules.date')
                    ->on('attendance_records.shift_id', '=', 'schedules.shift_id');
            })
            ->leftJoin('attendance_makeups', function ($join) {
                $join->on('attendance_makeups.user_id', '=', 'schedules.user_id')
                    ->on('attendance_makeups.date', '=', 'schedules.date')
                    ->on('attendance_makeups.shift_id', '=', 'schedules.shift_id');
            })
            ->whereBetween('schedules.date', [$startDate, $endDate])
            ->select([
                'schedules.*',
                'attendance_records.id as record_id',
                'attendance_records.check_in_at',
                'attendance_records.check_out_at',
                'attendance_records.late_minutes',
                'attendance_records.early_leave_minutes',
                'attendance_records.returned_cards',
                'attendance_records.returned_keys',
                'attendance_records.is_confirmed',
                'attendance_records.remark',
                'attendance_records.created_at as record_created_at',
                'attendance_records.updated_at as record_updated_at',
                'attendance_makeups.id as makeup_id',
                'attendance_makeups.status as makeup_status',
                'attendance_makeups.check_in_at as makeup_check_in_at',
                'attendance_makeups.check_out_at as makeup_check_out_at',
                'attendance_makeups.reason as makeup_reason',
                'attendance_makeups.reject_reason as makeup_reject_reason',
            ]);

        // 数据范围：工作人员只看自己；管理员与主管看全部
        if ($user->identity === Identity::Staff) {
            $query->where('schedules.user_id', $user->id);
        } elseif ($request->filled('user_id')) {
            $query->where('schedules.user_id', $request->input('user_id'));
        }

        // 姓名关键字
        if ($kw = trim((string) $request->input('keyword', ''))) {
            $query->whereHas('user', fn ($q) => $q->where('username', 'like', "%{$kw}%"));
        }

        $paginator = $query->orderBy('schedules.date', 'desc')
            ->orderBy('schedules.user_id')
            ->paginate((int) $request->input('pageSize', 10));

        $items = $paginator->getCollection()->map(fn ($s) => $this->scheduleToRow($s));
        $paginator->setCollection($items);

        return $this->page($paginator);
    }

    /**
     * 考勤统计卡片
     * GET /api/attendance/stats
     */
    public function stats(Request $request): JsonResponse
    {
        $user = $request->user();
        $startDate = Carbon::parse($request->input('start_date', Carbon::today()->subDays(6)->toDateString()));
        $endDate = Carbon::parse($request->input('end_date', Carbon::today()->toDateString()));

        $scheduleQuery = Schedule::whereBetween('schedules.date', [$startDate, $endDate]);
        if ($user->identity === Identity::Staff) {
            $scheduleQuery->where('schedules.user_id', $user->id);
        } elseif ($request->filled('user_id')) {
            $scheduleQuery->where('schedules.user_id', $request->input('user_id'));
        }

        $schedules = $scheduleQuery->leftJoin('attendance_records', function ($join) {
            $join->on('attendance_records.user_id', '=', 'schedules.user_id')
                ->on('attendance_records.date', '=', 'schedules.date')
                ->on('attendance_records.shift_id', '=', 'schedules.shift_id');
        })
            ->select([
                'schedules.*',
                'attendance_records.id as record_id',
                'attendance_records.check_in_at',
                'attendance_records.late_minutes',
                'attendance_records.early_leave_minutes',
            ])
            ->get();

        $expected = $schedules->count();
        $actual = 0;
        $late = 0;
        $early = 0;
        $absent = 0;
        $leave = 0;
        $pending = 0;

        foreach ($schedules as $schedule) {
            $status = $this->attendanceStatus($schedule);
            if ($status === 'leave') {
                $leave++;
            } elseif ($status === 'absent') {
                $absent++;
            } elseif ($status === 'pending') {
                $pending++;
            } else {
                $actual++;
                if ($status === 'late') {
                    $late++;
                } elseif ($status === 'early') {
                    $early++;
                } elseif ($status === 'late_early') {
                    $late++;
                    $early++;
                }
            }
        }

        return $this->ok([
            'expected' => $expected,
            'actual' => $actual,
            'late' => $late,
            'early' => $early,
            'absent' => $absent,
            'leave' => $leave,
            'pending' => $pending,
            'date_range' => ['start' => $startDate->toDateString(), 'end' => $endDate->toDateString()],
        ]);
    }

    /**
     * 导出考勤记录（按模板）
     * GET /api/attendance/export
     */
    public function export(Request $request)
    {
        $user = $request->user();
        $startDate = Carbon::parse($request->input('start_date', Carbon::today()->subDays(6)->toDateString()));
        $endDate = Carbon::parse($request->input('end_date', Carbon::today()->toDateString()));
        $startCarbon = $startDate->copy();
        $endCarbon = $endDate->copy();

        // 加载模板
        $templatePath = storage_path('app/templates/attendance.xlsx');
        if (! file_exists($templatePath)) {
            return $this->fail(5001, '考勤导出模板不存在，请联系管理员');
        }

        // 查询排班与考勤（按模板只需要状态）
        $query = Schedule::with(['user', 'shift'])
            ->leftJoin('attendance_records', function ($join) {
                $join->on('attendance_records.user_id', '=', 'schedules.user_id')
                    ->on('attendance_records.date', '=', 'schedules.date')
                    ->on('attendance_records.shift_id', '=', 'schedules.shift_id');
            })
            ->whereBetween('schedules.date', [$startDate, $endDate])
            ->select(['schedules.*', 'attendance_records.id as record_id', 'attendance_records.check_in_at']);

        // 导出与列表同口径：工作人员只看自己，管理员与主管看全部
        if ($user->identity === Identity::Staff) {
            $query->where('schedules.user_id', $user->id);
        } elseif ($request->filled('user_id')) {
            $query->where('schedules.user_id', $request->input('user_id'));
        }

        if ($kw = trim((string) $request->input('keyword', ''))) {
            $query->whereHas('user', fn ($q) => $q->where('username', 'like', "%{$kw}%"));
        }

        $schedules = $query->get();

        // 以日期+用户聚合状态（一人一天只取一条，有多个班次取最严重的）
        $matrix = [];
        foreach ($schedules as $schedule) {
            $dateKey = $schedule->date->format('Y-m-d');
            $userId = $schedule->user_id;
            $status = $this->attendanceStatus($schedule);
            $matrix[$dateKey][$userId] = $this->worseStatus($matrix[$dateKey][$userId] ?? null, $status);
        }

        // 涉及的用户（按 id 排序）
        $userIds = [];
        foreach ($matrix as $dateMatrix) {
            $userIds = array_merge($userIds, array_keys($dateMatrix));
        }
        $userIds = array_unique($userIds);
        sort($userIds, SORT_NUMERIC);
        $users = User::whereIn('id', $userIds)->orderBy('id')->pluck('username', 'id');

        $spreadsheet = IOFactory::load($templatePath);
        $sheet = $spreadsheet->getActiveSheet();
        $highestRow = $sheet->getHighestRow();
        $highestCol = $sheet->getHighestColumn();

        // 清空原模板数据区域（保留样式）
        for ($r = 1; $r <= $highestRow; $r++) {
            for ($c = 1; $c <= Coordinate::columnIndexFromString($highestCol); $c++) {
                $sheet->setCellValue($this->colLetter($c).$r, '');
            }
        }

        // 标题：2026年9月考勤表
        $sheet->setCellValue('A1', $startCarbon->format('Y年n月').'考勤表');

        // 表头：日期\姓名 | 用户1 | 用户2 | ...
        $sheet->setCellValue('A2', '日期\姓名');
        $col = 2; // B 列开始
        foreach ($users as $userId => $username) {
            $sheet->setCellValue($this->colLetter($col).'2', $username);
            $col++;
        }

        // 数据行
        $row = 3;
        $current = $startCarbon->copy();
        while ($current->lte($endCarbon)) {
            $dateKey = $current->format('Y-m-d');
            $sheet->setCellValue('A'.$row, Date::PHPToExcel($current->timestamp));
            $sheet->getStyle('A'.$row)
                ->getNumberFormat()
                ->setFormatCode('yyyy-mm-dd');

            $col = 2;
            foreach ($users as $userId => $username) {
                $status = $matrix[$dateKey][$userId] ?? 'pending';
                $sheet->setCellValue($this->colLetter($col).$row, $this->statusMark($status));
                $col++;
            }

            $current->addDay();
            $row++;
        }

        // 底部签名行位置动态调整
        $footerStartRow = $row + 1;
        $sheet->setCellValue('A'.$footerStartRow, '工作人员：');
        $sheet->setCellValue('A'.($footerStartRow + 1), '考勤员：');
        $sheet->setCellValue('A'.($footerStartRow + 2), '部门领导：');
        $sheet->setCellValue('A'.($footerStartRow + 3), '主管院领导：');

        $fileName = "考勤表_{$startCarbon->format('Y年n月')}.xlsx";

        $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');

        return response()->streamDownload(function () use ($writer, $spreadsheet) {
            $writer->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * 提交补卡申请
     * POST /api/attendance/makeup
     *
     * 参数：schedule_id 排班 ID、check_in_at/check_out_at 补卡时间（至少填一个）、reason 原因
     */
    public function makeupStore(Request $request): JsonResponse
    {
        $data = $request->validate([
            'schedule_id' => 'required|integer',
            'check_in_at' => 'nullable|date',
            'check_out_at' => 'nullable|date',
            'reason' => 'required|string|max:200',
        ]);

        if (empty($data['check_in_at']) && empty($data['check_out_at'])) {
            return $this->fail(4010, '请至少填写签到或签退时间');
        }

        $user = $request->user();
        $schedule = Schedule::with('shift')->find($data['schedule_id']);
        if (! $schedule) {
            return $this->fail(4011, '排班记录不存在');
        }

        // 只能补自己的卡（管理员也只能以本人身份提交，代人补卡通过列表直接审批口径另议）
        if ((int) $schedule->user_id !== (int) $user->id && ! $user->isAdmin()) {
            return $this->fail(4012, '只能对自己的排班提交补卡申请');
        }

        if ($schedule->status->value === 'leave' || $schedule->leave_id) {
            return $this->fail(4013, '请假排班无需补卡');
        }

        // 补卡时间落到排班日期当天；跨天班次的签退自动顺延一天
        $inAt = empty($data['check_in_at']) ? null : Carbon::parse($data['check_in_at']);
        $outAt = empty($data['check_out_at']) ? null : Carbon::parse($data['check_out_at']);
        $inAt = $inAt ? $schedule->date->copy()->setTimeFromTimeString($inAt->format('H:i:s')) : null;
        $outAt = $outAt ? $this->resolveMakeupCheckOut($schedule, $outAt) : null;

        // 已有待审批申请：不允许重复提交
        $exists = AttendanceMakeup::query()
            ->where('user_id', $schedule->user_id)
            ->where('date', $schedule->date)
            ->where('shift_id', $schedule->shift_id)
            ->exists();
        if ($exists) {
            return $this->fail(4014, '该班次已提交过补卡申请，请勿重复提交');
        }

        // 已完整打卡的不允许补卡
        $record = AttendanceRecord::query()
            ->where('user_id', $schedule->user_id)
            ->where('date', $schedule->date)
            ->where('shift_id', $schedule->shift_id)
            ->first();
        if ($record && $record->check_in_at && $record->check_out_at) {
            return $this->fail(4015, '该班次已完成打卡，无需补卡');
        }

        $makeup = AttendanceMakeup::create([
            'user_id' => $schedule->user_id,
            'shift_id' => $schedule->shift_id,
            'date' => $schedule->date,
            'check_in_at' => $inAt,
            'check_out_at' => $outAt,
            'reason' => $data['reason'],
            'status' => MakeupStatus::PENDING,
        ]);

        return $this->ok(['id' => $makeup->id], '补卡申请已提交，等待管理员审批');
    }

    /**
     * 补卡审批
     * POST /api/attendance/makeup/{makeup}/decide
     *
     * 参数：decision=approve|reject、reject_reason（驳回必填）
     */
    public function makeupDecide(Request $request, int $makeup): JsonResponse
    {
        $data = $request->validate([
            'decision' => 'required|in:approve,reject',
            'reject_reason' => 'nullable|required_if:decision,reject|string|max:200',
        ]);

        $user = $request->user();
        if (! $user->isAdmin()) {
            return $this->fail(4020, '仅管理员可审批补卡申请');
        }

        $record = AttendanceMakeup::find($makeup);
        if (! $record) {
            return $this->fail(4021, '补卡申请不存在');
        }
        if (! $record->isPending()) {
            return $this->fail(4022, '该申请已审批，无法重复处理');
        }

        if ($data['decision'] === 'reject') {
            $record->update([
                'status' => MakeupStatus::REJECTED,
                'approver_id' => $user->id,
                'decided_at' => now(),
                'reject_reason' => $data['reject_reason'],
            ]);

            return $this->ok(null, '已驳回补卡申请');
        }

        // 通过：写入/更新考勤记录，按补卡时间如实重算迟到早退
        $schedule = Schedule::with('shift')
            ->where('user_id', $record->user_id)
            ->where('date', $record->date)
            ->where('shift_id', $record->shift_id)
            ->first();
        if (! $schedule) {
            return $this->fail(4023, '关联排班不存在，无法补卡');
        }
        if (! $schedule->shift) {
            return $this->fail(4024, '关联排班的班次已被删除，无法补卡');
        }

        $applied = DB::transaction(function () use ($record, $schedule, $user) {
            $att = AttendanceRecord::firstOrNew([
                'user_id' => $record->user_id,
                'date' => $record->date,
                'shift_id' => $record->shift_id,
            ], [
                'plan_check_in_at' => $schedule->date->copy()->setTimeFrom($schedule->shift->check_in_time),
                'plan_check_out_at' => $this->planCheckOutAt($schedule->date, $schedule->shift),
            ]);

            // 只补空缺的一端，已打卡的时间不覆盖
            if (! $att->check_in_at && $record->check_in_at) {
                $att->check_in_at = $record->check_in_at;
                $att->late_minutes = $this->lateMinutes($att->check_in_at, $att->plan_check_in_at, $schedule->shift);
            }
            if (! $att->check_out_at && $record->check_out_at) {
                $att->check_out_at = $record->check_out_at;
                $att->early_leave_minutes = $this->earlyMinutes($att->check_out_at, $att->plan_check_out_at, $schedule->shift);
            }

            $remark = trim(($att->remark ? $att->remark.'；' : '').'补卡（审批人：'.$user->username.'）');
            $att->remark = $remark;
            $att->save();

            $record->update([
                'status' => MakeupStatus::APPROVED,
                'approver_id' => $user->id,
                'decided_at' => now(),
            ]);

            return [
                'check_in_at' => $att->check_in_at?->format('H:i:s'),
                'check_out_at' => $att->check_out_at?->format('H:i:s'),
                'late_minutes' => (int) $att->late_minutes,
                'early_leave_minutes' => (int) $att->early_leave_minutes,
            ];
        });

        return $this->ok($applied, '补卡已通过，考勤记录已更新');
    }

    /**
     * 补卡签退时间归属：跨天班次且签退早于签到则顺延一天
     */
    private function resolveMakeupCheckOut(Schedule $schedule, Carbon $outAt): Carbon
    {
        $out = $schedule->date->copy()->setTimeFromTimeString($outAt->format('H:i:s'));
        $shift = $schedule->shift;

        if ($shift && $shift->check_in_time && $shift->check_out_time
            && $shift->check_out_time->format('H:i:s') <= $shift->check_in_time->format('H:i:s')) {
            return $out->addDay();
        }

        return $out;
    }

    /**
     * 上班合格截止：计划签到时间 + 宽限分钟数（check_in_early_minutes）。
     * 打卡时间不设限，只有晚于该时刻才算迟到不合格。
     */
    private function qualifiedCheckInEnd(Carbon $planCheckIn, ?Shift $shift): Carbon
    {
        $grace = (int) ($shift?->check_in_early_minutes ?? 15);

        return $planCheckIn->copy()->addMinutes($grace);
    }

    /**
     * 下班合格起点：计划签退时间 - 宽限分钟数（check_out_late_minutes）。
     * 跨天班次的计划签退已含次日，直接减即可；只有早于该时刻才算早退不合格。
     */
    private function qualifiedCheckOutStart(Carbon $planCheckOut, ?Shift $shift): Carbon
    {
        $grace = (int) ($shift?->check_out_late_minutes ?? 15);

        return $planCheckOut->copy()->subMinutes($grace);
    }

    /**
     * 迟到分钟数：晚于合格截止才算迟到；分钟数仍按计划签到时间起算。
     */
    private function lateMinutes(Carbon $actual, ?Carbon $plan, ?Shift $shift = null): int
    {
        if (! $plan || $actual->lessThanOrEqualTo($this->qualifiedCheckInEnd($plan, $shift))) {
            return 0;
        }

        return (int) ceil($plan->diffInMinutes($actual));
    }

    /**
     * 早退分钟数：早于合格起点才算早退；分钟数仍按计划签退时间起算。
     */
    private function earlyMinutes(Carbon $actual, ?Carbon $plan, ?Shift $shift = null): int
    {
        if (! $plan || $actual->greaterThanOrEqualTo($this->qualifiedCheckOutStart($plan, $shift))) {
            return 0;
        }

        return (int) ceil($actual->diffInMinutes($plan));
    }

    /**
     * 签到
     * POST /api/attendance/sign-in
     */
    public function signIn(Request $request): JsonResponse
    {
        $user = $request->user();
        $today = Carbon::today();

        // 当天无排班时回看昨日夜班（跨天班次尚未结束）→ 支持过零点补签
        $schedule = Schedule::findSignableSchedule($user->id, $today);

        if (! $schedule) {
            return $this->fail(4002, '今日无排班，无需签到');
        }

        // 请假中的排班不允许签到（请假审批通过后排班已置为请假状态）
        if ($schedule->status->value === 'leave' || $schedule->leave_id) {
            return $this->fail(4007, '今日请假中，无需签到');
        }

        // 关联班次已被删除的排班（2026-12-31 线上事故）：无法计算计划打卡时间，明确提示而非 500
        if (! $schedule->shift) {
            return $this->fail(4024, '该排班关联的班次已被删除，请联系管理员调整排班后再签到');
        }

        // 考勤记录归属「排班当天」（夜班跨零点补签时为昨天）
        $record = AttendanceRecord::firstOrNew([
            'user_id' => $user->id,
            'date' => $schedule->date,
            'shift_id' => $schedule->shift_id,
        ], [
            'plan_check_in_at' => $schedule->date->copy()->setTimeFrom($schedule->shift->check_in_time),
            'plan_check_out_at' => $this->planCheckOutAt($schedule->date, $schedule->shift),
        ]);

        if ($record->check_in_at) {
            return $this->fail(4001, '今日已签到，无需重复签到');
        }

        $now = Carbon::now();

        // 打卡时间不设限：任何时刻均可签到，是否合格在后台按「计划签到 + 宽限分钟数」判定
        $record->check_in_at = $now;
        $record->late_minutes = $this->lateMinutes($now, $record->plan_check_in_at, $schedule->shift);
        $record->save();

        $lateMinutes = $record->late_minutes;

        return $this->ok([
            'check_in_at' => $now->format('H:i:s'),
            'late_minutes' => $lateMinutes,
        ], '签到成功');
    }

    /**
     * 签退
     * POST /api/attendance/sign-out
     */
    public function signOut(Request $request): JsonResponse
    {
        $request->validate([
            'returned_cards' => 'nullable|integer|min:0',
            'returned_keys' => 'nullable|integer|min:0',
            'is_confirmed' => 'required|boolean',
        ]);

        $user = $request->user();
        $today = Carbon::today();

        if (! $request->boolean('is_confirmed')) {
            return $this->fail(4003, '请先确认物品交接核对');
        }

        // 签退目标：最近一条「已签到未签退」的开放记录（而非只看今天）——
        // 跨天值班（22:00-次日08:00）的签退发生在次日早上，记录挂在排班当天
        $record = AttendanceRecord::with('shift')
            ->where('user_id', $user->id)
            ->whereNotNull('check_in_at')
            ->whereNull('check_out_at')
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->first();

        if (! $record) {
            // 没有开放记录：区分「今天已签退」「今天没签到」「今天没记录」
            $todayRecord = AttendanceRecord::where('user_id', $user->id)
                ->where('date', $today)
                ->first();

            if ($todayRecord && $todayRecord->check_in_at && $todayRecord->check_out_at) {
                return $this->fail(4006, '今日已签退，无需重复签退');
            }
            if ($todayRecord && ! $todayRecord->check_in_at) {
                return $this->fail(4005, '尚未签到，无法签退');
            }

            return $this->fail(4004, '今日无签到记录，无法签退');
        }

        $now = Carbon::now();

        // 打卡时间不设限：任何时刻均可签退，是否合格在后台按「计划签退 - 宽限分钟数」判定
        $record->check_out_at = $now;
        $record->returned_cards = $request->input('returned_cards', 0);
        $record->returned_keys = $request->input('returned_keys', 0);
        $record->is_confirmed = true;
        $record->early_leave_minutes = $this->earlyMinutes($now, $record->plan_check_out_at, $record->shift);
        $record->save();

        $earlyMinutes = $record->early_leave_minutes;

        return $this->ok([
            'check_out_at' => $now->format('H:i:s'),
            'early_leave_minutes' => $earlyMinutes,
        ], '签退成功');
    }

    /**
     * 今日考勤状态（用于实时刷新）
     * GET /api/attendance/today
     */
    public function today(Request $request): JsonResponse
    {
        $user = $request->user();
        $today = Carbon::today();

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

        // 回看昨日夜班时，计划时间补「昨日 / 次日」标注
        $crossDayFallback = $schedule && $schedule->date->toDateString() !== $today->toDateString();
        $planIn = $schedule?->shift?->check_in_time?->format('H:i:s');
        $planOut = $schedule?->shift?->check_out_time?->format('H:i:s');
        if ($crossDayFallback) {
            $planIn = $planIn === null ? null : '昨日'.$planIn;
            $planOut = $planOut === null ? null : '次日'.$planOut;
        }

        // 合格区间（仅用于前端提示，不拦截打卡）：上班合格截止 = 计划签到 + 宽限；下班合格起点 = 计划签退 - 宽限
        $qualifiedInEnd = null;
        $qualifiedOutStart = null;
        if ($schedule && $schedule->shift) {
            $planCheckInAt = $schedule->date->copy()->setTimeFrom($schedule->shift->check_in_time);
            $qualifiedInEnd = $this->qualifiedCheckInEnd($planCheckInAt, $schedule->shift);
            $qualifiedOutStart = $this->qualifiedCheckOutStart(
                $this->planCheckOutAt($schedule->date, $schedule->shift),
                $schedule->shift
            );
        }
        $qualifiedInText = $qualifiedInEnd?->format('H:i');
        $qualifiedOutText = $qualifiedOutStart?->format('H:i');
        if ($crossDayFallback) {
            $qualifiedInText = $qualifiedInText === null ? null : '昨日'.$qualifiedInText;
            $qualifiedOutText = $qualifiedOutText === null ? null : '次日'.$qualifiedOutText;
        }

        return $this->ok([
            'shift_name' => $schedule?->shift?->name ?? null,
            'plan_check_in' => $planIn,
            'plan_check_out' => $planOut,
            'check_in_at' => $record?->check_in_at?->format('H:i:s') ?? null,
            'check_out_at' => $record?->check_out_at?->format('H:i:s') ?? null,
            'returned_cards' => $record?->returned_cards ?? 0,
            'returned_keys' => $record?->returned_keys ?? 0,
            'is_confirmed' => (bool) ($record?->is_confirmed ?? false),
            'leave' => (bool) $leave,
            'status' => $status,
            'check_in_early_minutes' => (int) ($schedule?->shift?->check_in_early_minutes ?? 15),
            'check_out_late_minutes' => (int) ($schedule?->shift?->check_out_late_minutes ?? 15),
            'qualified_check_in_end' => $qualifiedInText,
            'qualified_check_out_start' => $qualifiedOutText,
            'qualified_check_in_end_ts' => $qualifiedInEnd?->getTimestamp(),
            'qualified_check_out_start_ts' => $qualifiedOutStart?->getTimestamp(),
        ]);
    }

    private function scheduleToRow(Schedule $schedule): array
    {
        $status = $this->attendanceStatus($schedule);

        // 跨天班次：签退时间 <= 签到时间 视为次日
        $shift = $schedule->shift;
        $crossDay = $shift && $shift->check_out_time && $shift->check_in_time
            && $shift->check_out_time->format('H:i:s') <= $shift->check_in_time->format('H:i:s');

        return [
            'id' => $schedule->record_id,
            'schedule_id' => $schedule->id,
            'user_id' => $schedule->user_id,
            'username' => $schedule->user?->username,
            'date' => $schedule->date->format('Y-m-d'),
            'shift_name' => $schedule->shift?->name,
            'plan_check_in' => $this->formatTime($schedule->shift?->check_in_time),
            'plan_check_out' => $this->appendNextDay($this->formatTime($schedule->shift?->check_out_time), $crossDay),
            'check_in_at' => $this->formatRecordTime($schedule->check_in_at, $schedule->date),
            'check_out_at' => $this->formatRecordTime($schedule->check_out_at, $schedule->date),
            'late_minutes' => (int) ($schedule->late_minutes ?? 0),
            'early_leave_minutes' => (int) ($schedule->early_leave_minutes ?? 0),
            'returned_cards' => (int) ($schedule->returned_cards ?? 0),
            'returned_keys' => (int) ($schedule->returned_keys ?? 0),
            'status' => $status,
            'status_label' => $this->statusLabel($status),
            'qualified_time' => $this->qualifiedTimeRange($schedule),
            'is_qualified' => $this->qualificationOf($status),
            'qualified_label' => $this->qualificationOf($status) === null
                ? $this->statusLabel($status)
                : ($this->qualificationOf($status) ? '合格' : '不合格'),
            'is_confirmed' => (bool) ($schedule->is_confirmed ?? false),
            'remark' => $schedule->remark,
            'makeup_id' => $schedule->makeup_id,
            'makeup_status' => $schedule->makeup_status,
            'makeup_status_label' => $schedule->makeup_status
                ? MakeupStatus::from($schedule->makeup_status)->label()
                : null,
            'makeup_check_in_at' => $this->formatRecordTime($schedule->makeup_check_in_at, $schedule->date),
            'makeup_check_out_at' => $this->formatRecordTime($schedule->makeup_check_out_at, $schedule->date),
            'makeup_reason' => $schedule->makeup_reason,
            'makeup_reject_reason' => $schedule->makeup_reject_reason,
            'can_makeup' => in_array($status, ['absent', 'pending', 'not_out'], true) && ! $schedule->makeup_status,
            'created_at' => $this->formatDateTime($schedule->record_created_at),
            'updated_at' => $this->formatDateTime($schedule->record_updated_at),
        ];
    }

    private function attendanceStatus(Schedule $schedule): string
    {
        if ($schedule->status->value === 'leave' || $schedule->leave_id) {
            return 'leave';
        }

        $hasRecord = ! is_null($schedule->record_id);
        if (! $hasRecord || is_null($schedule->check_in_at)) {
            // 计划签到时间已过才算缺卡，否则只是未签到
            $planCheckIn = $schedule->date->copy()->setTimeFrom($schedule->shift?->check_in_time ?? '00:00:00');
            if (Carbon::now()->greaterThan($planCheckIn)) {
                return 'absent';
            }

            return 'pending';
        }

        // 已签到但尚未签退：迟到已定（照常标记），否则显示「未签退」而非「正常」
        if (is_null($schedule->check_out_at)) {
            if (($schedule->late_minutes ?? 0) > 0) {
                return 'late';
            }

            return 'not_out';
        }

        $isLate = ($schedule->late_minutes ?? 0) > 0;
        $isEarly = ($schedule->early_leave_minutes ?? 0) > 0;

        if ($isLate && $isEarly) {
            return 'late_early';
        }
        if ($isLate) {
            return 'late';
        }
        if ($isEarly) {
            return 'early';
        }

        return 'normal';
    }

    /**
     * 该排班对应的打卡合格时间区间文案：上班合格截止前 / 下班合格起点后。
     * 跨天班次的下班合格起点标注「次日」，文案随班次宽限动态计算。
     */
    private function qualifiedTimeRange(Schedule $schedule): ?string
    {
        $shift = $schedule->shift;
        if (! $shift || ! $shift->check_in_time || ! $shift->check_out_time) {
            return null;
        }

        $planCheckInAt = $schedule->date->copy()->setTimeFrom($shift->check_in_time);
        $inEnd = $this->qualifiedCheckInEnd($planCheckInAt, $shift);
        $outStart = $this->qualifiedCheckOutStart($this->planCheckOutAt($schedule->date, $shift), $shift);
        $crossDay = $shift->check_out_time->format('H:i:s') <= $shift->check_in_time->format('H:i:s');

        return '上班 '.$inEnd->format('H:i').' 前 / 下班 '.($crossDay ? '次日' : '').$outStart->format('H:i').' 后';
    }

    /**
     * 打卡是否合格：正常=合格；迟到/早退/迟到+早退/缺卡=不合格；
     * 请假/未签到/未签退尚未形成判定，返回 null（前端沿用原状态文案）。
     */
    private function qualificationOf(string $status): ?bool
    {
        return match ($status) {
            'normal' => true,
            'late', 'early', 'late_early', 'absent' => false,
            default => null,
        };
    }

    private function formatTime($value): ?string
    {
        if (is_null($value)) {
            return null;
        }
        if ($value instanceof Carbon) {
            return $value->format('H:i:s');
        }
        try {
            return Carbon::parse($value)->format('H:i:s');
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * 跨天班次：时间后追加（次日）标注
     */
    private function appendNextDay(?string $time, bool $crossDay): ?string
    {
        if (is_null($time)) {
            return null;
        }

        return $crossDay ? $time.'（次日）' : $time;
    }

    /**
     * 实际打卡时间：若与排班日期不是同一天，追加（次日）标注
     */
    private function formatRecordTime($value, Carbon $scheduleDate): ?string
    {
        $time = $this->formatTime($value);
        if (is_null($time)) {
            return null;
        }

        try {
            $date = $value instanceof Carbon ? $value : Carbon::parse($value);

            return $date->format('Y-m-d') === $scheduleDate->format('Y-m-d')
                ? $time
                : $time.'（次日）';
        } catch (\Throwable $e) {
            return $time;
        }
    }

    private function formatDateTime($value): ?string
    {
        if (is_null($value)) {
            return null;
        }
        if ($value instanceof Carbon) {
            return $value->format('Y-m-d H:i:s');
        }
        try {
            return Carbon::parse($value)->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            'normal' => '正常',
            'late' => '迟到',
            'early' => '早退',
            'late_early' => '迟到+早退',
            'absent' => '缺卡',
            'leave' => '请假',
            'pending' => '未签到',
            'not_out' => '未签退',
            default => $status,
        };
    }

    private function statusMark(string $status): string
    {
        return match ($status) {
            'normal' => '√',
            'late' => '迟',
            'early' => '退',
            'late_early' => '迟/退',
            'absent' => '缺',
            'leave' => '假',
            'pending' => '',
            default => '',
        };
    }

    private function colLetter(int $column): string
    {
        $letter = '';
        while ($column > 0) {
            $mod = ($column - 1) % 26;
            $letter = chr(65 + $mod).$letter;
            $column = (int) (($column - $mod) / 26);
        }

        return $letter;
    }

    private function worseStatus(?string $existing, string $new): string
    {
        $severity = [
            'pending' => 0,
            'normal' => 1,
            'not_out' => 2,
            'leave' => 2,
            'late' => 3,
            'early' => 3,
            'late_early' => 4,
            'absent' => 5,
        ];

        if ($existing === null) {
            return $new;
        }

        return ($severity[$existing] ?? 0) >= ($severity[$new] ?? 0) ? $existing : $new;
    }

    private function planCheckOutAt(Carbon $date, $shift): Carbon
    {
        $out = $date->copy()->setTimeFrom($shift->check_out_time);
        // 跨天班次：签退时间 <= 签到时间 则视为次日
        if ($shift->check_out_time->format('H:i:s') <= $shift->check_in_time->format('H:i:s')) {
            $out = $out->addDay();
        }

        return $out;
    }
}
