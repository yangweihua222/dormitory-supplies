<?php

namespace App\Http\Controllers\Api;

use App\Enums\AppointPeriod;
use App\Enums\RepairCategory;
use App\Enums\RepairStatus;
use App\Enums\TodoStatus;
use App\Enums\TodoType;
use App\Http\Controllers\Controller;
use App\Models\Repair;
use App\Models\Todo;
use App\Models\TodoAssignee;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * 设施报修（需求 §6）
 * 联动（§1.1 / §六）：新增或编辑报修填写「跟修人」→ 自动生成维修待办；
 * 该待办完成后 → 联动本表「维修情况」置「已完成」（见 Todo 模型 updated 事件）。
 */
class RepairController extends Controller
{
    use ApiResponse;

    /** 时间维度数据权限：工作人员/内保仅看含今天近 3 天且不含已完成，管理员/主管看全部历史 */
    private function applyDateScope($query, Request $request): void
    {
        if (! $request->user()->canSeeFullHistory()) {
            $query->where('report_date', '>=', now()->subDays(2)->toDateString())
                // 工作人员不展示已完成的报修（2026-12-31）
                ->where('repair_status', '!=', RepairStatus::DONE->value);
        }
    }

    /** GET /api/repairs 列表（筛选：报修地点 / 报修类别 / 日期 / 维修情况） */
    public function index(Request $request): JsonResponse
    {
        $query = Repair::with(['follower', 'reporter']);
        $this->applyDateScope($query, $request);

        if ($kw = trim((string) $request->input('location', ''))) {
            $query->where('location', 'like', "%{$kw}%");
        }
        if ($category = $request->input('category')) {
            $query->where('category', $category);
        }
        if ($date = $request->input('date')) {
            $query->whereDate('report_date', $date);
        }
        if ($status = $request->input('repair_status')) {
            $query->where('repair_status', $status);
        }

        $paginator = $query->orderByDesc('report_date')->orderByDesc('id')
            ->paginate((int) $request->input('pageSize', 10));

        $paginator->setCollection($paginator->getCollection()->map(fn ($r) => $this->toRow($r)));

        return $this->page($paginator);
    }

    /** GET /api/repairs/options 类别二级联动字典 + 跟修人下拉 + 当前用户字段权限 */
    public function options(Request $request): JsonResponse
    {
        $user = $request->user();

        return $this->ok([
            'categories' => RepairCategory::options(),
            'sub_categories' => RepairCategory::subCategories(),
            'statuses' => RepairStatus::options(),
            'periods' => AppointPeriod::options(),
            'followers' => User::withoutBuiltin()->orderBy('username')
                ->get(['id', 'username'])
                ->map(fn ($u) => ['id' => $u->id, 'name' => $u->username])
                ->all(),
            // 字段级权限按单判定：前端用 is_admin + 当前行 follower_id 与本人 id 比较
            'can_edit_repair_status' => $user->isAdmin(),
        ]);
    }

    /** POST /api/repairs 新增报修 */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate($this->rules(), $this->messages());

        // 新增时按所选跟修人判定：管理员或跟修人本人可指定维修情况，其余一律待处理
        if (! $user->canEditRepairStatusForFollower($data['follower_id'] ?? null)) {
            unset($data['repair_status']);
        }

        $repair = DB::transaction(function () use ($data, $user) {
            $repair = Repair::create($data + [
                'reporter_id' => $user->id,
                'repair_status' => $data['repair_status'] ?? RepairStatus::PENDING->value,
            ]);

            $this->syncRepairTodo($repair, $repair->follower_id, $user->id);
            if ($repair->repair_status === RepairStatus::DONE) {
                app(\App\Support\WorkloadRecorder::class)->repairCompleted($repair->id, $user->id, false);
            }

            return $repair;
        });

        return $this->ok($this->toRow($repair->refresh()), $repair->follower_id ? '已添加，已通知跟修人' : '已添加');
    }

    /** PUT /api/repairs/{repair} 编辑 */
    public function update(Request $request, Repair $repair): JsonResponse
    {
        $user = $request->user();

        // 仅提交「维修情况」的部分更新：按该条现有跟修人判定（未改跟修人）
        $only = array_keys($request->except(['_method', '_token']));
        if ($only === ['repair_status']) {
            if (! $user->canEditRepairStatus($repair)) {
                return $this->fail(1002, '仅管理员与该条跟修人可修改维修情况');
            }
            $data = $request->validate(['repair_status' => ['required', 'in:pending,processing,done']]);
        } else {
            // 整体编辑（2026-12-31）：仅填报人本人或管理员/主管；跟修人只能走上面的「维修情况」部分更新
            if (! $user->canSeeFullHistory() && (int) $repair->reporter_id !== (int) $user->id) {
                return $this->fail(1002, '只能编辑自己填报的报修记录');
            }
            $data = $request->validate($this->rules(), $this->messages());
            // 按「本次提交的跟修人」判定：编辑时把跟修人改成自己即可同时改维修情况
            $effectiveFollower = array_key_exists('follower_id', $data)
                ? $data['follower_id']
                : $repair->follower_id;
            if (! $user->canEditRepairStatusForFollower($effectiveFollower)) {
                unset($data['repair_status']);
            }
        }

        $becameDone = ($repair->repair_status->value ?? $repair->repair_status) !== 'done'
            && ($data['repair_status'] ?? null) === 'done';

        DB::transaction(function () use ($repair, $data, $user, $becameDone) {
            $repair->fill($data)->save();
            $this->syncRepairTodo($repair, $repair->follower_id, $user->id);
            if ($becameDone) {
                app(\App\Support\WorkloadRecorder::class)->repairCompleted($repair->id, $user->id, false);
            }
        });

        return $this->ok($this->toRow($repair->refresh()), '已保存');
    }

    /** DELETE /api/repairs/{repair} 删除（2026-12-31：仅填报人本人或管理员/主管） */
    public function destroy(Request $request, Repair $repair): JsonResponse
    {
        $user = $request->user();
        if (! $user->canSeeFullHistory() && (int) $repair->reporter_id !== (int) $user->id) {
            return $this->fail(1002, '只能删除自己填报的报修记录');
        }

        DB::transaction(function () use ($repair) {
            // 撤销该报修的全部维修待办（含已完成的，避免留下悬空待办）
            Todo::where('type', TodoType::REPAIR)
                ->where('source_type', Repair::class)
                ->where('source_id', $repair->id)
                ->delete();

            $repair->delete();
        });

        return $this->ok(null, '已删除');
    }

    /** 导出/表单共用的搜索过滤（报修地点/类别/日期/维修情况） */
    private function filteredExportRows(Request $request)
    {
        $query = Repair::with(['follower', 'reporter']);
        $this->applyDateScope($query, $request);

        if ($kw = trim((string) $request->input('location', ''))) {
            $query->where('location', 'like', "%{$kw}%");
        }
        if ($category = $request->input('category')) {
            $query->where('category', $category);
        }
        if ($date = $request->input('date')) {
            $query->whereDate('report_date', $date);
        }
        if ($status = $request->input('repair_status')) {
            $query->where('repair_status', $status);
        }

        return $query->orderByDesc('report_date')->orderBy('id')->get();
    }

    /**
     * GET /api/repairs/export-rows PDF 表单导出的数据源。
     * 只返回甲方登记表要求的 7 列，前端据此渲染可直接打印的 A4 表单 PDF。
     */
    public function exportRows(Request $request)
    {
        $rows = $this->filteredExportRows($request)->map(fn ($row) => [
            'report_date' => $row->report_date?->format('Y-m-d') ?? '',
            'location' => $row->location,
            'category' => $row->category->label(),
            'sub_category' => $row->sub_category,
            'description' => $row->description ?? '',
            'agree' => $row->is_agree_proxy ? '是' : '否',
            'contact' => $row->contact ?? '',
        ]);

        return $this->ok($rows);
    }

    /** GET /api/repairs/export 导出 xlsx（保留原明细列，兼容既有导出习惯） */
    public function export(Request $request)
    {
        $rows = $this->filteredExportRows($request);

        $headers = [
            '日期', '报修地点', '报修类别', '报修项目', '问题描述', '维修日期', '预约时间',
            '同意代修', '报修人联系方式', '上报平台', '跟修人', '维修情况', '填报人', '创建时间', '修改时间',
        ];
        array_unshift($headers, '序号'); // 统一导出口径：首列序号

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        foreach ($headers as $i => $h) {
            $sheet->setCellValue($this->colLetter($i + 1).'1', $h);
        }
        $lastCol = $this->colLetter(count($headers));
        $headerStyle = $sheet->getStyle("A1:{$lastCol}1");
        $headerStyle->getFont()->setBold(true);
        $headerStyle->getFill()->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setARGB('FFD9E1F2');

        foreach ($rows as $r => $row) {
            $values = [
                $row->report_date?->format('Y-m-d'),
                $row->location,
                $row->category->label(),
                $row->sub_category,
                $row->description,
                $row->repair_date?->format('Y-m-d'),
                $row->appoint_period ? $row->appoint_period->label().' '.$row->appoint_period->timeRange() : null,
                $row->is_agree_proxy ? '是' : '否',
                $row->contact,
                $row->is_reported_platform ? '是' : '否',
                $row->follower?->username,
                $row->repair_status->label(),
                $row->reporter?->username,
                $row->created_at?->format('Y-m-d H:i'),
                $row->updated_at?->format('Y-m-d H:i'),
            ];
            $sheet->setCellValue('A'.($r + 2), $r + 1); // 序号
            foreach ($values as $c => $v) {
                $sheet->setCellValue($this->colLetter($c + 2).($r + 2), $v);
            }
        }

        foreach (range(1, count($headers)) as $c) {
            $sheet->getColumnDimension($this->colLetter($c))->setWidth($c === 1 ? 8 : 16);
        }
        $sheet->getColumnDimension('F')->setWidth(32); // 问题描述列（加序号后由 E 移到 F）

        $filename = '设施报修导出_'.now()->format('Ymd_His').'.xlsx';
        ob_start();
        (new Xlsx($spreadsheet))->save('php://output');
        $content = ob_get_clean();

        return response($content, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename*=UTF-8''".rawurlencode($filename),
        ]);
    }

    /**
     * 同步维修待办：同一待办同时派给填报人与跟修人。
     * 填报人可查看，仅当前跟修人可完成；未选跟修人时填报人仍可查看。
     */
    private function syncRepairTodo(Repair $repair, ?int $followerId, ?int $creatorId): void
    {
        $payload = [
            'title' => '维修待办：'.$repair->location.' '.$repair->sub_category,
            'content' => sprintf(
                '报修地点：%s%s报修类别：%s-%s%s问题描述：%s%s跟修人：%s%s维修日期：%s  预约时间：%s',
                $repair->location,
                PHP_EOL,
                $repair->category->label(),
                $repair->sub_category,
                PHP_EOL,
                $repair->description,
                PHP_EOL,
                $repair->follower?->username ?? '未指定',
                PHP_EOL,
                $repair->repair_date?->format('Y-m-d') ?? '待定',
                $repair->appoint_period?->label() ?? '待定',
            ),
        ];

        // 已完成的报修只关闭未完成待办，绝不因后续编辑/改派重新生成。
        if ($repair->repair_status->value === 'done') {
            Todo::where('type', TodoType::REPAIR)
                ->where('source_type', Repair::class)
                ->where('source_id', $repair->id)
                ->where('status', TodoStatus::PENDING)
                ->get()
                ->each(function ($pending) use ($payload) {
                    $pending->update($payload + [
                        'status' => TodoStatus::COMPLETED,
                        'completed_at' => now(),
                    ]);
                    $pending->assignees()->whereNull('completed_at')->update(['completed_at' => now()]);
                });

            return;
        }

        $todo = Todo::where('type', TodoType::REPAIR)
            ->where('source_type', Repair::class)
            ->where('source_id', $repair->id)
            ->where('status', TodoStatus::PENDING)
            ->first();

        if (! $repair->reporter_id && ! $followerId) {
            $todo?->delete();

            return;
        }

        if (! $todo) {
            $todo = Todo::create($payload + [
                'type' => TodoType::REPAIR,
                'status' => TodoStatus::PENDING,
                'source_type' => Repair::class,
                'source_id' => $repair->id,
                'created_by' => $creatorId,
            ]);
        } else {
            $todo->update($payload);
        }

        // 同一待办派给填报人与当前跟修人；人员去重，并排除内置系统账号。
        TodoAssignee::where('todo_id', $todo->id)->delete();
        $recipientIds = collect([$repair->reporter_id, $followerId])
            ->filter()->unique()->values()->all();
        foreach (User::withoutBuiltin()->whereKey($recipientIds)->pluck('id') as $userId) {
            TodoAssignee::create(['todo_id' => $todo->id, 'user_id' => $userId]);
        }
    }

    private function rules(): array
    {
        return [
            'report_date' => ['required', 'date'],
            'location' => ['required', 'string', 'max:100'],
            'category' => ['required', 'in:'.implode(',', array_column(RepairCategory::options(), 'value'))],
            'sub_category' => ['required', 'string', 'max:50'],
            'description' => ['required', 'string', 'max:1000'],
            'repair_date' => ['nullable', 'date'],
            'appoint_period' => ['required', 'in:am,pm'],
            'is_agree_proxy' => ['required', 'boolean'],
            'contact' => ['required', 'string', 'max:50'],
            'is_reported_platform' => ['required', 'boolean'],
            'follower_id' => ['nullable', 'exists:users,id'],
            'repair_status' => ['nullable', 'in:pending,processing,done'],
        ];
    }

    private function messages(): array
    {
        return [
            'report_date.required' => '请选择报修日期',
            'location.required' => '请填写报修地点',
            'category.required' => '请选择报修类别',
            'sub_category.required' => '请选择报修项目',
            'description.required' => '请填写问题描述',
            'appoint_period.required' => '请选择预约时间',
            'is_agree_proxy.required' => '请选择是否同意代修',
            'contact.required' => '请填写报修人联系方式',
            'is_reported_platform.required' => '请选择是否上报平台',
            'follower_id.exists' => '跟修人不存在',
        ];
    }

    private function toRow(Repair $repair): array
    {
        return [
            'id' => $repair->id,
            'report_date' => $repair->report_date?->format('Y-m-d'),
            'location' => $repair->location,
            'category' => $repair->category->value,
            'category_label' => $repair->category->label(),
            'sub_category' => $repair->sub_category,
            'description' => $repair->description,
            'repair_date' => $repair->repair_date?->format('Y-m-d'),
            'appoint_period' => $repair->appoint_period?->value,
            'appoint_text' => $repair->appoint_period
                ? $repair->appoint_period->label().' '.$repair->appoint_period->timeRange()
                : null,
            'is_agree_proxy' => $repair->is_agree_proxy,
            'agree_text' => $repair->is_agree_proxy ? '是' : '否',
            'contact' => $repair->contact,
            'is_reported_platform' => $repair->is_reported_platform,
            'report_text' => $repair->is_reported_platform ? '是' : '否',
            'follower_id' => $repair->follower_id,
            'follower' => $repair->follower?->username,
            'reporter_id' => $repair->reporter_id,
            'reporter' => $repair->reporter?->username,
            'repair_status' => $repair->repair_status->value,
            'repair_status_label' => $repair->repair_status->label(),
            'repair_status_type' => $repair->repair_status->tagType(),
            'created_at' => $repair->created_at?->format('Y-m-d H:i'),
            'updated_at' => $repair->updated_at?->format('Y-m-d H:i'),
        ];
    }

    private function colLetter(int $column): string
    {
        $letter = '';
        while ($column > 0) {
            $mod = ($column - 1) % 26;
            $letter = chr(65 + $mod).$letter;
            $column = intdiv($column - $mod, 26);
        }

        return $letter;
    }
}
