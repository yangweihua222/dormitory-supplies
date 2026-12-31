<?php

namespace App\Http\Controllers\Api;

use App\Enums\LostFoundCategory;
use App\Enums\LostFoundStatus;
use App\Enums\LostFoundType;
use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\LostFound;
use App\Support\ApiResponse;
use App\Support\ExportsExcel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** 失物招领：拾获/挂失登记，状态流转 待认领→已认领→已归还 */
class LostFoundController extends Controller
{
    use ApiResponse, ExportsExcel;

    /** GET /api/lost-founds 列表（筛选：类型/状态/类别/日期/物品名称） */
    public function index(Request $request): JsonResponse
    {
        $query = LostFound::with(['reporter', 'attachments']);
        $this->applyFilters($query, $request);
        $paginator = $query->orderByDesc('item_date')->orderByDesc('id')
            ->paginate((int) $request->input('pageSize', 10));
        $paginator->setCollection($paginator->getCollection()->map(fn ($r) => $this->toRow($r)));

        return $this->page($paginator);
    }

    /** GET /api/lost-founds/options 字典（登录即可） */
    public function options(): JsonResponse
    {
        return $this->ok([
            'types' => LostFoundType::options(),
            'categories' => LostFoundCategory::options(),
            'statuses' => LostFoundStatus::options(),
        ]);
    }

    /** POST /api/lost-founds 登记 */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(), $this->messages());
        $lostFound = DB::transaction(function () use ($data, $request) {
            $row = LostFound::create($data + ['reporter_id' => $request->user()->id]);
            $this->syncImages($row, $data['images'] ?? [], $request);

            return $row;
        });

        return $this->ok($this->toRow($lostFound->load('attachments')), '已登记');
    }

    /** PUT /api/lost-founds/{lostFound} 编辑 */
    public function update(Request $request, LostFound $lostFound): JsonResponse
    {
        $data = $request->validate($this->rules(), $this->messages());
        DB::transaction(function () use ($data, $request, $lostFound) {
            $lostFound->update($data);
            $this->syncImages($lostFound, $data['images'] ?? [], $request);
        });

        return $this->ok($this->toRow($lostFound->refresh()->load('attachments')), '已保存');
    }

    /** DELETE /api/lost-founds/{lostFound} 删除 */
    public function destroy(Request $request, LostFound $lostFound): JsonResponse
    {
        // 2026-12-31：删除仅管理员/主管（工作人员不展示删除按钮）
        if (! $request->user()->canSeeFullHistory()) {
            return $this->fail(1002, '仅管理员/主管可删除失物招领记录');
        }
        DB::transaction(function () use ($lostFound) {
            $lostFound->attachments->each(fn ($att) => Storage::disk('local')->delete("lost_found/{$att->path}"));
            $lostFound->attachments()->delete();
            $lostFound->delete();
        });

        return $this->ok(null, '已删除');
    }

    /** GET /api/lost-founds/export 导出 xlsx（跟随当前筛选） */
    public function export(Request $request)
    {
        $query = LostFound::with(['reporter', 'attachments']);
        $this->applyFilters($query, $request);
        $rows = $query->orderByDesc('item_date')->orderByDesc('id')->get()->map(fn ($r) => [
            $r->item_date?->format('Y-m-d'),
            $r->type->label(),
            $r->item_name,
            $r->category->label(),
            $r->location ?? '',
            $r->description ?? '',
            $r->reporter?->username ?? '',
            $r->contact ?? '',
            $r->status->label(),
            $r->claimant ?? '',
            $r->claimed_at?->format('Y-m-d') ?? '',
            $r->attachments->pluck('original_name')->implode('、'),
        ])->all();

        return $this->xlsxDownload('失物招领导出', [
            '日期', '类型', '物品名称', '物品类别', '地点', '特征描述', '登记人',
            '联系方式', '状态', '认领人', '认领日期', '图片',
        ], $rows);
    }

    /** POST /api/lost-founds/upload 图片上传 */
    public function upload(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'mimes:jpg,jpeg,png', 'max:5120']], [
            'file.mimes' => '仅支持 jpg / png 格式', 'file.max' => '单张图片不能超过 5MB',
        ]);
        $path = $request->file('file')->store('lost_found', 'local');
        $name = basename($path);

        return $this->ok(['name' => $name, 'url' => "/api/lost-founds/image?name={$name}"], '上传成功');
    }

    /** GET /api/lost-founds/image 图片读取 */
    public function image(Request $request)
    {
        $name = (string) $request->input('name', '');
        if (! preg_match('/^[A-Za-z0-9_\-]{10,80}\.(jpg|jpeg|png)$/', $name)) {
            abort(404);
        }
        $disk = Storage::disk('local');
        if (! $disk->exists("lost_found/{$name}")) {
            abort(404);
        }

        return response()->file($disk->path("lost_found/{$name}"), ['Cache-Control' => 'private, max-age=86400']);
    }

    private function applyFilters($query, Request $request): void
    {
        if ($date = $request->input('date')) {
            $query->whereDate('item_date', $date);
        }
        if ($type = $request->input('type')) {
            $query->where('type', $type);
        }
        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }
        if ($category = $request->input('category')) {
            $query->where('category', $category);
        }
        if ($kw = trim((string) $request->input('keyword', ''))) {
            $query->where(function ($q) use ($kw) {
                $q->where('item_name', 'like', "%{$kw}%")
                    ->orWhere('description', 'like', "%{$kw}%")
                    ->orWhere('location', 'like', "%{$kw}%");
            });
        }
    }

    private function rules(): array
    {
        return [
            'item_date' => ['required', 'date'],
            'type' => ['required', 'in:found,lost'],
            'item_name' => ['required', 'string', 'max:100'],
            'category' => ['required', 'in:cert,key,digital,wallet,clothing,other'],
            'location' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:1000'],
            'contact' => ['nullable', 'string', 'max:50'],
            'status' => ['required', 'in:pending,claimed,returned'],
            'claimant' => ['nullable', 'string', 'max:50'],
            'claimed_at' => ['nullable', 'date'],
            'remark' => ['nullable', 'string', 'max:1000'],
            'images' => ['nullable', 'array', 'max:9'],
            'images.*' => ['string'],
        ];
    }

    private function messages(): array
    {
        return [
            'item_date.required' => '请选择日期',
            'type.required' => '请选择类型',
            'item_name.required' => '请填写物品名称',
            'category.required' => '请选择物品类别',
            'status.required' => '请选择状态',
        ];
    }

    private function syncImages(LostFound $row, array $names, Request $request): void
    {
        $names = array_values(array_filter(array_map('strval', $names)));
        $removed = $names === [] ? $row->attachments() : $row->attachments()->whereNotIn('path', $names);
        $removed->get()->each(function ($att) {
            Storage::disk('local')->delete("lost_found/{$att->path}");
            $att->delete();
        });
        $existing = $row->attachments()->pluck('path')->all();
        foreach ($names as $name) {
            if (in_array($name, $existing, true)) {
                continue;
            }
            $path = "lost_found/{$name}";
            if (! Storage::disk('local')->exists($path)) {
                continue;
            }
            Attachment::create([
                'related_type' => 'lost_found', 'related_id' => $row->id, 'path' => $name,
                'original_name' => $name, 'size' => Storage::disk('local')->size($path),
                'uploader_id' => $request->user()->id,
            ]);
        }
    }

    private function toRow(LostFound $row): array
    {
        $images = $row->attachments->map(fn ($a) => "/api/lost-founds/image?name={$a->path}")->values()->all();

        return array_merge($row->toArray(), [
            'type_label' => $row->type->label(),
            'type_tag' => $row->type->tagType(),
            'category_label' => $row->category->label(),
            'status_label' => $row->status->label(),
            'status_tag' => $row->status->tagType(),
            'reporter' => $row->reporter?->username,
            'images' => $images,
        ]);
    }
}
