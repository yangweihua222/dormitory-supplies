<?php

namespace App\Http\Controllers\Api;

use App\Enums\WorkRecordType;
use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\WorkRecord;
use App\Support\ApiResponse;
use App\Support\ExportsExcel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class WorkRecordController extends Controller
{
    use ApiResponse, ExportsExcel;

    public function index(Request $request): JsonResponse
    {
        $query = WorkRecord::with(['attachments', 'creator:id,username']);
        $this->applyFilters($query, $request);
        $paginator = $query->orderByDesc('record_date')->orderByDesc('id')
            ->paginate((int) $request->input('pageSize', 10));
        $paginator->setCollection($paginator->getCollection()->map(fn ($r) => $this->toRow($r)));

        return $this->page($paginator);
    }

    public function options(): JsonResponse
    {
        return $this->ok(['types' => WorkRecordType::options()]);
    }

    public function export(Request $request)
    {
        $query = WorkRecord::with(['attachments', 'creator:id,username']);
        $this->applyFilters($query, $request);
        $rows = $query->orderByDesc('record_date')->orderByDesc('id')->get()->map(fn ($r) => [
            $r->record_date?->format('Y-m-d'), $r->creator?->username, $r->type->label(), $r->description,
            $r->attachments->pluck('original_name')->implode('、'), $r->is_reported ? '是' : '否', $r->handling,
        ])->all();

        return $this->xlsxDownload('工作日志导出', ['日期', '填写人', '类型', '事件描述', '图片', '是否上报', '处置情况'], $rows);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules());
        $record = DB::transaction(function () use ($data, $request) {
            $record = WorkRecord::create($data + ['created_by' => $request->user()->id]);
            $this->syncImages($record, $data['images'] ?? [], $request);

            return $record;
        });

        return $this->ok($this->toRow($record->load('attachments')), '已新增');
    }

    public function update(Request $request, WorkRecord $workRecord): JsonResponse
    {
        $data = $request->validate($this->rules());
        DB::transaction(function () use ($data, $request, $workRecord) {
            $workRecord->update($data);
            $this->syncImages($workRecord, $data['images'] ?? [], $request);
        });

        return $this->ok($this->toRow($workRecord->refresh()->load('attachments')), '已保存');
    }

    public function destroy(WorkRecord $workRecord): JsonResponse
    {
        DB::transaction(function () use ($workRecord) {
            $workRecord->attachments->each(fn ($att) => Storage::disk('local')->delete("work_record/{$att->path}"));
            $workRecord->attachments()->delete();
            $workRecord->delete();
        });

        return $this->ok(null, '已删除');
    }

    public function upload(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'mimes:jpg,jpeg,png', 'max:5120']], [
            'file.mimes' => '仅支持 jpg / png 格式', 'file.max' => '单张图片不能超过 5MB',
        ]);
        $path = $request->file('file')->store('work_record', 'local');
        $name = basename($path);

        return $this->ok(['name' => $name, 'url' => "/api/work-records/image?name={$name}"], '上传成功');
    }

    public function image(Request $request)
    {
        $name = (string) $request->input('name', '');
        if (! preg_match('/^[A-Za-z0-9_\-]{10,80}\.(jpg|jpeg|png)$/', $name)) {
            abort(404);
        }
        $disk = Storage::disk('local');
        if (! $disk->exists("work_record/{$name}")) {
            abort(404);
        }

        return response()->file($disk->path("work_record/{$name}"), ['Cache-Control' => 'private, max-age=86400']);
    }

    private function applyFilters($query, Request $request): void
    {
        // 时间维度数据权限：工作人员/内保仅看当日，管理员/主管看全部历史（index/export 共用）
        if (! $request->user()->canSeeFullHistory()) {
            $query->where('record_date', '>=', now()->toDateString());
        }
        if ($date = $request->input('date')) {
            $query->whereDate('record_date', $date);
        }
        if ($type = $request->input('type')) {
            $query->where('type', $type);
        }
    }

    private function rules(): array
    {
        return [
            'record_date' => ['required', 'date'],
            'type' => ['required', 'in:inspection,emergency,facility,public_health,lost_found,other'],
            'description' => ['required', 'string', 'max:1000'],
            'is_reported' => ['required', 'boolean'],
            'handling' => ['nullable', 'string', 'max:1000'],
            'images' => ['nullable', 'array', 'max:9'],
            'images.*' => ['string'],
        ];
    }

    private function syncImages(WorkRecord $record, array $names, Request $request): void
    {
        $names = array_values(array_filter(array_map('strval', $names)));
        $removed = $names === [] ? $record->attachments() : $record->attachments()->whereNotIn('path', $names);
        $removed->get()->each(function ($att) {
            Storage::disk('local')->delete("work_record/{$att->path}");
            $att->delete();
        });
        $existing = $record->attachments()->pluck('path')->all();
        foreach ($names as $name) {
            if (in_array($name, $existing, true)) {
                continue;
            }
            $path = "work_record/{$name}";
            if (! Storage::disk('local')->exists($path)) {
                continue;
            }
            Attachment::create([
                'related_type' => 'work_record', 'related_id' => $record->id, 'path' => $name,
                'original_name' => $name, 'size' => Storage::disk('local')->size($path),
                'uploader_id' => $request->user()->id,
            ]);
        }
    }

    private function toRow(WorkRecord $record): array
    {
        $images = $record->attachments->map(fn ($a) => "/api/work-records/image?name={$a->path}")->values()->all();

        return $record->toArray() + [
            'type_label' => $record->type->label(), 'images' => $images,
            'is_reported_label' => $record->is_reported ? '是' : '否',
            // 填写人=创建人，系统按当前登录人自动录入，前端表单不展示
            'creator_name' => $record->creator?->username,
        ];
    }
}
