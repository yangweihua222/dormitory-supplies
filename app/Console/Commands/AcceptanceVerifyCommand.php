<?php

namespace App\Console\Commands;

use App\Enums\TodoStatus;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DutyLogController;
use App\Http\Controllers\Api\LeaveController;
use App\Models\AttendanceMakeup;
use App\Models\DutyLog;
use App\Models\Leave;
use App\Models\LeaveBalance;
use App\Models\Schedule;
use App\Models\Todo;
use App\Models\User;
use App\Services\HandoverService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * 验收数据核对器：逐条断言真实库里的结果是否符合业务规则。
 * 只读，不写库。输出 PASS/FAIL 与一份 Markdown 报告。
 */
class AcceptanceVerifyCommand extends Command
{
    protected $signature = 'qiantai:acceptance-verify';

    protected $description = '核对验收数据（工作台/用户/考勤/请假/值班交接）是否真实符合业务规则';

    private array $rows = [];

    private int $pass = 0;

    private int $fail = 0;

    public function handle(): int
    {
        $p = $this->people();
        if (! $p) {
            $this->error('缺少验收人员，请先执行 qiantai:acceptance-seed');

            return self::FAILURE;
        }
        $t = Carbon::today();

        $this->group('账号与登录');
        foreach (['liu' => '1001', 'zhang' => '1005', 'li' => '1009', 'wang' => '1010'] as $key => $no) {
            $u = $p[$key];
            $this->check("工号 {$no} 可登录（密码 123456）", true, Hash::check('123456', $u->password));
        }

        $this->group('工作台');
        $this->dashboard($p, $t);

        $this->group('用户管理');
        $this->users($p);

        $this->group('考勤管理');
        $this->attendance($p, $t);

        $this->group('请假管理');
        $this->leave($p, $t);

        $this->group('值班管理 · 日志与交接');
        $this->duty($p, $t);

        $this->report($t);

        $this->newLine();
        $this->line("合计：PASS {$this->pass} / FAIL {$this->fail}");

        return $this->fail === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function people(): ?array
    {
        $need = ['liu' => '1001', 'gao' => '1002', 'zheng' => '1003', 'zhang' => '1005',
            'yue' => '1006', 'xu_wan' => '1007', 'xu_chang' => '1008', 'li' => '1009', 'wang' => '1010'];
        $out = [];
        foreach ($need as $key => $no) {
            $u = User::where('employee_no', $no)->first();
            if (! $u) {
                return null;
            }
            $out[$key] = $u;
        }

        return $out;
    }

    private function dashboard(array $p, Carbon $t): void
    {
        $c = app(DashboardController::class);

        $admin = $this->data($c->index($this->req($p['liu'])));
        $this->check('管理员工作台返回交接统计', true, isset($admin['stats']['handover_total']));
        $this->check('今日值班人员为徐婷婷', true, in_array('徐婷婷', array_column($admin['duty_users'], 'name'), true));
        $this->check('管理员待办可见他人交接（徐长东名下）', true,
            collect($admin['todos']['list'])->contains(fn ($x) => str_contains($x['title'], '值班日志交接')));

        $staff = $this->data($c->index($this->req($p['li'])));
        $this->check('普通员工工作台无管理员统计块', null, $staff['stats']);
        $this->check('普通员工快速入口只含已授权菜单', ['attendance', 'dutylog', 'leave'],
            array_column($staff['quick_entries'], 'key'));

        $supervisor = $this->data($c->index($this->req($p['wang'])));
        $this->check('主管工作台无管理员统计块', null, $supervisor['stats']);

        $dutyUser = $this->data($c->index($this->req($p['xu_wan'])));
        $this->check('今日值班人今日班次为值班（22:00-08:00）', '值班', $dutyUser['sign_info']['shift_name']);
        $this->check('值班计划签退标注次日 08:00', '次日08:00:00', $dutyUser['sign_info']['plan_check_out']);

        $xu = $this->data($c->index($this->req($p['xu_chang'])));
        $this->check('徐长东待办里有交接过来的日志', true,
            collect($xu['todos']['list'])->contains(fn ($x) => str_contains($x['title'], '值班日志交接')));
    }

    private function users(array $p): void
    {
        $this->check('普通员工无用户管理权限', false, $p['li']->hasMenu('user'));
        $this->check('主管王敏有用户管理权限', true, $p['wang']->hasMenu('user'));
        $super = User::where('employee_no', User::BUILTIN_EMPLOYEE_NO)->first();
        $this->check('超级管理员不受菜单限制（未勾物资也有权限）', true, (bool) $super?->hasMenu('material'));

        $list = $this->data(app(\App\Http\Controllers\Api\UserController::class)->index(
            $this->req($p['wang'], ['pageSize' => 100])
        ));
        $this->check('用户列表可返回全部在册人员（>=9）', true, $list['total'] >= 9);
        $this->check('列表首行为内置超管（置顶）', 'admin', $list['list'][0]['employee_no'] ?? null);
    }

    private function attendance(array $p, Carbon $t): void
    {
        $c = app(AttendanceController::class);
        $range = ['start_date' => $t->copy()->subDays(6)->toDateString(), 'end_date' => $t->toDateString(), 'pageSize' => 100];
        $rows = $this->data($c->index($this->req($p['liu'], $range)))['list'] ?? [];

        $find = fn (string $name, string $date) => collect($rows)->first(
            fn ($r) => $r['username'] === $name && $r['date'] === $date
        );

        $d5 = $t->copy()->subDays(5)->toDateString();
        $d4 = $t->copy()->subDays(4)->toDateString();

        $r = $find('郑涛', $d5);
        $this->check("郑涛 {$d5} 迟到 70 分钟", 70, $r['late_minutes'] ?? null);
        $this->check("郑涛 {$d5} 状态为迟到", 'late', $r['status'] ?? null);

        $r = $find('张杨', $d5);
        $this->check("张杨 {$d5} 早退 30 分钟", 30, $r['early_leave_minutes'] ?? null);
        $this->check("张杨 {$d5} 状态为早退", 'early', $r['status'] ?? null);

        $r = $find('徐婷婷', $d5);
        $this->check("徐婷婷 {$d5} 迟到+早退各 20 分钟", [20, 20], [$r['late_minutes'] ?? null, $r['early_leave_minutes'] ?? null]);

        $r = $find('郑涛', $d4);
        $this->check("郑涛 {$d4} 只签到未签退", 'not_out', $r['status'] ?? null);

        $r = $find('巫昊', $d4);
        $this->check("巫昊 {$d4} 打卡正常", 'normal', $r['status'] ?? null);

        $r = $find('巫昊', $d5);
        $this->check("巫昊 {$d5} 补卡通过后为正常", 'normal', $r['status'] ?? null);
        $this->check("巫昊 {$d5} 补卡状态为已通过", 'approved', $r['makeup_status'] ?? null);

        $r = $find('徐婷婷', $d4);
        $this->check("徐婷婷 {$d4} 补卡待审批", 'pending', $r['makeup_status'] ?? null);

        $r = $find('巫昊', $t->toDateString());
        $this->check('巫昊今日缺卡记为缺勤', 'absent', $r['status'] ?? null);

        $stats = $this->data($c->stats($this->req($p['liu'], $range)));
        $this->check('统计中缺勤 >= 1', true, $stats['absent'] >= 1);

        // 年假区间在 T+5~T+6，单拉一段区间验证「请假」计数
        $leaveStats = $this->data($c->stats($this->req($p['liu'], [
            'start_date' => $t->copy()->addDays(5)->toDateString(),
            'end_date' => $t->copy()->addDays(6)->toDateString(),
        ])));
        $this->check('统计中请假 2 天（年假已联动排班）', 2, $leaveStats['leave']);

        // 数据范围：员工只看自己
        $own = $this->data($c->index($this->req($p['li'], $range)));
        $this->check('普通员工考勤列表看不到他人记录', 0, $own['total']);
    }

    private function leave(array $p, Carbon $t): void
    {
        $c = app(LeaveController::class);
        $list = $this->data($c->index($this->req($p['liu'], ['pageSize' => 50])))['list'] ?? [];

        $byUser = fn (string $name) => collect($list)->firstWhere('username', $name);

        $this->check('郑涛事假为待审批', 'pending', $byUser('郑涛')['status'] ?? null);
        $this->check('张杨年假为已通过', 'approved', $byUser('张杨')['status'] ?? null);
        $this->check('徐婷婷病假为已驳回', 'rejected', $byUser('徐婷婷')['status'] ?? null);

        $bal = LeaveBalance::where('user_id', $p['zhang']->id)->first();
        $this->check('张杨年假余额扣减后剩 8 天', 8.0, (float) ($bal->remain_days ?? 0));

        $leaveDays = Schedule::where('user_id', $p['zhang']->id)
            ->whereIn('date', [$t->copy()->addDays(5)->toDateString(), $t->copy()->addDays(6)->toDateString()])
            ->pluck('status')->map->value->unique()->values()->all();
        $this->check('年假区间排班已置为请假', ['leave'], $leaveDays);

        $staff = $this->data($c->index($this->req($p['zheng'], ['pageSize' => 50])));
        $this->check('员工只能看到自己的请假', 1, $staff['total']);

        $sup = $this->data($c->index($this->req($p['wang'], ['pageSize' => 50])));
        $this->check('主管可见全部请假', 3, $sup['total']);
    }

    private function duty(array $p, Carbon $t): void
    {
        $ids = array_values($this->manifest()['ids']['logs'] ?? []);
        $logs = DutyLog::whereIn('id', $ids)->orderBy('id')->get();
        $this->check('本批生成 8 条值班日志且全部落库', 8, $logs->count());

        $service = app(HandoverService::class);

        // ① 值班人自填 → 顺延次日
        $l1 = $this->findLog($logs, $t->toDateString(), '电梯日常巡检');
        $todo = $this->latestHandoverTodo($l1);
        $this->check('值班人自填日志已标记交接', true, (bool) $l1?->handoff_done);
        $this->check('交接对象为次日值班人 徐长东', ['徐长东'], $this->todoNames($todo));

        // ② 未交接
        $l2 = $this->findLog($logs, $t->toDateString(), '大厅空调滤网更换');
        $this->check('第二条日志仍为未交接（可自行验证交接按钮）', false, (bool) $l2?->handoff_done);

        // ③ 两级接力
        $l3 = $this->findLog($logs, $t->copy()->subDays(2)->toDateString(), '夜间配电室报警器');
        $detail = $this->data(app(DutyLogController::class)->detail($this->req($p['liu']), $l3, $service));
        $this->check('接力链路共 2 次交接', 2, $detail['handover_count']);
        $this->check('接力两跳后停在今日值班人 徐婷婷', ['徐婷婷'], $this->todoNames($this->latestHandoverTodo($l3)));
        $this->check('交接链路保留首次交接时间', true, ! empty($detail['first_handover_at']));

        // ④ 超时
        $l4 = $this->findLog($logs, $t->copy()->subDays(7)->toDateString(), '消防通道堆物清理');
        $overdue = Todo::where('type', 'handover_overdue')->where('source_id', $l4?->id)->first();
        $this->check('超时日志已生成提醒待办', true, (bool) $overdue);
        $this->check('提醒标题含「超时」与「时限 5 天」', true,
            $overdue && str_contains($overdue->title, '超时') && str_contains($overdue->title, '时限 5 天'));
        $this->check('提醒正文写明当前接收人', true,
            $overdue && str_contains($overdue->content, '当前接收人'));
        $d4 = $this->data(app(DutyLogController::class)->detail($this->req($p['liu']), $l4, $service));
        $this->check('详情标记该日志已超时', true, (bool) $d4['is_overdue']);

        // ⑤ 管理员代填 → 当日值班人
        $l5 = $this->findLog($logs, $t->toDateString(), '市卫健委检查组');
        $todo5 = $this->latestHandoverTodo($l5);
        $this->check('管理员代填派给当日值班人 徐婷婷', ['徐婷婷'], $this->todoNames($todo5));
        $this->check('派单依据写明「当日值班人员」', true,
            $todo5 && str_contains((string) $todo5->content, '当日值班人员'));

        // ⑥ 咨询移交
        $l6 = $this->findLog($logs, $t->toDateString(), '宿舍夜间噪音');
        $consult = Todo::where('type', 'consult_transfer')->where('source_id', $l6?->id)->first();
        $this->check('咨询移交生成待办并派给高秀华', ['高秀华'], $this->todoNames($consult));

        // ⑦ 已完成
        $l7 = $this->findLog($logs, $t->toDateString(), '照明灯闪烁');
        $this->check('已完成日志状态为 done', 'done', $l7?->status);

        // ⑧ 交接后被完成
        $l8 = $this->findLog($logs, $t->toDateString(), '访客登记系统自检');
        $this->check('接收人点完成后日志归档为 done', 'done', $l8?->status);
        $this->check('完成后交接待办状态为已完成', 'completed',
            Todo::where('type', 'handover')->where('source_id', $l8?->id)->orderByDesc('id')->first()?->status?->value);

        // 兜底：目标班次无排班时转主管（用服务解析验证，不写库）
        $fallbackDate = $t->copy()->addDays(4);
        [$receivers, $label] = $service->resolveReceivers($p['gao'], $fallbackDate);
        $this->check("{$fallbackDate->toDateString()} 目标班次无排班 → 转值班日志主管", true,
            str_contains($label, '无') && str_contains($label, '排班人员'));
        $this->check('兜底接收人含高秀华', true, $receivers->contains('id', $p['gao']->id));

        // 交接权限：未交接日志只有本人/当班人/管理员可点
        $detail2 = $this->data(app(DutyLogController::class)->detail($this->req($p['li']), $l2, $service));
        $this->check('无关员工看不到「交接」按钮', false, (bool) $detail2['can_handover']);
        $detail2 = $this->data(app(DutyLogController::class)->detail($this->req($p['zhang']), $l2, $service));
        $this->check('创建人本人可以看到「交接」按钮', true, (bool) $detail2['can_handover']);
    }

    // ---------------------------------------------------------------- 工具

    private function findLog($logs, string $date, string $keyword): ?DutyLog
    {
        return $logs->first(function ($l) use ($date, $keyword) {
            if ($l->log_date->toDateString() !== $date) {
                return false;
            }
            $text = json_encode($l->detail, JSON_UNESCAPED_UNICODE) ?: '';

            return str_contains($text, $keyword);
        });
    }

    private function latestHandoverTodo(?DutyLog $log): ?Todo
    {
        if (! $log) {
            return null;
        }

        return Todo::with('assignees.user')
            ->where('type', 'handover')
            ->where('source_id', $log->id)
            ->orderByDesc('id')
            ->first();
    }

    private function todoNames(?Todo $todo): array
    {
        return $todo ? $todo->assignees->map(fn ($a) => $a->user?->username)->filter()->values()->all() : [];
    }

    private function manifest(): array
    {
        $path = storage_path('app/acceptance/manifest.json');

        return is_file($path) ? (json_decode((string) file_get_contents($path), true) ?: []) : [];
    }

    private function req(User $user, array $payload = []): Request
    {
        $r = Request::create('/api/_acceptance', 'POST', $payload);
        $r->headers->set('Accept', 'application/json');
        $r->setUserResolver(fn () => $user);

        return $r;
    }

    private function data($response): array
    {
        $json = method_exists($response, 'getData') ? $response->getData(true) : (array) $response;

        return $json['data'] ?? [];
    }

    private function group(string $title): void
    {
        $this->newLine();
        $this->info("== {$title} ==");
    }

    private function check(string $name, $expected, $actual): void
    {
        $ok = $expected === $actual;
        // 数组比较与浮点/字符串宽松比较
        if (! $ok && is_array($expected) && is_array($actual)) {
            $ok = $expected == $actual;
        }
        if (! $ok && (is_int($expected) || is_float($expected)) && is_numeric($actual)) {
            $ok = (string) $expected === (string) $actual || abs((float) $expected - (float) $actual) < 0.001;
        }

        $ok ? $this->pass++ : $this->fail++;
        $this->line(($ok ? '<fg=green>[PASS]</>' : '<fg=red>[FAIL]</>').' '.$name);
        if (! $ok) {
            $this->line('       期望：'.json_encode($expected, JSON_UNESCAPED_UNICODE).'  实际：'.json_encode($actual, JSON_UNESCAPED_UNICODE));
        }

        $this->rows[] = [$ok, $name, json_encode($expected, JSON_UNESCAPED_UNICODE), json_encode($actual, JSON_UNESCAPED_UNICODE)];
    }

    private function report(Carbon $t): void
    {
        $path = storage_path('app/acceptance/验收报告.md');
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }

        $lines = [
            '# 验收核对报告',
            '',
            '- 生成时间：'.now()->format('Y-m-d H:i:s'),
            '- 业务基准日：'.$t->toDateString(),
            '- 结果：**PASS '.$this->pass.' / FAIL '.$this->fail.'**',
            '',
            '| 结果 | 核对项 | 期望 | 实际 |',
            '| --- | --- | --- | --- |',
        ];
        foreach ($this->rows as [$ok, $name, $exp, $act]) {
            $lines[] = sprintf('| %s | %s | `%s` | `%s` |', $ok ? 'PASS' : '**FAIL**', $name, $exp, $act);
        }

        file_put_contents($path, implode(PHP_EOL, $lines).PHP_EOL);
        $this->newLine();
        $this->line('报告：'.$path);
    }
}
