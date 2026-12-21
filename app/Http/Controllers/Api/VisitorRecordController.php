<?php

namespace App\Http\Controllers\Api;

use App\Enums\TodoStatus;
use App\Enums\TodoType;
use App\Http\Controllers\Controller;
use App\Models\Todo;
use App\Models\TodoAssignee;
use App\Models\User;
use App\Models\VisitorRecord;
use App\Support\ApiResponse;
use App\Support\ExportsExcel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VisitorRecordController extends Controller
{
    use ApiResponse, ExportsExcel;

    public function index(Request $request): JsonResponse
    {
        $query = VisitorRecord::query();
        if ($date = $request->input('date')) {
            $query->whereDate('visit_date', $date);
        }
        if ($name = trim((string) $request->input('visitor_name', ''))) {
            $query->where('visitor_name', 'like', "%{$name}%");
        }
        $paginator = $query->orderByDesc('visit_date')->orderByDesc('visit_time')->orderByDesc('id')
            ->paginate((int) $request->input('pageSize', 10));

        return $this->page($paginator);
    }

    public function export(Request $request)
    {
        $query = VisitorRecord::query();
        if ($date = $request->input('date')) {
            $query->whereDate('visit_date', $date);
        }
        if ($name = trim((string) $request->input('visitor_name', ''))) {
            $query->where('visitor_name', 'like', "%{$name}%");
        }
        $rows = $query->orderByDesc('visit_date')->orderByDesc('visit_time')->orderByDesc('id')->get()
            ->map(fn ($r) => [
                $r->visit_date?->format('Y-m-d'), $r->visit_time, $r->visitor_name, $r->id_number,
                $r->phone, $r->purpose, $r->leave_time, $r->status_label,
            ])->all();

        return $this->xlsxDownload('人员来访导出', ['日期', '时间', '来访客姓名', '证件号码', '联系电话', '来访事由', '离开时间', '状态'], $rows);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules());
        $data['created_by'] = $request->user()->id;
        $data['status'] = VisitorRecord::STATUS_PENDING;

        $record = VisitorRecord::create($data);
        $this->syncTodo($record, $request->user());

        return $this->ok($record, '已新增');
    }

    public function update(Request $request, VisitorRecord $visitorRecord): JsonResponse
    {
        $data = $request->validate($this->rules());
        $status = $data['status'] ?? VisitorRecord::STATUS_PENDING;

        // 离开时间走统一裁决；status 不进 fill，避免写入后幂等判断提前拦截
        $visitorRecord->fill($data);
        $visitorRecord->status = $status;
        if ($status === VisitorRecord::STATUS_COMPLETED) {
            $visitorRecord->applyCompletionLeaveTime();
        }
        $visitorRecord->save();

        $this->syncTodo($visitorRecord, $request->user());

        return $this->ok($visitorRecord->refresh(), '已保存');
    }

    public function destroy(VisitorRecord $visitorRecord): JsonResponse
    {
        Todo::where('type', TodoType::VISITOR)
            ->where('source_type', VisitorRecord::class)
            ->where('source_id', $visitorRecord->id)
            ->delete();
        $visitorRecord->delete();

        return $this->ok(null, '已删除');
    }

    /**
     * 同步「人员来访」待办：未完成 → 建/续一条派给创建人；已完成 → 撤掉未完成的待办。
     */
    private function syncTodo(VisitorRecord $record, User $operator): void
    {
        $todo = Todo::where('type', TodoType::VISITOR)
            ->where('source_type', VisitorRecord::class)
            ->where('source_id', $record->id)
            ->where('status', TodoStatus::PENDING)
            ->first();

        if ($record->status !== VisitorRecord::STATUS_COMPLETED) {
            if (! $todo) {
                $todo = Todo::create([
                    'type' => TodoType::VISITOR,
                    'title' => sprintf('人员来访待离开：%s', $record->visitor_name),
                    'content' => sprintf(
                        '来访客：%s%s证件号码：%s%s联系电话：%s%s来访事由：%s%s来访时间：%s %s%s请确认来访客是否已离开，并标记完成。',
                        $record->visitor_name ?: '—', PHP_EOL,
                        $record->id_number ?: '—', PHP_EOL,
                        $record->phone ?: '—', PHP_EOL,
                        $record->purpose ?: '—', PHP_EOL,
                        $record->visit_date?->format('Y-m-d') ?? '—', $record->visit_time, PHP_EOL
                    ),
                    'status' => TodoStatus::PENDING,
                    'source_type' => VisitorRecord::class,
                    'source_id' => $record->id,
                    'created_by' => $record->created_by ?? $operator->id,
                ]);
            }
            $todo->title = sprintf('人员来访待离开：%s', $record->visitor_name);
            $todo->content = sprintf(
                '来访客：%s%s证件号码：%s%s联系电话：%s%s来访事由：%s%s来访时间：%s %s%s请确认来访客是否已离开，并标记完成。',
                $record->visitor_name ?: '—', PHP_EOL,
                $record->id_number ?: '—', PHP_EOL,
                $record->phone ?: '—', PHP_EOL,
                $record->purpose ?: '—', PHP_EOL,
                $record->visit_date?->format('Y-m-d') ?? '—', $record->visit_time, PHP_EOL
            );
            $todo->save();
            $ownerId = $record->created_by ?? $operator->id;
            if ($ownerId) {
                TodoAssignee::where('todo_id', $todo->id)->delete();
                TodoAssignee::create(['todo_id' => $todo->id, 'user_id' => $ownerId]);
            }

            return;
        }

        // 已完成：撤掉尚未完成的待办
        $todo?->delete();
    }

    private function rules(): array
    {
        return [
            'visit_date' => ['required', 'date'],
            'visit_time' => ['required', 'date_format:H:i'],
            'visitor_name' => ['required', 'string', 'max:50'],
            'id_number' => ['required', 'string', 'max:30'],
            'phone' => ['nullable', 'string', 'max:30'],
            'purpose' => ['nullable', 'string', 'max:500'],
            'leave_time' => ['nullable', 'date_format:H:i'],
            'status' => ['nullable', 'in:pending,completed'],
        ];
    }
}
