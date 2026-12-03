<?php

namespace App\Http\Controllers\Api;

use App\Enums\Identity;
use App\Enums\TodoStatus;
use App\Enums\TodoType;
use App\Http\Controllers\Controller;
use App\Models\DutyLog;
use App\Models\Schedule;
use App\Models\Todo;
use App\Models\TodoAssignee;
use App\Models\User;
use App\Services\HandoverService;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * 值班日志（需求 2-2：扁平单表结构，一条记录 = 日期 + 分类 + 分类字段详情 + 创建人 + 状态）
 * 分类：reception 前台接待（原电话接听 + 咨询接待合并）/ exception 异常情况 / service 服务保障
 */
class DutyLogController extends Controller
{
    use ApiResponse;

    /** 分类元数据：标签 + 字段定义（label / 是否必填 / 类型） */
    private const CATEGORIES = [
        'reception' => [
            'label' => '前台接待',
            'fields' => [
                'visitor' => ['label' => '来访人/单位', 'required' => true],
                'contact' => ['label' => '联系方式', 'required' => false],
                'consult_type' => [
                    'label' => '咨询类型', 'required' => true, 'type' => 'radio',
                    'options' => ['电话接听', '线上咨询', '线下来访'],
                ],
                'matter_type' => [
                    'label' => '事项类型', 'required' => true, 'type' => 'radio',
                    'options' => ['咨询类', '投诉类'],
                ],
                'matter' => ['label' => '事项内容', 'required' => true, 'type' => 'textarea'],
                'need_transfer' => ['label' => '是否需要移交其他部门', 'required' => true, 'type' => 'bool'],
                'done' => ['label' => '是否完成', 'required' => true, 'type' => 'bool'],
                'transfer_to_user_id' => ['label' => '移交部门/联系人', 'required' => false, 'type' => 'user'],
            ],
        ],
        'exception' => [
            'label' => '异常情况',
            'fields' => [
                'event_desc' => ['label' => '事件描述', 'required' => true, 'type' => 'textarea'],
                'images' => ['label' => '图片', 'required' => false, 'type' => 'images'],
                'report' => ['label' => '是否上报', 'required' => true, 'type' => 'bool'],
                'process' => ['label' => '处置情况', 'required' => true],
            ],
        ],
        'service' => [
            'label' => '服务保障',
            'fields' => [
                'project' => ['label' => '保障项目', 'required' => true],
                'progress' => ['label' => '进度情况', 'required' => true],
                'publish' => ['label' => '提示信息发布', 'required' => true, 'type' => 'publish'],
                'done' => ['label' => '是否完成', 'required' => true, 'type' => 'bool'],
            ],
        ],
    ];

    public function index(Request $request)
    {
        $user = $request->user();
        $view = $request->input('view', 'record'); // dashboard=值班日志操作台；record=值班记录查询台

        // 数据范围（两页分离）
        // - 值班日志 dashboard：操作台，有菜单权限即可看全部，列表 = 今日创建 + 交接给我的
        // - 值班记录 record：查询台，工作人员只看自己；管理员/主管看全部
        $query = DutyLog::with('creator');
        $incomingIds = [];
        $pendingIds = [];
        if ($view === 'dashboard') {
            $today = now()->toDateString();
            $incomingIds = $this->incomingLogIds($user); // 交接/移交给我且未完成待办的日志 id
            // 主管/管理员：可监管所有仍在流转的交接（不限接收人）；工作人员只看派给自己的
            if ($user && $user->identity !== Identity::Staff) {
                $pendingIds = $this->pendingHandoverLogIds();
            }
            $scopeIds = array_values(array_unique(array_merge($incomingIds, $pendingIds)));
            $query->where(function ($q) use ($today, $scopeIds) {
                // whereDate：MySQL 与 SQLite 下都能正确匹配日期列（date 在 SQLite 中存为 datetime）
                $q->whereDate('log_date', $today);
                if ($scopeIds) {
                    $q->orWhereIn('id', $scopeIds);
                }
            });
        } elseif ($user && $user->identity === Identity::Staff) {
            $query->where('creator_id', $user->id);
        }

        // 日期筛选（原型为单日期；同时兼容日期范围）
        if ($request->filled('date')) {
            $query->where('log_date', $request->input('date'));
        } elseif ($request->filled('start_date') && $request->filled('end_date')) {
            $query->whereBetween('log_date', [$request->input('start_date'), $request->input('end_date')]);
        }

        if ($request->filled('category') && isset(self::CATEGORIES[$request->input('category')])) {
            $query->where('category', $request->input('category'));
        }

        // 创建人筛选（值班记录页）
        if ($request->filled('creator_id')) {
            $query->where('creator_id', (int) $request->input('creator_id'));
        }

        // 提交时间倒序（同一时刻按 id 兜底），值班日志与值班记录统一口径
        $paginator = $query->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate((int) $request->input('pageSize', 10));

        $logs = $paginator->getCollection();
        $this->decorateLogs($logs, $user, $incomingIds, $view === 'dashboard', $pendingIds);

        return $this->page($paginator);
    }

    /**
     * 取「交接/移交给我且待办仍未完成」的日志 id（值班日志操作台的"交接过来的"）。
     * 含两类：HANDOVER（次日值班接力）与 CONSULT_TRANSFER（前台接待移交）。
     */
    private function incomingLogIds(User $user): array
    {
        $todoIds = TodoAssignee::where('user_id', $user->id)->pluck('todo_id');
        if ($todoIds->isEmpty()) {
            return [];
        }

        return Todo::whereIn('id', $todoIds)
            ->where('status', TodoStatus::PENDING)
            ->whereIn('type', [TodoType::HANDOVER, TodoType::CONSULT_TRANSFER])
            ->where('source_type', DutyLog::class)
            ->pluck('source_id')
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * 所有「未完成的交接/移交待办」对应的日志 id（不限接收人）。
     * 供主管/管理员在值班日志操作台监管全部仍在流转的交接。
     */
    private function pendingHandoverLogIds(): array
    {
        return Todo::where('status', TodoStatus::PENDING)
            ->whereIn('type', [TodoType::HANDOVER, TodoType::CONSULT_TRANSFER])
            ->where('source_type', DutyLog::class)
            ->pluck('source_id')
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * 我是当前接收人、且仍未完成的交接待办对应日志 id（仅 HANDOVER，可「继续交接」）。
     * 与 detailData 的 current_todo 判定口径一致。
     */
    private function continuableLogIds(User $user): array
    {
        $todoIds = TodoAssignee::where('user_id', $user->id)->pluck('todo_id');
        if ($todoIds->isEmpty()) {
            return [];
        }

        return Todo::whereIn('id', $todoIds)
            ->where('type', TodoType::HANDOVER)
            ->where('status', TodoStatus::PENDING)
            ->where('source_type', DutyLog::class)
            ->pluck('source_id')
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /** 批量给日志补上展示字段（交接接收人、当班人、来源标签等），避免 N+1 */
    private function decorateLogs($logs, ?User $user, array $incomingIds = [], bool $dashboard = false, array $pendingIds = []): void
    {
        $targets = $this->handoverTargetsMap($logs->pluck('id'));
        $dutyUsers = $this->dutyUsersMap($logs);
        $userIds = $logs->map(fn ($log) => $log->detail['transfer_to_user_id'] ?? null)->filter()->unique()->all();
        $userNames = $userIds ? User::whereIn('id', $userIds)->pluck('username', 'id')->all() : [];
        $incoming = array_flip($incomingIds);
        $pending = array_flip($pendingIds);
        $continuable = $user ? array_flip($this->continuableLogIds($user)) : [];
        $today = now()->toDateString();

        $logs->transform(function ($log) use ($targets, $dutyUsers, $userNames, $incoming, $pending, $continuable, $dashboard, $today) {
            $row = $this->toRow(
                $log,
                $targets[$log->id] ?? '',
                $dutyUsers[$log->id] ?? [],
                $userNames
            );

            // 「继续交接」：当前用户是该日志未完成交接待办的接收人（列表此前漏返回，导致接收人点不动）
            $row['can_continue'] = isset($continuable[$log->id])
                && $log->handoff_done
                && $log->status !== 'done';

            // 来源标签：交接给我 > 今日 > 交接中（他人在办，仅主管管理员可见） > 记录
            $isIncoming = isset($incoming[$log->id]);
            $isPending = isset($pending[$log->id]);
            $isToday = $log->log_date->toDateString() === $today;
            if ($isIncoming) {
                $row['source'] = 'incoming';
                $row['source_label'] = '交接过来';
            } elseif ($dashboard && $isToday) {
                $row['source'] = 'today';
                $row['source_label'] = '今日';
            } elseif ($dashboard && $isPending) {
                $row['source'] = 'pending';
                $row['source_label'] = '交接中';
            } elseif ($dashboard) {
                $row['source'] = 'today';
                $row['source_label'] = '今日';
            } else {
                $row['source'] = 'record';
                $row['source_label'] = '记录';
            }

            return $row;
        });
    }

    public function store(Request $request)
    {
        [$data, $detail] = $this->validateLog($request);

        $creatorId = $data['creator_id'] ?? $request->user()->id;
        if (! $request->user()->isAdmin() && $creatorId != $request->user()->id) {
            return $this->fail(1002, '无权以他人名义记录日志');
        }

        $log = DB::transaction(function () use ($data, $detail, $creatorId) {
            $log = DutyLog::create([
                'log_date' => $data['log_date'],
                'category' => $data['category'],
                'detail' => $detail,
                'creator_id' => $creatorId,
                'status' => $data['status'],
            ]);
            $this->syncReceptionTodo($log, $detail, $creatorId);

            return $log;
        });

        return $this->ok($this->toRow($log->load('creator')), '新增成功');
    }

    public function update(Request $request, DutyLog $dutyLog)
    {
        [$data, $detail] = $this->validateLog($request);

        if (! $request->user()->isAdmin() && $dutyLog->creator_id != $request->user()->id) {
            return $this->fail(1002, '无权修改他人日志');
        }

        DB::transaction(function () use ($dutyLog, $data, $detail) {
            $dutyLog->update([
                'log_date' => $data['log_date'],
                'category' => $data['category'],
                'detail' => $detail,
                'status' => $data['status'],
            ]);
            $this->syncReceptionTodo($dutyLog, $detail, $dutyLog->creator_id);
        });

        return $this->ok($this->toRow($dutyLog->load('creator')), '更新成功');
    }

    public function destroy(Request $request, DutyLog $dutyLog)
    {
        if (! $request->user()->isAdmin() && $dutyLog->creator_id != $request->user()->id) {
            return $this->fail(1002, '无权删除他人日志');
        }

        DB::transaction(function () use ($dutyLog) {
            // 日志删除后，来源待办全部失效：移交 / 交接待办（含接力历史）/ 交接超时提醒
            $todos = Todo::withTrashed()
                ->where('source_type', DutyLog::class)
                ->where('source_id', $dutyLog->id)
                ->whereIn('type', [TodoType::CONSULT_TRANSFER, TodoType::HANDOVER, TodoType::HANDOVER_OVERDUE])
                ->get();
            foreach ($todos as $todo) {
                TodoAssignee::where('todo_id', $todo->id)->delete();
                $todo->delete();
            }
            $dutyLog->delete();
        });

        return $this->ok(null, '删除成功');
    }

    /**
     * 首次交接：未完成 + 发起人（创建人/当班人/管理员）可点。
     * 日志标记已交接 + 给次日值班人（三级兜底）生成待办。
     */
    public function handover(Request $request, DutyLog $dutyLog, HandoverService $service)
    {
        $user = $request->user();

        if ($dutyLog->status === 'done') {
            return $this->fail(3002, '该日志已完成，无需交接');
        }
        if ($dutyLog->handoff_done) {
            return $this->fail(3002, '该日志已交接，接收人可在待办中完成或继续交接');
        }
        if (! $this->canHandover($dutyLog, $user)) {
            return $this->fail(1002, '只有日志创建人、当日当班人或管理员可以交接');
        }

        $notice = DB::transaction(function () use ($dutyLog, $user, $service) {
            $now = now();
            $dutyLog->update(['handoff_done' => true, 'handed_over_at' => $now]);

            // 交接基准日由 HandoverService 统一判定：
            // - 值班人本人填写 → 顺延下一班（不派给同班其他人）
            // - 22:00–24:00 提交：下一班 = 次日值班人
            // - 00:00–08:00 提交（已跨天，仍在昨晚班内）：下一班 = 今日值班人
            // - 非值班人代填 → 派该班当班人员；补填历史日志 → 按今天在岗的人派
            [$receivers, $sourceLabel] = $service->resolveFirstReceivers($dutyLog, $user, $now);
            $service->createHandoverTodo($dutyLog, $receivers, $now, $user, $sourceLabel);

            return $this->handoverNotice($receivers, $sourceLabel);
        });

        return $this->ok($this->detailData($dutyLog->load('creator'), $user), $notice);
    }

    /**
     * 继续交接（接力制核心）：当前接收人把未完成的交接转给下一班。
     * 关键：旧待办必须「软删」而非标完成——否则触发 Todo::booted 回调误把日志置 done。
     * first_handover_at 继承首次值，超时不重新计时。
     */
    public function continueHandover(Request $request, DutyLog $dutyLog, HandoverService $service)
    {
        $user = $request->user();

        if ($dutyLog->status === 'done') {
            return $this->fail(3002, '该日志已完成，无需继续交接');
        }
        if (! $dutyLog->handoff_done) {
            return $this->fail(3002, '该日志尚未交接，请先发起交接');
        }

        // 只有当前未完成交接待办的接收人可以接力
        $currentTodo = $this->currentHandoverTodo($dutyLog, $user);
        if (! $currentTodo) {
            return $this->fail(1002, '只有当前交接的接收人可以继续交接');
        }

        $notice = DB::transaction(function () use ($dutyLog, $user, $service, $currentTodo) {
            $firstAt = $service->firstHandoverAt($dutyLog) ?: now();

            // 软删旧待办（不更新 status → 不触发完成回调）。
            // 指派人记录保留：详情弹窗的交接链路要回显「第一次交接给谁」。
            $currentTodo->delete();

            // 接力与首次交接同一套逻辑：值班人顺延自己的下一班（不转同班同事），
            // 兜底接手的主管/管理员转今日在岗值班人；仍无人走三级兜底。继承首次交接时间
            $now = now();
            [$receivers, $sourceLabel] = $service->resolveContinueReceivers($user, $now);
            $service->createHandoverTodo($dutyLog, $receivers, $firstAt, $user, $sourceLabel);
            $dutyLog->update(['handed_over_at' => $now]);

            return $this->handoverNotice($receivers, $sourceLabel);
        });

        return $this->ok($this->detailData($dutyLog->load('creator'), $user), $notice);
    }

    /** 当前用户作为接收人、且仍未完成的交接待办 */
    private function currentHandoverTodo(DutyLog $dutyLog, User $user): ?Todo
    {
        $todoIds = TodoAssignee::where('user_id', $user->id)->pluck('todo_id');
        if ($todoIds->isEmpty()) {
            return null;
        }

        return Todo::whereIn('id', $todoIds)
            ->where('type', TodoType::HANDOVER)
            ->where('source_type', DutyLog::class)
            ->where('source_id', $dutyLog->id)
            ->where('status', TodoStatus::PENDING)
            ->orderByDesc('id')
            ->first();
    }

    /** 交接成功提示文案 */
    private function handoverNotice($receivers, string $sourceLabel): string
    {
        $notified = $receivers->pluck('username')->filter()->implode('、');

        return sprintf('交接完成，已通知%s。派单依据：%s', $notified ?: '无', $sourceLabel ?: '—');
    }

    /**
     * 前台接待「需要移交其他部门」→ 给选定人员派发首页待办。
     * 幂等：编辑改内容/换人则更新原待办并重设接收人；取消移交则删除未完成待办。
     */
    private function syncReceptionTodo(DutyLog $log, array $detail, int $creatorId): void
    {
        $todo = Todo::where('type', TodoType::CONSULT_TRANSFER)
            ->where('source_type', DutyLog::class)
            ->where('source_id', $log->id)
            ->where('status', TodoStatus::PENDING)
            ->first();

        $assigneeId = $log->category === 'reception' && ! empty($detail['need_transfer'])
            ? (int) ($detail['transfer_to_user_id'] ?? 0)
            : 0;

        if (! $assigneeId) {
            $todo?->delete();

            return;
        }

        $title = sprintf(
            '咨询移交：%s %s（%s）',
            $log->log_date->format('Y-m-d'),
            $detail['consult_type'] ?? '—',
            $detail['visitor'] ?? '—'
        );
        $content = sprintf(
            '来访人/单位：%s%s咨询类型：%s%s事项内容：%s%s事项类型：%s%s联系方式：%s%s移交人：%s%s请查阅处理后在待办中点「完成」。',
            $detail['visitor'] ?? '—',
            PHP_EOL,
            $detail['consult_type'] ?? '—',
            PHP_EOL,
            $detail['matter'] ?? '—',
            PHP_EOL,
            $detail['matter_type'] ?? '—',
            PHP_EOL,
            ($detail['contact'] ?? null) ?: '—',
            PHP_EOL,
            $log->creator?->username ?? '—',
            PHP_EOL
        );

        if (! $todo) {
            $todo = Todo::create([
                'type' => TodoType::CONSULT_TRANSFER,
                'title' => $title,
                'content' => $content,
                'status' => TodoStatus::PENDING,
                'source_type' => DutyLog::class,
                'source_id' => $log->id,
                'created_by' => $creatorId,
            ]);
        } else {
            $todo->update(['title' => $title, 'content' => $content]);
        }

        TodoAssignee::where('todo_id', $todo->id)->delete();
        TodoAssignee::create(['todo_id' => $todo->id, 'user_id' => $assigneeId]);
    }

    /**
     * 图片上传（异常情况分类，jpg/png，单张 ≤ 5MB，最多 9 张由前端 limit + 校验保证）
     */
    public function upload(Request $request)
    {
        $request->validate([
            'file' => ['required', 'image', 'mimes:jpg,jpeg,png', 'max:5120'],
        ], [
            'file.required' => '请选择要上传的图片',
            'file.image' => '只能上传图片文件',
            'file.mimes' => '仅支持 jpg / png 格式',
            'file.max' => '单张图片不能超过 5MB',
        ]);

        $path = $request->file('file')->store('dutylog', 'local');
        $name = basename($path);

        return $this->ok(['name' => $name, 'url' => "/api/duty-logs/image?name={$name}"], '上传成功');
    }

    /**
     * 图片读取（?name=xxx.png；仅允许 dutylog 目录下合法文件名，防路径穿越）
     * 注意：路由刻意不带 .png 后缀——php -S 内置服务器对带扩展名路径不转发 Laravel
     */
    public function file(Request $request)
    {
        $name = (string) $request->input('name', '');
        if (! preg_match('/^[A-Za-z0-9_\-]{10,80}\.(jpg|jpeg|png)$/', $name)) {
            abort(404);
        }

        $disk = Storage::disk('local');
        if (! $disk->exists("dutylog/{$name}")) {
            abort(404);
        }

        return response()->file($disk->path("dutylog/{$name}"), ['Cache-Control' => 'private, max-age=86400']);
    }

    /**
     * 分类字段元数据（前端渲染表单面板用）
     */
    public function schema()
    {
        return $this->ok(self::CATEGORIES);
    }

    /**
     * 创建人下拉（值班记录页筛选用）。
     * 返回实际有日志的创建人（含超管），不用公共人员字典——超管被 withoutBuiltin 排除，
     * 但系统允许以当前登录人身份记日志，若用公共字典会搜不到超管录入的日志。
     */
    /**
     * 创建人下拉：列出全部人员（含内置超管），超管置顶、其余按工号排序。
     * 公共人员字典 /api/users/options 按设计排除超管，但日志创建人允许记成超管，
     * 且筛选需要「提前按人查」，因此这里单独提供完整口径。
     */
    public function creators()
    {
        $users = User::query()
            ->orderByRaw('CASE WHEN employee_no = ? THEN 0 ELSE 1 END', [User::BUILTIN_EMPLOYEE_NO])
            ->orderBy('employee_no')
            ->get(['id', 'username']);

        return $this->ok($users->map(fn ($u) => ['id' => $u->id, 'username' => $u->username])->values());
    }

    /**
     * 日志详情：完整信息 + 交接链路时间线 + 当前可执行动作。
     * 供值班日志/值班记录的详情弹窗使用。
     */
    public function detail(Request $request, DutyLog $dutyLog, HandoverService $service)
    {
        $user = $request->user();

        // 数据范围与列表保持一致：工作人员只能看自己的 / 今日的 / 交接给自己的历史日志，
        // 避免绕过列表按 id 直接读取他人历史日志。
        if ($user
            && $user->identity === Identity::Staff
            && (int) $dutyLog->creator_id !== (int) $user->id
            && $dutyLog->log_date->toDateString() !== now()->toDateString()
            && ! in_array($dutyLog->id, $this->incomingLogIds($user), true)) {
            return $this->fail(1002, '无权查看他人历史日志');
        }

        return $this->ok($this->detailData($dutyLog->load('creator'), $user, $service));
    }

    /** 组装详情数据（完整字段 + 交接时间线 + 动作权限） */
    private function detailData(DutyLog $log, ?User $user, ?HandoverService $service = null): array
    {
        $service = $service ?? app(HandoverService::class);
        $base = $this->toRow($log, $this->handoverTargets($log), null, []);
        $base['status_label'] = $log->status === 'done' ? '已完成' : ($log->handoff_done ? '已交接' : '未完成');

        // 交接链路时间线：HANDOVER 待办（含软删的历史接力），按 id 正序 = 交接顺序
        $todos = Todo::withTrashed()
            ->with('assignees.user')
            ->where('type', TodoType::HANDOVER)
            ->where('source_type', DutyLog::class)
            ->where('source_id', $log->id)
            ->orderBy('id')
            ->get();

        // 该日志所属班次的值班人，用于给早期未记录派单依据的待办补说明
        $dutyIds = Schedule::dutyUsersOn($service->dutyDateOf($log))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $timeline = $todos->map(function (Todo $t, int $i) use ($dutyIds) {
            // 派单依据写在待办正文里（历史待办没有这行则按接收人身份补一句）
            $note = preg_match('/派单依据：(.+)/u', (string) $t->content, $m) ? trim($m[1]) : '';
            if ($note === '' || $note === '—') {
                $note = $this->inferHandoverNote($t, $dutyIds);
            }

            return [
                'seq' => $i + 1,
                'at' => $t->created_at?->format('Y-m-d H:i:s'),
                'from' => $t->creator?->username ?? ($t->created_by ? (User::whereKey($t->created_by)->value('username') ?? '—') : '—'),
                'to' => $t->assignees->map(fn ($a) => $a->user?->username)->filter()->implode('、'),
                'note' => $note === '—' ? '' : $note,
                'phase' => $t->trashed() ? '已转交' : ($t->status === TodoStatus::COMPLETED ? '已完成' : '待处理'),
            ];
        })->values()->all();

        $firstAt = $service->firstHandoverAt($log);
        $overdueTodo = Todo::withTrashed()
            ->where('type', TodoType::HANDOVER_OVERDUE)
            ->where('source_type', DutyLog::class)
            ->where('source_id', $log->id)
            ->first();

        $currentTodo = $user ? $this->currentHandoverTodo($log, $user) : null;

        // 处理时限：自首次交接起 5 天，超时提醒主管与管理员（阈值全局唯一）
        $deadline = $firstAt?->copy()->addDays(HandoverService::OVERDUE_DAYS);

        return array_merge($base, [
            'timeline' => $timeline,
            'handover_count' => $todos->count(),
            'first_handover_at' => $firstAt?->format('Y-m-d H:i:s'),
            'overdue_days' => HandoverService::OVERDUE_DAYS,
            'overdue_deadline' => $deadline?->format('Y-m-d H:i'),
            'is_overdue' => $deadline ? $deadline->lt(now()) : false,
            'overdue_reminded' => (bool) $overdueTodo,
            'overdue_reminded_at' => $overdueTodo?->created_at?->format('Y-m-d H:i'),
            // 当前用户动作权限
            'can_handover' => $log->status !== 'done'
                && ! $log->handoff_done
                && $this->canHandover($log, $user),
            'can_continue' => $log->status !== 'done' && $log->handoff_done && (bool) $currentTodo,
            'can_complete' => $log->status !== 'done' && $log->handoff_done && (bool) $currentTodo,
            'current_todo_id' => $currentTodo?->id,
        ]);
    }

    /**
     * 早期交接待办正文里没有「派单依据」行时的补说明：
     * 接收人里有该班次值班人 → 当日值班人员；否则按「无值班人员」兜底描述。
     */
    private function inferHandoverNote(Todo $todo, array $dutyIds): string
    {
        $ids = $todo->assignees->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        if (! $ids) {
            return '';
        }

        if (array_intersect($ids, $dutyIds)) {
            return '当日值班人员';
        }

        $hasAdmin = $todo->assignees->contains(
            fn ($a) => $a->user?->identity === Identity::Admin
        );

        return $hasAdmin
            ? '当日无值班人员，转交系统管理员'
            : '当日无值班人员，转交值班日志主管';
    }

    private function validateLog(Request $request): array
    {
        $data = $request->validate([
            'log_date' => ['required', 'date'],
            'category' => ['required', 'in:'.implode(',', array_keys(self::CATEGORIES))],
            'status' => ['required', 'in:pending,done'],
            'creator_id' => ['nullable', 'integer', 'exists:users,id'],
        ], [
            'log_date.required' => '请选择日期',
            'category.in' => '分类无效',
            'status.in' => '状态无效',
        ]);

        // 按分类校验 detail 字段
        $rules = [];
        $messages = [];
        foreach (self::CATEGORIES[$data['category']]['fields'] as $key => $field) {
            if (($field['type'] ?? null) === 'images') {
                $rules["detail.{$key}"] = ['nullable', 'array', 'max:9'];
                $rules["detail.{$key}.*"] = ['string', 'regex:/^[A-Za-z0-9_\-]{10,80}\.(jpg|jpeg|png)$/'];
                $messages["detail.{$key}.max"] = '图片最多 9 张';

                continue;
            }
            if ($field['required']) {
                $rules["detail.{$key}"] = ['required'];
                $messages["detail.{$key}.required"] = "请填写{$field['label']}";
            } else {
                $rules["detail.{$key}"] = ['nullable'];
            }

            $type = $field['type'] ?? null;
            if ($type === 'radio' && ! empty($field['options'])) {
                $rules["detail.{$key}"][] = 'in:'.implode(',', $field['options']);
                $messages["detail.{$key}.in"] = "{$field['label']}值无效";
            } elseif ($type === 'user') {
                $rules["detail.{$key}"][] = 'integer';
                $rules["detail.{$key}"][] = 'exists:users,id';
                $messages["detail.{$key}.exists"] = "{$field['label']}对应人员不存在";
            }
        }
        $detailInput = $request->validate($rules, $messages)['detail'] ?? [];

        // 前台接待：需要移交时必须指定接收人；不需要移交时清空；是否完成与顶部状态联动（以 tab 内为准）
        if ($data['category'] === 'reception') {
            if (! empty($detailInput['need_transfer']) && empty($detailInput['transfer_to_user_id'])) {
                throw ValidationException::withMessages([
                    'detail.transfer_to_user_id' => '请选择移交部门/联系人',
                ]);
            }
            if (empty($detailInput['need_transfer'])) {
                $detailInput['transfer_to_user_id'] = null;
            }
            $data['status'] = ! empty($detailInput['done']) ? 'done' : 'pending';
        }

        // 只保留该分类定义过的字段
        $detail = [];
        foreach (self::CATEGORIES[$data['category']]['fields'] as $key => $field) {
            $detail[$key] = $detailInput[$key] ?? null;
        }

        return [$data, $detail];
    }

    /**
     * 批量取各日志「所属值班日」的当班人员，避免 N+1。
     * 注意不能用 log_date 直接查：凌晨提交的跨夜日志，日期记的是提交当天，
     * 但实际当班的是前一晚那批人，需经 HandoverService 归一到班次日。
     * 返回 [日志 id => 当班人员 id 数组]。
     */
    private function dutyUsersMap($logs): array
    {
        if ($logs->isEmpty()) {
            return [];
        }

        $service = app(HandoverService::class);
        $dutyDates = $logs->mapWithKeys(
            fn ($log) => [$log->id => $service->dutyDateOf($log)->format('Y-m-d')]
        );
        $dates = $dutyDates->unique()->values();

        $byDate = Schedule::whereDate('date', '>=', $dates->min())
            ->whereDate('date', '<=', $dates->max())
            ->get()
            ->groupBy(fn ($s) => $s->date->format('Y-m-d'))
            ->map(fn ($g) => $g->pluck('user_id')->filter()->unique()->values()->all())
            ->all();

        $map = [];
        foreach ($logs as $log) {
            $map[$log->id] = $byDate[$dutyDates[$log->id]] ?? [];
        }

        return $map;
    }

    /**
     * 谁能交接这条日志：创建人 / 管理员 / 该日志日期的当班人员（代班场景）
     * 交接接收人不在其中——他只能「完成」，不能再往下转
     */
    private function canHandover(DutyLog $log, ?User $user, ?array $dutyUserIds = null): bool
    {
        if (! $user) {
            return false;
        }

        if ($user->isAdmin() || $log->creator_id === $user->id) {
            return true;
        }

        if ($dutyUserIds === null) {
            // 按「所属值班日」查：凌晨提交的跨夜日志，当班人是前一晚那批人
            $dutyDate = app(HandoverService::class)->dutyDateOf($log)->format('Y-m-d');

            return Schedule::whereDate('date', $dutyDate)
                ->where('user_id', $user->id)
                ->exists();
        }

        return in_array($user->id, $dutyUserIds, true);
    }

    /** 批量取各日志最近一次交接的接收人，避免列表 N+1 */
    private function handoverTargetsMap($ids): array
    {
        if ($ids->isEmpty()) {
            return [];
        }

        $todos = Todo::with('assignees.user')
            ->where('type', TodoType::HANDOVER)
            ->where('source_type', DutyLog::class)
            ->whereIn('source_id', $ids->all())
            ->where('status', TodoStatus::PENDING)
            ->orderBy('id')
            ->get()
            ->keyBy('source_id'); // 接力后同 id 多条，取最后一条（最新的未完成待办）

        $map = [];
        foreach ($ids as $id) {
            $map[$id] = $this->targetsOf($todos->get($id));
        }

        return $map;
    }

    /** 单条日志的交接接收人姓名串 */
    private function handoverTargets(DutyLog $log): string
    {
        $todo = Todo::with('assignees.user')
            ->where('type', TodoType::HANDOVER)
            ->where('source_type', DutyLog::class)
            ->where('source_id', $log->id)
            ->where('status', TodoStatus::PENDING)
            ->orderByDesc('id')
            ->first();

        return $this->targetsOf($todo);
    }

    private function targetsOf(?Todo $todo): string
    {
        if (! $todo) {
            return '';
        }

        return $todo->assignees
            ->map(fn ($a) => $a->user?->username)
            ->filter()
            ->implode('、');
    }

    /** 不可交接的原因（用于置灰提示与接口报错） */
    private function handoverBlockedReason(DutyLog $log): string
    {
        if ($log->status === 'done') {
            return '该日志已完成，无需交接';
        }

        $to = $this->handoverTargets($log);

        return sprintf(
            '该日志已于 %s 交接给%s，等待其确认，无需重复交接',
            $log->handed_over_at?->format('m-d H:i') ?? '—',
            $to ?: '次日值班人'
        );
    }

    private function toRow(DutyLog $log, ?string $handoverTo = null, ?array $dutyUserIds = null, array $userNames = []): array
    {
        // 分类字段详情：平铺成 label/value 列表（原型 dl-kv 形式）
        $meta = self::CATEGORIES[$log->category] ?? null;
        $fields = [];
        if ($meta) {
            foreach ($meta['fields'] as $key => $field) {
                $value = $log->detail[$key] ?? null;
                $type = $field['type'] ?? null;
                if ($type === 'images') {
                    $images = is_array($value) ? $value : [];
                    $fields[] = [
                        'label' => $field['label'],
                        'value' => count($images) ? count($images).'张图片' : null,
                        'images' => array_map(fn ($n) => "/api/duty-logs/image?name={$n}", $images),
                    ];

                    continue;
                }
                if ($type === 'bool') {
                    $value = is_null($value) ? null : ($value ? '是' : '否');
                } elseif ($type === 'publish') {
                    $value = is_null($value) ? null : ($value ? '已发布' : '未发布');
                } elseif ($type === 'user') {
                    $uid = is_null($value) ? null : (int) $value;
                    $value = $uid ? ($userNames[$uid] ?? User::whereKey($uid)->value('username')) : null;
                }
                $fields[] = ['label' => $field['label'], 'value' => $value];
            }
        }

        return [
            'id' => $log->id,
            'log_date' => $log->log_date->format('Y-m-d'),
            'category' => $log->category,
            'category_label' => $meta['label'] ?? $log->category,
            'detail' => $log->detail,
            'fields' => $fields,
            'creator_id' => $log->creator_id,
            'creator' => $log->creator?->username,
            'status' => $log->status,
            // 三态：已完成 / 已交接（待接收人确认）/ 未完成
            'status_label' => $log->status === 'done' ? '已完成' : ($log->handoff_done ? '已交接' : '未完成'),
            'handoff_done' => $log->handoff_done,
            'handed_over_at' => $log->handed_over_at?->format('Y-m-d H:i:s'),
            'handover_to' => $handoverTo ?? $this->handoverTargets($log),
            'can_handover' => ! $log->handoff_done
                && $log->status !== 'done'
                && $this->canHandover($log, auth()->user(), $dutyUserIds),
            'created_at' => $log->created_at?->format('Y-m-d H:i:s'),
            'updated_at' => $log->updated_at?->format('Y-m-d H:i:s'),
        ];
    }
}
