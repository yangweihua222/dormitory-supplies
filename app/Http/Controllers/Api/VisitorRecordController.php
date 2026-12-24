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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class VisitorRecordController extends Controller
{
    use ApiResponse, ExportsExcel;

    /** 列表/导出共用的时间维度数据权限：工作人员/内保仅看当日，管理员/主管看全部历史 */
    private function applyDateScope($query, Request $request): void
    {
        if (! $request->user()->canSeeFullHistory()) {
            $query->where('visit_date', '>=', now()->toDateString());
        }
    }

    public function index(Request $request): JsonResponse
    {
        $query = VisitorRecord::query();
        $this->applyDateScope($query, $request);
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
        $this->applyDateScope($query, $request);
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

    /**
     * POST /api/visitor-records/ocr —— 识别证件照片，仅返回姓名和证件号码候选。
     */
    public function ocr(Request $request): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'mimes:jpg,jpeg,png', 'max:5120'],
        ]);

        /** @var UploadedFile $file */
        $file = $data['file'];
        if ((string) config('services.ocr.key') === '') {
            return $this->fail(1003, 'OCR 服务未配置，请联系管理员');
        }

        $text = $this->callOcrService($file);
        if ($text === null) {
            return $this->fail(1003, 'OCR 识别失败，请稍后重试或手动填写');
        }

        [$name, $idNumber] = $this->parseIdCardText($text);

        return $this->ok([
            'visitor_name' => $name,
            'id_number' => $idNumber,
            'text' => $text,
        ], '识别完成，请核对识别结果');
    }

    /**
     * POST /api/visitor-records/upload —— 上传身份证照片并留档，顺带识别姓名/证件号。
     * 与 ocr 共用识别逻辑；识别失败不影响照片保存，姓名证件号留空由前端手动填。
     */
    public function upload(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:jpg,jpeg,png', 'max:5120'],
        ], [
            'file.mimes' => '仅支持 jpg / png 格式', 'file.max' => '单张图片不能超过 5MB',
        ]);

        /** @var UploadedFile $file */
        $file = $request->file('file');
        $path = $file->store('visitor_id_card', 'local');
        $name = basename($path);

        $visitorName = '';
        $idNumber = '';
        if ((string) config('services.ocr.key') !== '') {
            $text = $this->callOcrService($file);
            if ($text !== null) {
                [$visitorName, $idNumber] = $this->parseIdCardText($text);
            }
        }

        return $this->ok([
            'name' => $name,
            'url' => "/api/visitor-records/image?name={$name}",
            'visitor_name' => $visitorName,
            'id_number' => $idNumber,
        ], '上传成功');
    }

    /** GET /api/visitor-records/image?name=xxx —— 读取已留档的身份证照片。 */
    public function image(Request $request)
    {
        $name = (string) $request->input('name', '');
        if (! preg_match('/^[A-Za-z0-9_\-]{10,80}\.(jpg|jpeg|png)$/', $name)) {
            abort(404);
        }
        $disk = Storage::disk('local');
        if (! $disk->exists("visitor_id_card/{$name}")) {
            abort(404);
        }

        return response()->file($disk->path("visitor_id_card/{$name}"), ['Cache-Control' => 'private, max-age=86400']);
    }

    /** 调 OCR 服务取识别文本；未配置或调用失败返回 null。 */
    private function callOcrService(UploadedFile $file): ?string
    {
        $key = (string) config('services.ocr.key');
        $url = rtrim((string) config('services.ocr.url'), '/').'/ocr?lang=chi_sim%2Beng';

        try {
            $response = Http::withHeaders(['X-API-Key' => $key])
                ->timeout(90)
                ->attach('file', $file->getContent(), $file->getClientOriginalName())
                ->post($url);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }

        return $response->successful() ? trim((string) $response->json('text', '')) : null;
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

        // 换照片时清理旧文件（编辑为选填，空值保留原照片不动）
        $oldPhoto = $visitorRecord->id_card_photo;
        $newPhoto = $data['id_card_photo'] ?? null;
        if ($oldPhoto && $newPhoto && $oldPhoto !== $newPhoto) {
            Storage::disk('local')->delete("visitor_id_card/{$oldPhoto}");
        }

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
        if ($visitorRecord->id_card_photo) {
            Storage::disk('local')->delete("visitor_id_card/{$visitorRecord->id_card_photo}");
        }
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

    /** 从通用 OCR 文本中提取身份证姓名与号码；识别不到时返回空串由前端提示手动填写。 */
    private function parseIdCardText(string $text): array
    {
        $compact = preg_replace('/\s+/u', '', $text) ?? '';

        $idNumber = '';
        if (preg_match('/(?<![0-9A-Za-z])([1-9]\d{5}(?:19|20)\d{2}(?:0[1-9]|1[0-2])(?:0[1-9]|[12]\d|3[01])\d{3}[\dXx])(?![0-9A-Za-z])/', $compact, $matches)) {
            $idNumber = strtoupper($matches[1]);
        }

        $name = '';
        if (preg_match('/姓名[:：]?([\p{Han}·]{2,6}?)(?=性别|出生|民族|住址|公民|身份|$)/u', $compact, $matches)) {
            $name = $matches[1];
        }
        if ($name === '') {
            foreach (preg_split('/\R+/u', $text) ?: [] as $line) {
                $line = trim($line);
                if (preg_match('/^[\p{Han}·]{2,6}$/u', $line, $matches) && ! str_contains($line, '姓名')) {
                    $name = $matches[0];
                    break;
                }
            }
        }

        return [$name, $idNumber];
    }

    private function rules(): array
    {
        return [
            'visit_date' => ['required', 'date'],
            'visit_time' => ['required', 'date_format:H:i'],
            'visitor_name' => ['required', 'string', 'max:50'],
            'id_card_photo' => ['nullable', 'string', 'max:255'],
            'id_number' => ['required', 'string', 'max:30'],
            'phone' => ['nullable', 'string', 'max:30'],
            'purpose' => ['nullable', 'string', 'max:500'],
            'leave_time' => ['nullable', 'date_format:H:i'],
            'status' => ['nullable', 'in:pending,completed'],
        ];
    }
}
