<?php

namespace App\Console\Commands;

use App\Enums\Identity;
use App\Enums\ShiftType;
use App\Enums\TodoStatus;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\DutyLogController;
use App\Http\Controllers\Api\LeaveController;
use App\Http\Controllers\Api\TodoController;
use App\Models\AttendanceMakeup;
use App\Models\AttendanceRecord;
use App\Models\DutyLog;
use App\Models\Leave;
use App\Models\LeaveBalance;
use App\Models\Schedule;
use App\Models\Shift;
use App\Models\Todo;
use App\Models\TodoAssignee;
use App\Models\User;
use App\Services\HandoverService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Http\Request;

/**
 * 验收数据生成器（真实库）
 *
 * 原则：不直接手写业务结果。
 * - 排班：写 schedules（业务前置数据）
 * - 打卡 / 补卡：调用 AttendanceController 真实方法（含迟到早退计算、窗口校验）
 * - 请假 / 审批：调用 LeaveController 真实方法（含年假扣减、排班联动）
 * - 值班日志 / 交接 / 交接完成：调用 DutyLogController + HandoverService 真实逻辑
 * - 超时提醒：调用 HandoverService::runOverdueCheck（懒检查原逻辑）
 *
 * 数据以「相对今天的日期」生成，任何一天执行都成立。
 * 重复执行前用 --reset 清理上一批（只删 manifest 里记录的本命令生成的数据）。
 */
class AcceptanceSeedCommand extends Command
{
    protected $signature = 'qiantai:acceptance-seed {--reset : 先清理上次生成的数据再重建}';

    protected $description = '生成可登录核对的验收数据（排班/值班/交接/超时/请假/考勤/补卡，走真实业务逻辑）';

    private string $manifestPath;

    private array $m = [
        'users' => [], 'schedules' => [], 'records' => [],
        'makeups' => [], 'leaves' => [], 'balances' => [],
        'logs' => [], 'todos' => [], 'schedule_keys' => [],
    ];

    private array $warnings = [];

    public function handle(): int
    {
        $this->manifestPath = storage_path('app/acceptance/manifest.json');
        if (! is_dir(dirname($this->manifestPath))) {
            mkdir(dirname($this->manifestPath), 0777, true);
        }

        if ($this->option('reset')) {
            $this->cleanup();
        }

        try {
            $summary = $this->build();
        } catch (\Throwable $e) {
            Carbon::setTestNow();
            // 失败也要落 manifest：已写入的半批数据必须能被下一次 --reset 清掉
            $this->saveManifest(['today' => Carbon::today()->toDateString()]);
            $this->error('生成失败：'.$e->getMessage());
            $this->line('  at '.$e->getFile().':'.$e->getLine());

            return self::FAILURE;
        } finally {
            Carbon::setTestNow();
        }

        $this->saveManifest($summary);
        $this->renderSummary($summary);

        return self::SUCCESS;
    }

    // ---------------------------------------------------------------- 构建

    private function build(): array
    {
        $today = Carbon::today();
        $people = $this->people();
        $shifts = $this->shifts();

        // 值班排班：刻意避开库里已有的 12-01~12-04 午班人员（高秀华/郑涛/张杨），
        // 避免「同人同日两班」导致今日班次归属歧义。
        // T-7 / T-6 / T-2 / T-1 / T / T+1 / T+2 / T+3（T+4、T+5 故意不排值班 → 兜底场景）
        $dutyPlan = [
            -7 => $people['zhang'],   // 超时场景的起始班
            -6 => $people['zheng'],   // 超时场景的接收班
            -2 => $people['zheng'],   // 两级接力：起点
            -1 => $people['yue'],     // 两级接力：中间班
            0 => $people['xu_wan'],   // 今日值班人员
            1 => $people['xu_chang'], // 次日接班人
            2 => $people['zhang'],
            3 => $people['zheng'],
        ];
        foreach ($dutyPlan as $offset => $user) {
            $this->schedule($user, $today->copy()->addDays($offset), $shifts['duty']);
        }

        // 白班排班（考勤用）：刻意避开库里已有的 12-01~12-04 午班，避免同人同天两班造成签到归属歧义
        foreach ([-5, -4] as $offset) {
            foreach (['zheng', 'zhang', 'yue', 'xu_wan'] as $key) {
                $this->schedule($people[$key], $today->copy()->addDays($offset), $shifts['morning']);
            }
        }
        $this->schedule($people['zhang'], $today->copy()->addDay(), $shifts['morning']);
        $this->schedule($people['yue'], $today, $shifts['morning']); // 今日缺卡 → 缺勤
        // 年假区间排班（审批后会被置为请假）
        $this->schedule($people['zhang'], $today->copy()->addDays(5), $shifts['morning']);
        $this->schedule($people['zhang'], $today->copy()->addDays(6), $shifts['morning']);

        // 年假额度
        foreach (['zheng', 'zhang', 'yue', 'xu_wan'] as $key) {
            $this->balance($people[$key], 10);
        }

        // 考勤：用时间旅行走真实打卡逻辑
        $attendance = $this->attendance($people, $today);

        // 请假：申请 + 审批 / 驳回
        $leaves = $this->leaves($people, $today);

        // 值班日志 + 交接链路 + 超时
        $duty = $this->dutyLogs($people, $today);

        return [
            'today' => $today->format('Y-m-d'),
            'people' => $people,
            'attendance' => $attendance,
            'leaves' => $leaves,
            'duty' => $duty,
            'warnings' => $this->warnings,
        ];
    }

    /** 人员：优先复用库里已有账号，缺的补建（补建账号密码统一 123456） */
    private function people(): array
    {
        $need = [
            'liu' => ['刘天骄', '1001', Identity::Admin],
            'gao' => ['高秀科', '1002', Identity::Supervisor],
            'zheng' => ['郑涵', '1003', Identity::Staff],
            'zhang' => ['张洋', '1005', Identity::Staff],
            'yue' => ['岳明', '1006', Identity::Staff],
            'xu_wan' => ['徐婉', '1007', Identity::Staff],
            'xu_chang' => ['徐长东', '1008', Identity::Staff],
            'li' => ['李雯', '1009', Identity::Staff],
            'wang' => ['王敏', '1010', Identity::Supervisor],
        ];

        $out = [];
        foreach ($need as $key => [$name, $no, $identity]) {
            $user = User::where('employee_no', $no)->first();
            if (! $user) {
                $user = User::create([
                    'username' => $name,
                    'employee_no' => $no,
                    'phone' => '1380000'.$no,
                    'identity' => $identity->value,
                    'password' => '123456',
                ]);
                $this->track('users', $user->id);
            }
            $out[$key] = $user;
        }

        // 两个演示账号的菜单：普通员工 / 主管（主管额外带用户管理，便于验证越权与放行）
        $this->grant($out['li'], ['dashboard', 'attendance', 'leave', 'dutylog', 'dutyrecord']);
        $this->grant($out['wang'], ['dashboard', 'user', 'attendance', 'leave', 'dutylog', 'dutyrecord', 'schedule', 'shift']);

        return $out;
    }

    private function grant(User $user, array $keys): void
    {
        // 只补本命令负责的两个账号，避免动到既有账号权限
        if (! in_array($user->employee_no, ['1009', '1010'], true)) {
            return;
        }
        $ids = \App\Models\Menu::whereIn('key', $keys)->pluck('id')->all();
        $user->menus()->sync($ids);
    }

    private function shifts(): array
    {
        $duty = Shift::where('type', ShiftType::DUTY->value)->first();
        if (! $duty) {
            $duty = Shift::create([
                'name' => '值班', 'check_in_time' => '22:00:00', 'check_out_time' => '08:00:00',
                'check_in_early_minutes' => 15, 'check_out_late_minutes' => 15, 'type' => ShiftType::DUTY->value,
            ]);
        }
        $morning = Shift::where('type', ShiftType::NORMAL->value)->where('name', 'like', '%早%')->first()
            ?? Shift::where('type', ShiftType::NORMAL->value)->orderBy('check_in_time')->first();

        if (! $morning) {
            throw new \RuntimeException('缺少正常班次，请先在班次管理里建一个早班（08:00-12:00）');
        }

        return ['duty' => $duty, 'morning' => $morning];
    }

    private function schedule(User $user, Carbon $date, Shift $shift): Schedule
    {
        $existing = Schedule::where('user_id', $user->id)
            ->whereDate('date', $date->toDateString())
            ->where('shift_id', $shift->id)
            ->first();

        if ($existing) {
            return $existing;
        }

        $schedule = Schedule::create([
            'user_id' => $user->id,
            'date' => $date->toDateString(),
            'shift_id' => $shift->id,
            'status' => 'normal',
        ]);
        $this->track('schedules', $schedule->id);
        // 记录 (人, 日期)：清理时按这个精确删除本命令产生的考勤/补卡，避免动到真实数据
        $this->m['schedule_keys'][] = $user->id.'|'.$date->toDateString();

        return $schedule;
    }

    private function balance(User $user, float $days): void
    {
        $balance = LeaveBalance::firstOrNew(['user_id' => $user->id]);
        if (! $balance->exists) {
            $balance->total_days = $days;
            $balance->remain_days = $days;
            $balance->save();
            $this->track('balances', $balance->id);
        }
    }

    /** 考勤：在对应时刻时间旅行，调用真实 signIn / signOut */
    private function attendance(array $p, Carbon $today): array
    {
        $c = app(AttendanceController::class);
        $out = [];

        // T-5：迟到 / 早退 / 迟到+早退 / 补卡通过
        $out['late'] = $this->punch($c, $p['zheng'], $today->copy()->subDays(5), '09:10', '12:00');
        $out['early'] = $this->punch($c, $p['zhang'], $today->copy()->subDays(5), '07:50', '11:30');
        $out['late_early'] = $this->punch($c, $p['xu_wan'], $today->copy()->subDays(5), '08:20', '11:40');

        // T-4：只签到未签退 / 正常
        $out['not_out'] = $this->punch($c, $p['zheng'], $today->copy()->subDays(4), '08:00', null);
        $out['normal'] = $this->punch($c, $p['yue'], $today->copy()->subDays(4), '07:55', '12:05');
        $this->punch($c, $p['zhang'], $today->copy()->subDays(4), '08:00', '12:00');

        // T-5 缺卡 → 提交补卡 → 管理员通过（写入记录并重算）
        $out['makeup_approved'] = $this->makeup($c, $p['yue'], $today->copy()->subDays(5), '08:00', '12:00', '当日忘记打卡，申请补卡', true, $p['liu']);

        // T-4 缺卡 → 提交补卡，保持待审批
        $out['makeup_pending'] = $this->makeup($c, $p['xu_wan'], $today->copy()->subDays(4), '08:00', '12:00', '外出办事未打卡，申请补卡', false, $p['liu']);

        return $out;
    }

    /** 一次打卡（签到 + 可选签退），返回记录 */
    private function punch(AttendanceController $c, User $user, Carbon $day, string $in, ?string $out): ?AttendanceRecord
    {
        $at = $day->copy()->setTimeFromTimeString($in.':00');
        Carbon::setTestNow($at);
        $res = $c->signIn($this->req($user));
        // 上一次中断留下的同日记录：视为已签到，不中断本次生成
        $this->assertOk('签到 '.$user->username.' '.$at->format('Y-m-d H:i'), $res, [4001]);

        if ($out !== null) {
            Carbon::setTestNow($day->copy()->setTimeFromTimeString($out.':00'));
            $res = $c->signOut($this->req($user, ['is_confirmed' => true, 'returned_cards' => 0, 'returned_keys' => 0]));
            $this->assertOk('签退 '.$user->username, $res, [4006]);
        }

        Carbon::setTestNow();

        $record = AttendanceRecord::where('user_id', $user->id)
            ->whereDate('date', $day->toDateString())
            ->orderByDesc('id')
            ->first();
        if ($record) {
            $this->track('records', $record->id);
        }

        return $record;
    }

    private function makeup(AttendanceController $c, User $user, Carbon $day, string $in, string $out, string $reason, bool $approve, User $admin): ?AttendanceMakeup
    {
        $schedule = Schedule::where('user_id', $user->id)->whereDate('date', $day->toDateString())->first();
        if (! $schedule) {
            $this->warnings[] = "补卡跳过：{$user->username} {$day->toDateString()} 无排班";

            return null;
        }

        Carbon::setTestNow($day->copy()->addDay()->setTime(9, 0));
        $res = $c->makeupStore($this->req($user, [
            'schedule_id' => $schedule->id,
            'check_in_at' => $day->copy()->setTimeFromTimeString($in.':00')->format('Y-m-d H:i:s'),
            'check_out_at' => $day->copy()->setTimeFromTimeString($out.':00')->format('Y-m-d H:i:s'),
            'reason' => $reason,
        ]));
        $data = $this->assertOk('补卡申请 '.$user->username, $res);

        $makeup = AttendanceMakeup::find($data['id'] ?? 0);
        if ($makeup) {
            $this->track('makeups', $makeup->id);
        }

        if ($approve && $makeup) {
            $res = $c->makeupDecide($this->req($admin, ['decision' => 'approve']), $makeup->id);
            $this->assertOk('补卡审批', $res);
        }

        Carbon::setTestNow();

        return $makeup;
    }

    private function leaves(array $p, Carbon $today): array
    {
        $c = app(LeaveController::class);
        $out = [];

        // 待审批（事假）
        Carbon::setTestNow($today->copy()->subDay()->setTime(16, 20));
        $res = $c->store($this->req($p['zheng'], [
            'user_id' => $p['zheng']->id,
            'applied_at' => now()->format('Y-m-d H:i:s'),
            'type' => 'personal',
            'reason' => '家中有事需请假两天',
            'start_date' => $today->copy()->addDays(3)->toDateString(),
            'end_date' => $today->copy()->addDays(4)->toDateString(),
            'substitute_user_id' => $p['zhang']->id,
        ]));
        $out['pending'] = $this->keep('leaves', $this->assertOk('请假申请（待审批）', $res)['id'] ?? null);

        // 年假：申请 → 管理员通过（扣减余额 + 排班置请假）
        Carbon::setTestNow($today->copy()->subDay()->setTime(10, 5));
        $res = $c->store($this->req($p['zhang'], [
            'user_id' => $p['zhang']->id,
            'applied_at' => now()->format('Y-m-d H:i:s'),
            'type' => 'annual',
            'reason' => '年假休息',
            'start_date' => $today->copy()->addDays(5)->toDateString(),
            'end_date' => $today->copy()->addDays(6)->toDateString(),
        ]));
        $data = $this->assertOk('请假申请（年假）', $res);
        $leave = Leave::find($data['id'] ?? 0);
        if ($leave) {
            $this->track('leaves', $leave->id);
            Carbon::setTestNow($today->copy()->subDay()->setTime(11, 0));
            $this->assertOk('年假审批', $c->approve($this->req($p['liu']), $leave));
            $out['approved'] = $leave->id;
        }

        // 病假：申请 → 驳回
        Carbon::setTestNow($today->copy()->subDays(4)->setTime(9, 15));
        $res = $c->store($this->req($p['xu_wan'], [
            'user_id' => $p['xu_wan']->id,
            'applied_at' => now()->format('Y-m-d H:i:s'),
            'type' => 'sick',
            'reason' => '感冒发烧',
            'start_date' => $today->copy()->subDays(3)->toDateString(),
            'end_date' => $today->copy()->subDays(3)->toDateString(),
        ]));
        $data = $this->assertOk('请假申请（病假）', $res);
        $leave = Leave::find($data['id'] ?? 0);
        if ($leave) {
            $this->track('leaves', $leave->id);
            Carbon::setTestNow($today->copy()->subDays(4)->setTime(10, 0));
            $this->assertOk('病假驳回', $c->reject($this->req($p['liu']), $leave));
            $out['rejected'] = $leave->id;
        }

        Carbon::setTestNow();

        return $out;
    }

    private function dutyLogs(array $p, Carbon $today): array
    {
        $c = app(DutyLogController::class);
        $service = app(HandoverService::class);
        $out = [];

        // ① 值班人本人填写 → 顺延次日班（今日值班人 徐婷婷 → 次日 徐长东）
        $log = $this->log($c, $p['xu_wan'], $today, 'service', [
            'project' => '电梯日常巡检', 'progress' => '已完成 1-6 层巡检，运行正常',
            'publish' => true, 'done' => false,
        ], $today->copy()->setTime(22, 40));
        Carbon::setTestNow($today->copy()->setTime(23, 30));
        $this->assertOk('首次交接（值班人自填）', $c->handover($this->req($p['xu_wan']), $log, $service));
        $out['first_to_next'] = $log->id;
        $this->trackLogTodo($log);
        Carbon::setTestNow();

        // ② 今日未交接（供用户自己点「交接」验证）
        $pendingLog = $this->log($c, $p['xu_wan'], $today, 'service', [
            'project' => '大厅空调滤网更换', 'progress' => '待明日备件到位后处理',
            'publish' => false, 'done' => false,
        ], $today->copy()->setTime(9, 20));
        $out['pending_handover'] = $pendingLog->id;

        // ③ 两级接力：T-2 值班人郑涛 → T-1 巫昊 → T 徐婷婷
        $chain = $this->log($c, $p['zheng'], $today->copy()->subDays(2), 'exception', [
            'event_desc' => '夜间配电室报警器间歇鸣响，已联系维保',
            'report' => true, 'process' => '现场确认无明火，已记录并通知维保次日上门',
        ], $today->copy()->subDays(2)->setTime(22, 30));
        Carbon::setTestNow($today->copy()->subDays(2)->setTime(23, 40));
        $this->assertOk('交接（郑涛→巫昊）', $c->handover($this->req($p['zheng']), $chain, $service));
        $this->trackLogTodo($chain);

        Carbon::setTestNow($today->copy()->subDay()->setTime(8, 30));
        $chain->refresh();
        $todo = $this->currentTodo($chain);
        if ($todo) {
            $this->assertOk('接力（巫昊→徐婷婷）', $c->continueHandover($this->req($p['yue']), $chain, $service));
        } else {
            $this->warnings[] = '接力链路：未找到待处理交接待办，已跳过接力';
        }
        Carbon::setTestNow();
        $this->trackLogTodo($chain);
        $out['chain'] = ['log' => $chain->id, 'steps' => 2];

        // ④ 超时：T-7 值班人张洋 → T-6 郑涵，首次交接 7 天前，至今未完成
        $overdue = $this->log($c, $p['zhang'], $today->copy()->subDays(7), 'service', [
            'project' => '消防通道堆物清理', 'progress' => '已清理一半，剩余待协调',
            'publish' => true, 'done' => false,
        ], $today->copy()->subDays(7)->setTime(22, 20));
        Carbon::setTestNow($today->copy()->subDays(7)->setTime(23, 50));
        $this->assertOk('交接（超时场景）', $c->handover($this->req($p['zhang']), $overdue, $service));
        $this->trackLogTodo($overdue);
        Carbon::setTestNow($today->copy()->setTime(13, 0));
        app(HandoverService::class)->runOverdueCheck();
        $this->trackLogTodo($overdue);
        Carbon::setTestNow();
        $out['overdue'] = ['log' => $overdue->id, 'first_handover_at' => optional($service->firstHandoverAt($overdue))->format('Y-m-d H:i')];

        // ⑤ 管理员代填 → 派当日值班人（张洋）
        $proxy = $this->log($c, $p['liu'], $today, 'reception', [
            'visitor' => '市卫健委检查组', 'contact' => '010-88886666',
            'consult_type' => '线下来访', 'matter_type' => '咨询类',
            'matter' => '检查消防与住宿登记台账', 'need_transfer' => false, 'done' => false,
        ], $today->copy()->setTime(9, 50));
        Carbon::setTestNow($today->copy()->setTime(10, 0));
        $this->assertOk('交接（管理员代填）', $c->handover($this->req($p['liu']), $proxy, $service));
        $this->trackLogTodo($proxy);
        Carbon::setTestNow();
        $out['proxy'] = $proxy->id;

        // ⑥ 前台接待需要移交 → 生成咨询移交待办（给高秀科）
        $transfer = $this->log($c, $p['zheng'], $today, 'reception', [
            'visitor' => '学生家长 王女士', 'contact' => '13900001111',
            'consult_type' => '电话接听', 'matter_type' => '投诉类',
            'matter' => '反映宿舍夜间噪音，要求协调换房',
            'need_transfer' => true, 'done' => false, 'transfer_to_user_id' => $p['gao']->id,
        ], $today->copy()->setTime(11, 5));
        $out['transfer'] = $transfer->id;
        $this->trackLogTodo($transfer);

        // ⑦ 已完成日志（无交接）
        $done = $this->log($c, $p['yue'], $today, 'exception', [
            'event_desc' => '一层大厅照明灯闪烁，已更换灯管',
            'report' => false, 'process' => '现场更换灯管，恢复正常',
        ], $today->copy()->setTime(8, 10), 'done');
        $out['done'] = $done->id;

        // ⑧ 交接后被接收人完成 → 日志归档（验证待办完成反写）
        $closed = $this->log($c, $p['xu_wan'], $today, 'service', [
            'project' => '访客登记系统自检', 'progress' => '功能正常',
            'publish' => false, 'done' => false,
        ], $today->copy()->setTime(9, 5));
        Carbon::setTestNow($today->copy()->setTime(9, 40));
        $this->assertOk('交接（待完成场景）', $c->handover($this->req($p['xu_wan']), $closed, $service));
        $this->trackLogTodo($closed);
        Carbon::setTestNow($today->copy()->setTime(12, 30));
        $todo = $this->currentTodo($closed);
        if ($todo) {
            $this->assertOk('接收人完成待办', app(TodoController::class)->complete($this->req($p['xu_chang']), $todo->id));
        }
        Carbon::setTestNow();
        $out['closed'] = $closed->id;

        return $out;
    }

    private function log(DutyLogController $c, User $creator, Carbon $date, string $category, array $detail, Carbon $at, string $status = 'pending'): DutyLog
    {
        Carbon::setTestNow($at);
        $res = $c->store($this->req($creator, [
            'log_date' => $date->toDateString(),
            'category' => $category,
            'status' => $status,
            'creator_id' => $creator->id,
            'detail' => $detail,
        ]));
        $data = $this->assertOk("日志（{$category} / {$creator->username}）", $res);
        $log = DutyLog::find($data['id']);
        $this->track('logs', $log->id);

        return $log;
    }

    private function currentTodo(DutyLog $log): ?Todo
    {
        return Todo::where('type', 'handover')
            ->where('source_type', DutyLog::class)
            ->where('source_id', $log->id)
            ->where('status', TodoStatus::PENDING)
            ->orderByDesc('id')
            ->first();
    }

    /** 记录该日志派生出的全部待办（用于清理） */
    private function trackLogTodo(DutyLog $log): void
    {
        foreach (Todo::withTrashed()->where('source_type', DutyLog::class)->where('source_id', $log->id)->pluck('id') as $id) {
            $this->track('todos', $id);
        }
    }

    // ---------------------------------------------------------------- 工具

    private function req(?User $actor, array $payload = []): Request
    {
        $r = Request::create('/api/_acceptance', 'POST', $payload);
        $r->headers->set('Accept', 'application/json');
        if ($actor) {
            $r->setUserResolver(fn () => $actor);
        }

        return $r;
    }

    private function assertOk(string $label, $response, array $tolerate = []): array
    {
        $json = method_exists($response, 'getData') ? $response->getData(true) : (array) $response;
        $code = $json['code'] ?? -1;
        if ($code !== 0 && ! in_array($code, $tolerate, true)) {
            throw new \RuntimeException($label.' 返回失败：'.($json['message'] ?? json_encode($json, JSON_UNESCAPED_UNICODE)));
        }

        return $json['data'] ?? [];
    }

    private function track(string $bucket, $id): void
    {
        if ($id && isset($this->m[$bucket])) {
            $this->m[$bucket][(int) $id] = (int) $id;
        }
    }

    private function keep(string $bucket, $id)
    {
        $this->track($bucket, $id);

        return $id;
    }

    // ---------------------------------------------------------------- 清理 / 存档

    private function cleanup(): void
    {
        if (! is_file($this->manifestPath)) {
            $this->line('  没有历史 manifest，跳过清理');

            return;
        }

        $m = json_decode((string) file_get_contents($this->manifestPath), true) ?: [];
        // manifest 把各类 id 收在 ids 下；兼容早期扁平结构
        $m = $m['ids'] ?? $m;
        $this->line('  清理上一批验收数据…');

        $logIds = array_values($m['logs'] ?? []);
        $todoIds = array_values($m['todos'] ?? []);

        if ($todoIds) {
            TodoAssignee::whereIn('todo_id', $todoIds)->delete();
            Todo::withTrashed()->whereIn('id', $todoIds)->forceDelete();
        }
        if ($logIds) {
            foreach (Todo::withTrashed()->where('source_type', DutyLog::class)->whereIn('source_id', $logIds)->pluck('id') as $tid) {
                TodoAssignee::where('todo_id', $tid)->delete();
                Todo::withTrashed()->whereKey($tid)->forceDelete();
            }
            DutyLog::whereIn('id', $logIds)->delete();
        }
        if (! empty($m['makeups'])) {
            AttendanceMakeup::whereIn('id', array_values($m['makeups']))->delete();
        }
        if (! empty($m['records'])) {
            AttendanceRecord::withTrashed()->whereIn('id', array_values($m['records']))->forceDelete();
        }
        // 按 (人, 日期) 兜底清理：上一次中断可能留下未被 manifest 记录到的打卡
        foreach ($m['schedule_keys'] ?? [] as $key) {
            [$uid, $date] = array_pad(explode('|', (string) $key), 2, null);
            if ($uid && $date) {
                AttendanceRecord::withTrashed()->where('user_id', (int) $uid)->whereDate('date', $date)->forceDelete();
                AttendanceMakeup::where('user_id', (int) $uid)->whereDate('date', $date)->delete();
            }
        }
        if (! empty($m['leaves'])) {
            Leave::withTrashed()->whereIn('id', array_values($m['leaves']))->forceDelete();
        }
        if (! empty($m['schedules'])) {
            Schedule::withTrashed()->whereIn('id', array_values($m['schedules']))->forceDelete();
        }
        if (! empty($m['balances'])) {
            LeaveBalance::whereIn('id', array_values($m['balances']))->delete();
        }
        if (! empty($m['users'])) {
            User::withTrashed()->whereIn('id', array_values($m['users']))->forceDelete();
        }

        @unlink($this->manifestPath);
        $this->line('  清理完成');
    }

    private function saveManifest(array $summary): void
    {
        // 考勤记录在打卡时已生成，按人+日期回查补齐
        foreach (($summary['attendance'] ?? []) as $record) {
            if ($record instanceof AttendanceRecord) {
                $this->track('records', $record->id);
            }
        }

        $payload = [
            'generated_at' => now()->format('Y-m-d H:i:s'),
            'today' => $summary['today'] ?? null,
            'ids' => array_map(fn ($v) => array_values($v), $this->m),
        ];
        file_put_contents($this->manifestPath, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }

    private function renderSummary(array $s): void
    {
        $p = $s['people'] ?? [];
        $this->newLine();
        $this->info('验收数据已生成（今天 = '.($s['today'] ?? now()->toDateString()).'）');
        $this->newLine();

        $this->table(['账号', '工号', '身份', '密码', '说明'], [
            [$p['liu']->username ?? '-', '1001', '管理员', '123456', '审批请假 / 补卡，可见全部数据'],
            [$p['gao']->username ?? '-', '1002', '主管', '（原密码）', '值班日志兜底接收人'],
            [$p['xu_wan']->username ?? '-', '1007', '员工', '（原密码）', '今日值班人：日志、交接、次日接收'],
            [$p['xu_chang']->username ?? '-', '1008', '员工', '（原密码）', '次日值班人：交接接收人'],
            [$p['zheng']->username ?? '-', '1003', '员工', '（原密码）', '接力起点 + 今日未交接日志'],
            [$p['yue']->username ?? '-', '1006', '员工', '（原密码）', '接力中间班 + 补卡'],
            [$p['zhang']->username ?? '-', '1005', '员工', '（原密码）', '7 天前交接 → 超时提醒'],
            [$p['li']->username ?? '-', '1009', '员工', '123456', '演示账号：普通员工视角'],
            [$p['wang']->username ?? '-', '1010', '主管', '123456', '演示账号：主管视角（含用户管理）'],
            [User::where('employee_no', User::BUILTIN_EMPLOYEE_NO)->value('username') ?? '-', 'admin', '超级管理员', '（原密码）', '全权限，不受菜单限制'],
        ]);

        $this->line('生成数量：排班 '.count($this->m['schedules']).' 条，日志 '.count($this->m['logs']).' 条，待办 '.count($this->m['todos']).' 条，'
            .'考勤 '.count($this->m['records']).' 条，补卡 '.count($this->m['makeups']).' 条，请假 '.count($this->m['leaves']).' 条');

        if ($this->warnings) {
            $this->newLine();
            $this->warn('注意：');
            foreach ($this->warnings as $w) {
                $this->line('  - '.$w);
            }
        }

        $this->newLine();
        $this->line('manifest：'.$this->manifestPath);
        $this->line('重跑请加 --reset，只会删除本命令上次生成的数据。');
    }
}
