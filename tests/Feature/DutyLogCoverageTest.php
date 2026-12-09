<?php

namespace Tests\Feature;

use App\Enums\TodoStatus;
use App\Enums\TodoType;
use App\Models\DutyLog;
use App\Models\Schedule;
use App\Models\Shift;
use App\Models\Todo;
use App\Models\TodoAssignee;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 值班管理（值班日志 + 值班记录）全覆盖
 * 覆盖：三类填写校验、编辑/删除权限、移交待办联动、两页数据范围（含来源标签）、
 *       交接权限矩阵、接力转交、待办完成回写、5 天超时提醒幂等、三级兜底。
 */
class DutyLogCoverageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-02 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function dutyShift(): Shift
    {
        return Shift::firstOrCreate(['name' => '值班'], [
            'check_in_time' => '22:00:00',
            'check_out_time' => '08:00:00',
        ]);
    }

    private function dutyOn(User $user, string $date): Schedule
    {
        return Schedule::factory()->create([
            'user_id' => $user->id,
            'date' => $date,
            'shift_id' => $this->dutyShift()->id,
            'status' => 'normal',
        ]);
    }

    /** 按班次名排班（名称含「早」/「晚」决定交接方向） */
    private function shiftOn(User $user, string $date, string $name): Schedule
    {
        $shift = Shift::firstOrCreate(['name' => $name], [
            'check_in_time' => str_contains($name, '晚') ? '18:00:00' : '08:00:00',
            'check_out_time' => str_contains($name, '晚') ? '22:00:00' : '17:00:00',
        ]);

        return Schedule::factory()->create([
            'user_id' => $user->id,
            'date' => $date,
            'shift_id' => $shift->id,
            'status' => 'normal',
        ]);
    }

    private function logUser(array $menus = ['dutylog', 'dutyrecord']): User
    {
        return $this->grantMenus(User::factory()->create(), $menus);
    }

    private function seedLog(User $creator, string $date, string $category = 'service', array $detail = []): DutyLog
    {
        return DutyLog::create([
            'log_date' => $date,
            'category' => $category,
            'creator_id' => $creator->id,
            'status' => 'pending',
            'detail' => array_merge([
                'project' => '电梯巡检',
                'progress' => '正常',
                'publish' => true,
                'done' => false,
            ], $detail),
        ]);
    }

    private function servicePayload(array $detail = [], string $date = '2026-12-02'): array
    {
        return [
            'log_date' => $date,
            'category' => 'service',
            'status' => 'pending',
            'detail' => array_merge([
                'project' => '电梯巡检',
                'progress' => '正常',
                'publish' => true,
                'done' => false,
            ], $detail),
        ];
    }

    private function receptionPayload(User $transferTo, array $detail = [], string $date = '2026-12-02'): array
    {
        return [
            'log_date' => $date,
            'category' => 'reception',
            'status' => 'pending',
            'detail' => array_merge([
                'visitor' => '张先生',
                'contact' => '13800000000',
                'consult_type' => '电话接听',
                'matter_type' => '咨询类',
                'matter' => '咨询入住流程',
                'need_transfer' => true,
                'done' => false,
                'transfer_to_user_id' => $transferTo->id,
            ], $detail),
        ];
    }

    // ---------- 填写逻辑 ----------

    public function test_reception_fill_validation_and_transfer_todo(): void
    {
        $creator = $this->logUser();
        $transfer = $this->grantMenus(User::factory()->create(['username' => '李对接']), 'dutylog');

        // 必填缺失：来访人
        $this->actingAs($creator)->postJson('/api/duty-logs', [
            'log_date' => '2026-12-02',
            'category' => 'reception',
            'status' => 'pending',
            'detail' => ['consult_type' => '电话接听'],
        ])->assertStatus(422)->assertJsonPath('code', 2001)->assertJsonPath('message', '请填写来访人/单位');

        // 需要移交但未选人
        $payload = $this->receptionPayload($transfer, ['transfer_to_user_id' => null]);
        $this->actingAs($creator)->postJson('/api/duty-logs', $payload)
            ->assertStatus(422)->assertJsonPath('message', '请选择移交部门/联系人');

        // 正常提交
        $res = $this->actingAs($creator)->postJson('/api/duty-logs', $this->receptionPayload($transfer));
        $res->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.status', 'pending');
        $logId = $res->json('data.id');

        // 移交待办指派给选定人
        $todo = Todo::where('type', TodoType::CONSULT_TRANSFER->value)->where('source_id', $logId)->firstOrFail();
        $this->assertSame([$transfer->id], TodoAssignee::where('todo_id', $todo->id)->pluck('user_id')->all());

        // 接收人在值班日志操作台能看到交接过来的日志
        $incoming = $this->actingAs($transfer)->getJson('/api/duty-logs?view=dashboard');
        $incoming->assertOk();
        $row = collect($incoming->json('data.list'))->firstWhere('id', $logId);
        $this->assertNotNull($row);
    }

    public function test_reception_done_flag_drives_status(): void
    {
        $creator = $this->logUser();
        $transfer = User::factory()->create();

        $res = $this->actingAs($creator)->postJson('/api/duty-logs', $this->receptionPayload($transfer, [
            'done' => true,
            'need_transfer' => false,
        ]));

        $res->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.status', 'done');
    }

    public function test_exception_and_service_fill(): void
    {
        $creator = $this->logUser();

        // 图片名不合法 → 校验失败
        $this->actingAs($creator)->postJson('/api/duty-logs', [
            'log_date' => '2026-12-02',
            'category' => 'exception',
            'status' => 'pending',
            'detail' => ['event_desc' => '水管漏水', 'report' => true, 'process' => '已联系维修', 'images' => ['x.png']],
        ])->assertStatus(422);

        $exception = $this->actingAs($creator)->postJson('/api/duty-logs', [
            'log_date' => '2026-12-02',
            'category' => 'exception',
            'status' => 'pending',
            'detail' => ['event_desc' => '水管漏水', 'report' => true, 'process' => '已联系维修'],
        ]);
        $exception->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.category_label', '异常情况');

        $service = $this->actingAs($creator)->postJson('/api/duty-logs', $this->servicePayload([
            'progress' => '已完成 3 部电梯巡检',
        ]));
        $service->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.category_label', '服务保障');
        $labels = collect($service->json('data.fields'))->pluck('label')->all();
        $this->assertSame(['保障项目', '进度情况', '提示信息发布', '是否完成'], $labels);
    }

    // ---------- 修改 / 删除逻辑 ----------

    public function test_edit_permission_matrix(): void
    {
        $creator = $this->logUser();
        $other = $this->logUser();
        $admin = $this->adminUser();
        $supervisor = $this->grantMenus(User::factory()->supervisor()->create(), ['dutylog', 'dutyrecord']);

        $log = $this->seedLog($creator, '2026-12-02');

        $this->actingAs($creator)->putJson("/api/duty-logs/{$log->id}", $this->servicePayload(['progress' => '本人修改']))
            ->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.detail.progress', '本人修改');

        $this->actingAs($other)->putJson("/api/duty-logs/{$log->id}", $this->servicePayload(['progress' => '他人修改']))
            ->assertOk()->assertJsonPath('code', 1002)->assertJsonPath('message', '无权修改他人日志');

        // 主管不是管理员，也不是创建人 → 不可改
        $this->actingAs($supervisor)->putJson("/api/duty-logs/{$log->id}", $this->servicePayload(['progress' => '主管修改']))
            ->assertOk()->assertJsonPath('code', 1002);

        $this->actingAs($admin)->putJson("/api/duty-logs/{$log->id}", $this->servicePayload(['progress' => '管理员订正']))
            ->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.detail.progress', '管理员订正');
    }

    public function test_transfer_todo_syncs_on_edit_and_removes_on_cancel(): void
    {
        $creator = $this->logUser();
        $a = User::factory()->create(['username' => '甲部门']);
        $b = User::factory()->create(['username' => '乙部门']);

        $res = $this->actingAs($creator)->postJson('/api/duty-logs', $this->receptionPayload($a));
        $logId = $res->json('data.id');

        // 换接收人 → 原待办改派，不新增
        $this->actingAs($creator)->putJson("/api/duty-logs/{$logId}", $this->receptionPayload($b))
            ->assertOk()->assertJsonPath('code', 0);
        $this->assertSame(1, Todo::where('type', TodoType::CONSULT_TRANSFER->value)->count());
        $todoId = Todo::where('type', TodoType::CONSULT_TRANSFER->value)->value('id');
        $this->assertSame([$b->id], TodoAssignee::where('todo_id', $todoId)->pluck('user_id')->all());

        // 取消移交 → 待办删除
        $this->actingAs($creator)->putJson("/api/duty-logs/{$logId}", $this->receptionPayload($b, [
            'need_transfer' => false,
            'transfer_to_user_id' => null,
        ]))->assertOk()->assertJsonPath('code', 0);

        $this->assertSoftDeleted('todos', ['id' => $todoId]);
    }

    public function test_delete_log_cascades_all_related_todos(): void
    {
        $creator = $this->logUser();
        $receiver = $this->logUser();
        $transfer = User::factory()->create();
        $this->dutyOn($receiver, '2026-12-02');

        // 交接待办
        $handoverLog = $this->seedLog($creator, '2026-12-02');
        $this->actingAs($creator)->postJson("/api/duty-logs/{$handoverLog->id}/handover")
            ->assertOk()->assertJsonPath('code', 0);
        $handoverTodo = Todo::where('type', TodoType::HANDOVER->value)->where('source_id', $handoverLog->id)->firstOrFail();

        $this->actingAs($creator)->deleteJson("/api/duty-logs/{$handoverLog->id}")
            ->assertOk()->assertJsonPath('code', 0);
        $this->assertSoftDeleted('todos', ['id' => $handoverTodo->id]);

        // 移交待办
        $receptionRes = $this->actingAs($creator)->postJson('/api/duty-logs', $this->receptionPayload($transfer, [
            'visitor' => '王女士',
            'consult_type' => '线上咨询',
            'matter_type' => '投诉类',
            'matter' => '投诉噪音',
        ]));
        $receptionRes->assertOk()->assertJsonPath('code', 0);
        $receptionLogId = $receptionRes->json('data.id');
        $transferTodo = Todo::where('type', TodoType::CONSULT_TRANSFER->value)->where('source_id', $receptionLogId)->firstOrFail();

        $this->actingAs($creator)->deleteJson("/api/duty-logs/{$receptionLogId}")
            ->assertOk()->assertJsonPath('code', 0);
        $this->assertSoftDeleted('todos', ['id' => $transferTodo->id]);
    }

    // ---------- 数据范围 ----------

    public function test_dashboard_view_is_today_mine_plus_active_handover(): void
    {
        $me = $this->logUser();
        $other = $this->logUser();

        $todayMine = $this->seedLog($me, '2026-12-02');
        $todayOther = $this->seedLog($other, '2026-12-02');
        $yesterdayMine = $this->seedLog($me, '2026-12-01');
        $yesterdayOther = $this->seedLog($other, '2026-12-01');

        // 工作人员：今日只看自己创建的，不含他人今日、也不含自己的历史
        $res = $this->actingAs($me)->getJson('/api/duty-logs?view=dashboard');
        $res->assertOk()->assertJsonPath('data.total', 1);
        $ids = collect($res->json('data.list'))->pluck('id')->all();
        $this->assertSame([$todayMine->id], $ids);
        $this->assertNotContains($todayOther->id, $ids);
        $this->assertNotContains($yesterdayMine->id, $ids);
        $this->assertNotContains($yesterdayOther->id, $ids);

        // 昨天他人的日志交接给我 → 出现在操作台
        // other 交接时刻 12-02 10:00 判早班侧 → 交当天晚班；把 me 排成 12-02 晚班接收
        $this->shiftOn($me, '2026-12-02', '晚班');
        $this->actingAs($other)->postJson("/api/duty-logs/{$yesterdayOther->id}/handover")
            ->assertOk()->assertJsonPath('code', 0);

        $after = $this->actingAs($me)->getJson('/api/duty-logs?view=dashboard');
        $after->assertOk()->assertJsonPath('data.total', 2);
        $this->assertNotNull(collect($after->json('data.list'))->firstWhere('id', $yesterdayOther->id));
    }

    /** 交接给我后点完成：完成当天仍在值班日志，次日自动消失（历史去值班记录查） */
    public function test_handover_stays_today_and_disappears_next_day_after_complete(): void
    {
        $creator = $this->logUser();
        $receiver = $this->logUser();
        $log = $this->seedLog($creator, '2026-12-01');
        $log->update(['handoff_done' => true, 'status' => 'done']);

        $todo = Todo::create([
            'type' => TodoType::HANDOVER,
            'title' => '交接', 'content' => '交接',
            'status' => TodoStatus::COMPLETED,
            'completed_at' => now(),
            'source_type' => DutyLog::class, 'source_id' => $log->id,
            'created_by' => $creator->id,
        ]);
        TodoAssignee::create([
            'todo_id' => $todo->id, 'user_id' => $receiver->id,
            'completed_at' => now(), // 真实 complete 接口会写这个字段，作为「谁完成谁可见」判据
        ]);

        // 完成当天：仍能看到
        $this->actingAs($receiver)->getJson('/api/duty-logs?view=dashboard')
            ->assertOk()->assertJsonPath('data.total', 1);

        // 次日：completed_at 不再是今天 → 从值班日志消失
        Carbon::setTestNow('2026-12-03 10:00:00');
        $this->actingAs($receiver)->getJson('/api/duty-logs?view=dashboard')
            ->assertOk()->assertJsonPath('data.total', 0);

        // creator 作为创建人，在值班记录页始终能查到
        $this->actingAs($creator)->getJson('/api/duty-logs?view=record')
            ->assertOk()->assertJsonPath('data.total', 1);
        // receiver 今天完成了交接，也能在值班记录页查到（谁完成谁可见）
        $this->actingAs($receiver)->getJson('/api/duty-logs?view=record')
            ->assertOk()->assertJsonPath('data.total', 1);
    }

    public function test_record_view_scope_matrix(): void
    {
        $staff = $this->grantMenus(User::factory()->create(['username' => '员工甲']), 'dutyrecord');
        $supervisor = $this->grantMenus(User::factory()->supervisor()->create(['username' => '主管甲']), 'dutyrecord');
        $admin = $this->adminUser();
        $other = User::factory()->create();

        $this->seedLog($staff, '2026-12-01');
        $this->seedLog($other, '2026-12-01');
        $this->seedLog($other, '2026-12-02');

        $this->actingAs($staff)->getJson('/api/duty-logs?view=record')
            ->assertOk()->assertJsonPath('data.total', 1);

        $this->actingAs($supervisor)->getJson('/api/duty-logs?view=record')
            ->assertOk()->assertJsonPath('data.total', 3);

        $this->actingAs($admin)->getJson('/api/duty-logs?view=record')
            ->assertOk()->assertJsonPath('data.total', 3);
    }

    /** 值班记录页「谁完成谁可见」：张三→李四→王五接力，只有最终完成的王五能查到 */
    public function test_record_view_completed_handover_visible_only_to_finisher(): void
    {
        $zhangsan = $this->logUser();       // 创建人 + 首次交接发起人
        $lisi = $this->logUser();           // 第一棒接收人，未完成就转交
        $wangwu = $this->logUser();         // 第二棒接收人，最终完成

        // 张三 12-01 09:00 交接（早班侧→当天晚班）：李四排 12-01 晚班接收
        Carbon::setTestNow('2026-12-01 09:00:00');
        $log = $this->seedLog($zhangsan, '2026-12-01');
        $this->shiftOn($lisi, '2026-12-01', '晚班');
        $this->actingAs($zhangsan)->postJson("/api/duty-logs/{$log->id}/handover")
            ->assertOk()->assertJsonPath('code', 0);

        // 李四 12-02 09:00 接力（早班侧→当天晚班）：王五排 12-02 晚班接收
        Carbon::setTestNow('2026-12-02 09:00:00');
        $this->shiftOn($lisi, '2026-12-02', '早班'); // 李四当天班次显式定方向
        $this->shiftOn($wangwu, '2026-12-02', '晚班');
        $this->actingAs($lisi)->postJson("/api/duty-logs/{$log->id}/continue-handover")
            ->assertOk()->assertJsonPath('code', 0);

        // 王五 12-02 点完成 → TodoAssignee.completed_at 只落在王五身上
        $currentTodo = Todo::where('type', TodoType::HANDOVER->value)
            ->where('source_id', $log->id)->where('status', TodoStatus::PENDING->value)->firstOrFail();
        $this->actingAs($wangwu)->postJson("/api/todos/{$currentTodo->id}/complete")
            ->assertOk()->assertJsonPath('code', 0);

        // 值班记录页：张三（创建人）、王五（完成人）可见；李四（中途转交未完成）不可见
        $this->actingAs($zhangsan)->getJson('/api/duty-logs?view=record')
            ->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.list.0.id', $log->id);
        $this->actingAs($wangwu)->getJson('/api/duty-logs?view=record')
            ->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.list.0.id', $log->id);
        $this->actingAs($lisi)->getJson('/api/duty-logs?view=record')
            ->assertOk()->assertJsonPath('data.total', 0);

        // 详情同样：王五可看，李四不可越权
        $this->actingAs($wangwu)->getJson("/api/duty-logs/{$log->id}/detail")
            ->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($lisi)->getJson("/api/duty-logs/{$log->id}/detail")
            ->assertOk()->assertJsonPath('code', 1002);
    }

    public function test_detail_respects_staff_record_scope(): void
    {
        $staff = $this->grantMenus(User::factory()->create(), 'dutyrecord');
        $other = $this->logUser();

        $oldOther = $this->seedLog($other, '2026-11-01');
        $own = $this->seedLog($staff, '2026-11-01');
        $todayOther = $this->seedLog($other, '2026-12-02');

        // 他人历史日志：工作人员不可越权查看
        $this->actingAs($staff)->getJson("/api/duty-logs/{$oldOther->id}/detail")
            ->assertOk()->assertJsonPath('code', 1002);

        // 自己的历史日志：可看
        $this->actingAs($staff)->getJson("/api/duty-logs/{$own->id}/detail")
            ->assertOk()->assertJsonPath('code', 0);

        // 今日他人日志：值班日志操作台可见 → 详情也放开
        $this->actingAs($staff)->getJson("/api/duty-logs/{$todayOther->id}/detail")
            ->assertOk()->assertJsonPath('code', 0);
    }

    // ---------- 交接逻辑 ----------

    public function test_handover_permission_matrix(): void
    {
        $creator = $this->logUser();
        $dutyPerson = $this->logUser();
        $outsider = $this->logUser();
        $admin = $this->adminUser();

        $this->dutyOn($dutyPerson, '2026-12-02');

        // 无关人员不可交接
        $outsiderLog = $this->seedLog($outsider, '2026-12-02');
        $this->actingAs($creator)->postJson("/api/duty-logs/{$outsiderLog->id}/handover")
            ->assertOk()->assertJsonPath('code', 1002);

        // 创建人可交接
        $log = $this->seedLog($creator, '2026-12-02');
        $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover")
            ->assertOk()->assertJsonPath('code', 0);

        // 重复交接被拒
        $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover")
            ->assertOk()->assertJsonPath('code', 3002);

        // 当班人（当日有排班）可交接
        $dutyLog = $this->seedLog($creator, '2026-12-02');
        $this->actingAs($dutyPerson)->postJson("/api/duty-logs/{$dutyLog->id}/handover")
            ->assertOk()->assertJsonPath('code', 0);

        // 管理员可交接
        $adminLog = $this->seedLog($creator, '2026-12-02');
        $this->actingAs($admin)->postJson("/api/duty-logs/{$adminLog->id}/handover")
            ->assertOk()->assertJsonPath('code', 0);

        // 已完成不可交接
        $doneLog = DutyLog::create([
            'log_date' => '2026-12-02',
            'category' => 'service',
            'creator_id' => $creator->id,
            'status' => 'done',
            'detail' => ['project' => '电梯', 'progress' => '完成', 'publish' => true, 'done' => true],
        ]);
        $this->actingAs($creator)->postJson("/api/duty-logs/{$doneLog->id}/handover")
            ->assertOk()->assertJsonPath('code', 3002);
    }

    public function test_continue_handover_only_by_receiver_and_timeline_is_complete(): void
    {
        $creator = $this->logUser();
        $receiver = $this->logUser();
        $nextReceiver = $this->logUser();
        $this->shiftOn($receiver, '2026-12-02', '晚班'); // 交接时刻 12-02 10:00 判早班 → 当天晚班接收

        $log = $this->seedLog($creator, '2026-12-02');
        $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover")
            ->assertOk()->assertJsonPath('code', 0);

        // 非接收人不能接力
        $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/continue-handover")
            ->assertOk()->assertJsonPath('code', 1002);

        // 接收人接力：12-03 09:00 早班侧 → 当天晚班
        Carbon::setTestNow('2026-12-03 09:00:00');
        $this->shiftOn($nextReceiver, '2026-12-03', '晚班');
        $this->actingAs($receiver)->postJson("/api/duty-logs/{$log->id}/continue-handover")
            ->assertOk()->assertJsonPath('code', 0);

        // 旧待办软删、新待办派给下一班
        $this->assertSame(1, Todo::where('type', TodoType::HANDOVER->value)
            ->where('source_id', $log->id)->where('status', TodoStatus::PENDING->value)->count());
        $currentTodo = Todo::where('type', TodoType::HANDOVER->value)
            ->where('source_id', $log->id)->where('status', TodoStatus::PENDING->value)->firstOrFail();
        $this->assertSame([$nextReceiver->id], TodoAssignee::where('todo_id', $currentTodo->id)->pluck('user_id')->all());

        // 详情时间线：两次交接，链路接收人完整
        $detail = $this->actingAs($nextReceiver)->getJson("/api/duty-logs/{$log->id}/detail");
        $detail->assertOk()->assertJsonPath('code', 0);
        $this->assertSame(2, $detail->json('data.handover_count'));
        $this->assertCount(2, $detail->json('data.timeline'));
        $this->assertSame($receiver->username, $detail->json('data.timeline.0.to'));
        $this->assertSame('已转交', $detail->json('data.timeline.0.phase'));
        $this->assertSame($nextReceiver->username, $detail->json('data.timeline.1.to'));
        $this->assertSame('待处理', $detail->json('data.timeline.1.phase'));
        $this->assertTrue($detail->json('data.can_continue'));
        $this->assertTrue($detail->json('data.can_complete'));
    }

    public function test_complete_todo_marks_log_done(): void
    {
        $creator = $this->logUser();
        $receiver = $this->logUser();
        $outsider = $this->logUser();
        $this->shiftOn($receiver, '2026-12-02', '晚班'); // 交接时刻 12-02 10:00 判早班 → 当天晚班接收

        $log = $this->seedLog($creator, '2026-12-02');
        $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover")
            ->assertOk()->assertJsonPath('code', 0);

        $todo = Todo::where('type', TodoType::HANDOVER->value)->where('source_id', $log->id)->firstOrFail();

        // 无关人员不能完成
        $this->actingAs($outsider)->postJson("/api/todos/{$todo->id}/complete")
            ->assertOk()->assertJsonPath('code', 1002);

        // 接收人完成 → 日志置已完成
        $this->actingAs($receiver)->postJson("/api/todos/{$todo->id}/complete")
            ->assertOk()->assertJsonPath('code', 0);

        $log->refresh();
        $this->assertSame('done', $log->status);
        $this->assertTrue((bool) $log->handoff_done);

        // 交接待办出现在接收人的工作台，带日志定位链接
        $feed = $this->actingAs($receiver)->getJson('/api/todos');
        $feed->assertOk();
        $row = collect($feed->json('data.list'))->firstWhere('id', $todo->id);
        $this->assertNotNull($row);
        $this->assertSame("/dutylog?focus={$log->id}", $row['link']);
    }

    public function test_overdue_reminder_after_five_days_is_idempotent(): void
    {
        $admin = $this->adminUser();
        $creator = $this->logUser();

        // 刚交接 4 天：不提醒
        $recent = $this->seedLog($creator, '2026-11-28');
        $recent->update(['handoff_done' => true]);
        Todo::create([
            'type' => TodoType::HANDOVER,
            'title' => '近期交接',
            'status' => TodoStatus::PENDING,
            'source_type' => DutyLog::class,
            'source_id' => $recent->id,
            'first_handover_at' => now()->subDays(4),
        ]);

        $this->actingAs($admin)->getJson('/api/todos')->assertOk();
        $this->assertSame(0, Todo::where('type', TodoType::HANDOVER_OVERDUE->value)->count());

        // 满 6 天：生成提醒
        $old = $this->seedLog($creator, '2026-11-20');
        $old->update(['handoff_done' => true]);
        Todo::create([
            'type' => TodoType::HANDOVER,
            'title' => '超期交接',
            'status' => TodoStatus::PENDING,
            'source_type' => DutyLog::class,
            'source_id' => $old->id,
            'first_handover_at' => now()->subDays(6),
        ]);

        $this->actingAs($admin)->getJson('/api/todos')->assertOk();
        $this->assertSame(1, Todo::where('type', TodoType::HANDOVER_OVERDUE->value)->count());

        // 再次拉取：幂等，不重复提醒
        $this->actingAs($admin)->getJson('/api/todos')->assertOk();
        $this->assertSame(1, Todo::where('type', TodoType::HANDOVER_OVERDUE->value)->count());

        // 提醒待办指派给管理员
        $reminder = Todo::where('type', TodoType::HANDOVER_OVERDUE->value)->firstOrFail();
        $this->assertTrue(TodoAssignee::where('todo_id', $reminder->id)->where('user_id', $admin->id)->exists());
    }

    public function test_fallback_prefers_permitted_supervisors_and_admins(): void
    {
        $creator = $this->logUser();
        $permittedSupervisor = $this->grantMenus(User::factory()->supervisor()->create(), 'dutylog');
        $permittedAdmin = User::factory()->admin()->create();
        $this->grantMenus($permittedAdmin, 'dutylog');
        $plainAdmin = User::factory()->admin()->create(); // 无 dutylog 权限

        $log = $this->seedLog($creator, '2026-12-02');
        $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover")
            ->assertOk()->assertJsonPath('code', 0);

        $todo = Todo::where('type', TodoType::HANDOVER->value)->where('source_id', $log->id)->firstOrFail();
        $assigneeIds = TodoAssignee::where('todo_id', $todo->id)->pluck('user_id')->sort()->values()->all();

        $this->assertContains($permittedSupervisor->id, $assigneeIds);
        $this->assertContains($permittedAdmin->id, $assigneeIds);
        $this->assertNotContains($plainAdmin->id, $assigneeIds);
    }

    public function test_fallback_finally_goes_to_all_admins(): void
    {
        $creator = $this->logUser(); // 工作人员有 dutylog，但不是管理者
        $plainSupervisor = User::factory()->supervisor()->create();
        $adminA = User::factory()->admin()->create();
        $adminB = User::factory()->admin()->create();

        $log = $this->seedLog($creator, '2026-12-02');
        $this->actingAs($creator)->postJson("/api/duty-logs/{$log->id}/handover")
            ->assertOk()->assertJsonPath('code', 0);

        $todo = Todo::where('type', TodoType::HANDOVER->value)->where('source_id', $log->id)->firstOrFail();
        $assigneeIds = TodoAssignee::where('todo_id', $todo->id)->pluck('user_id')->sort()->values()->all();

        $this->assertSame([$adminA->id, $adminB->id], $assigneeIds);
        $this->assertNotContains($plainSupervisor->id, $assigneeIds);
    }

    public function test_both_log_lists_sort_by_created_at_desc_and_expose_log_date(): void
    {
        $user = $this->logUser(['dutylog', 'dutyrecord']);

        // 三条今天：故意让提交时间与写入顺序一致但与 id 顺序相反
        $a = $this->seedLog($user, '2026-12-02');
        $b = $this->seedLog($user, '2026-12-02');
        $c = $this->seedLog($user, '2026-12-02');
        // 一条历史日期但最新提交：若仍按 log_date 排，它会掉到最后
        $d = $this->seedLog($user, '2026-11-25');

        DutyLog::where('id', $a->id)->update(['created_at' => '2026-12-02 08:00:00']);
        DutyLog::where('id', $b->id)->update(['created_at' => '2026-12-02 09:00:00']);
        DutyLog::where('id', $c->id)->update(['created_at' => '2026-12-02 10:00:00']);
        DutyLog::where('id', $d->id)->update(['created_at' => '2026-12-02 11:00:00']);

        // 值班日志操作台：只看今天 + 交接给我的，按创建时间倒序 c → b → a
        $dash = $this->actingAs($user)->getJson('/api/duty-logs?view=dashboard')
            ->assertOk()->assertJsonPath('code', 0);
        $this->assertSame([$c->id, $b->id, $a->id], array_column($dash->json('data.list'), 'id'));
        $this->assertSame('2026-12-02', $dash->json('data.list.0.log_date'));
        $this->assertSame('2026-12-02 10:00:00', $dash->json('data.list.0.created_at'));

        // 值班记录查询台：含历史日期，仍按创建时间倒序 d → c → b → a
        $record = $this->actingAs($user)->getJson('/api/duty-logs?view=record')
            ->assertOk()->assertJsonPath('code', 0);
        $this->assertSame([$d->id, $c->id, $b->id, $a->id], array_column($record->json('data.list'), 'id'));
        $this->assertSame('2026-11-25', $record->json('data.list.0.log_date'));
        $this->assertSame('2026-12-02 11:00:00', $record->json('data.list.0.created_at'));
    }
}
