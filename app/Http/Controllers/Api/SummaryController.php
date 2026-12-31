<?php

namespace App\Http\Controllers\Api;

use App\Enums\SummaryPeriod;
use App\Enums\SummaryPhotoType;
use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\PersonalSummary;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/** 工作照片（/me/summaries）：本人隔离，管理员可查看/编辑/删除全部人 + 附件（pdf/doc/docx ≤10MB） */
class SummaryController extends Controller
{
    use ApiResponse;

    /** GET /api/me/summaries —— 含附件 original_name / size；管理员看全部人，其余仅本人 */
    public function index(Request $request): JsonResponse
    {
        if (! Schema::hasTable('personal_summaries')) {
            return $this->ok(['list' => [], 'total' => 0, 'page' => 1, 'pageSize' => 10]);
        }
        $query = PersonalSummary::with(['user', 'attachment', 'attachments']);
        if (! $request->user()->isAdmin()) {
            $query->where('user_id', $request->user()->id);
        }
        $paginator = $query
            ->orderByDesc('period_end')
            ->orderByDesc('id')
            ->paginate((int) $request->input('pageSize', 10));

        $paginator->setCollection($paginator->getCollection()->map(fn (PersonalSummary $s) => $this->toRow($s)));

        return $this->page($paginator);
    }

    /** POST /api/me/summaries/photos/upload —— 一次上传多张照片，整组类型在保存工作照片时选择 */
    public function uploadPhotos(Request $request): JsonResponse
    {
        $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:20'],
            'files.*' => ['file', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ], [
            'files.required' => '请选择照片',
            'files.*.mimes' => '照片仅支持 jpg / jpeg / png / webp 格式',
            'files.*.max' => '单张照片不能超过 10MB',
        ]);

        $photos = [];
        foreach ($request->file('files') as $file) {
            $attachment = $this->storeFile($file, $request->user()->id, true);
            $photos[] = ['id' => $attachment->id, 'original_name' => $attachment->original_name, 'size' => $attachment->size];
        }

        return $this->ok($photos, '照片上传成功');
    }

    /** POST /api/me/summaries/upload —— 先传附件，返回附件 id */
    public function upload(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,doc,docx', 'max:10240'],
        ], [
            'file.required' => '请选择要上传的文件',
            'file.mimes' => '仅支持 pdf / doc / docx 格式',
            'file.max' => '文件大小不能超过 10MB',
        ]);

        $attachment = $this->storeFile($request->file('file'), $request->user()->id);

        return $this->ok([
            'id' => $attachment->id,
            'original_name' => $attachment->original_name,
            'size' => $attachment->size,
        ], '上传成功');
    }

    /** POST /api/me/summaries */
    public function store(Request $request): JsonResponse
    {
        $data = $this->withPeriodDefaults($this->validateData($request));
        $user = $request->user();

        $pending = null;
        if (! $request->hasFile('file') && ! empty($data['attachment_id'])) {
            $pending = $this->findUsableAttachment((int) $data['attachment_id'], $user->id);
            if (! $pending) {
                return $this->fail(3001, '附件不存在或无权使用');
            }
        }

        $summary = DB::transaction(function () use ($data, $request, $user, $pending) {
            $summary = PersonalSummary::create([
                'user_id' => $user->id,
                'title' => $data['title'],
                'period_type' => $data['period_type'],
                'period_start' => $data['period_start'],
                'period_end' => $data['period_end'],
                'description' => $data['description'] ?? null,
                'attachment_id' => null,
                'photo_type' => $data['photo_type'] ?? null,
            ]);

            if ($request->hasFile('file')) {
                $this->attachFile($summary, $request->file('file'), $user->id);
            } elseif ($pending) {
                $this->attachExisting($summary, $pending);
            }
            $this->syncPhotos($summary, $data['photo_attachment_ids'] ?? [], $user->id, true);

            return $summary;
        });

        return $this->ok($this->toRow($summary->load('attachment')->load('attachments')), '已创建');
    }

    /** PUT /api/me/summaries/{id} —— 换新附件时清理旧附件记录与文件 */
    public function update(Request $request, int $id): JsonResponse
    {
        $summary = $this->own($request, $id);
        if (! $summary) {
            return $this->fail(1002, '无权限');
        }

        $data = $this->validateData($request);
        $data = array_merge([
            'period_type' => $summary->period_type?->value ?? SummaryPeriod::CUSTOM,
            'period_start' => $summary->period_start?->format('Y-m-d') ?? now()->toDateString(),
            'period_end' => $summary->period_end?->format('Y-m-d') ?? now()->toDateString(),
        ], array_filter($data, fn ($value, $key) => $value !== null || $key === 'photo_type', ARRAY_FILTER_USE_BOTH));
        $user = $request->user();

        $pending = null;
        if (! $request->hasFile('file') && ! empty($data['attachment_id'])
            && (int) $data['attachment_id'] !== (int) $summary->attachment_id) {
            $pending = $this->findUsableAttachment((int) $data['attachment_id'], $user->id);
            if (! $pending) {
                return $this->fail(3001, '附件不存在或无权使用');
            }
        }

        DB::transaction(function () use ($summary, $data, $request, $user, $pending) {
            $summary->fill([
                'title' => $data['title'],
                'period_type' => $data['period_type'],
                'period_start' => $data['period_start'],
                'period_end' => $data['period_end'],
                'description' => $data['description'] ?? null,
                'photo_type' => array_key_exists('photo_type', $data) ? $data['photo_type'] : $summary->photo_type,
            ])->save();

            if ($request->hasFile('file')) {
                $old = $summary->attachment;
                $this->attachFile($summary, $request->file('file'), $user->id);
                $this->deleteAttachment($old);
            } elseif ($pending) {
                $old = $summary->attachment;
                $this->attachExisting($summary, $pending);
                $this->deleteAttachment($old);
            }
            $this->syncPhotos($summary, $data['photo_attachment_ids'] ?? null, $user->id, false);
        });

        return $this->ok($this->toRow($summary->refresh()->load('attachment')->load('attachments')), '已保存');
    }

    /** DELETE /api/me/summaries/{id} */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $summary = $this->own($request, $id);
        if (! $summary) {
            return $this->fail(1002, '无权限');
        }

        DB::transaction(function () use ($summary) {
            $attachments = $summary->attachments()->get()->keyBy('id');
            if ($summary->attachment_id && ! $attachments->has($summary->attachment_id)) {
                $attachments->put($summary->attachment_id, $summary->attachment);
            }
            foreach ($attachments as $attachment) {
                $this->deleteAttachment($attachment);
            }
            $summary->delete();
        });

        return $this->ok(null, '已删除');
    }

    /** GET /api/me/summaries/{id}/download */
    public function download(Request $request, int $id)
    {
        return $this->serve($request, $id, false);
    }

    /** GET /api/me/summaries/{id}/photos/{attachmentId}/preview —— 工作照片内照片 inline */
    public function previewPhoto(Request $request, int $id, int $attachmentId)
    {
        $summary = $this->own($request, $id);
        $photo = $summary?->attachments()->where('id', $attachmentId)->first();
        if (! $photo) {
            return $this->fail(1002, '无权限', 403);
        }
        if (! $photo->path || ! Storage::disk('local')->exists($photo->path)) {
            return $this->fail(3001, '照片不存在', 404);
        }

        return response()->file(Storage::disk('local')->path($photo->path), [
            'Content-Type' => $this->imageMime($photo->original_name),
            'Content-Disposition' => "inline; filename*=UTF-8''".rawurlencode($photo->original_name),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** GET /api/me/summaries/{id}/preview —— PDF inline，doc/docx 只能 attachment */
    public function preview(Request $request, int $id)
    {
        return $this->serve($request, $id, true);
    }

    // —— 内部方法 ——

    private function validateData(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:100'],
            'period_type' => ['sometimes', 'in:'.implode(',', array_column(SummaryPeriod::options(), 'value'))],
            'period_start' => ['sometimes', 'date'],
            'period_end' => ['sometimes', 'date', 'after_or_equal:period_start'],
            'description' => ['nullable', 'string', 'max:2000'],
            'attachment_id' => ['nullable', 'integer'],
            'photo_type' => ['required', Rule::in(array_column(SummaryPhotoType::cases(), 'value'))],
            'photo_attachment_ids' => ['sometimes', 'array', 'max:20'],
            'photo_attachment_ids.*' => ['integer'],
            'file' => ['nullable', 'file', 'mimes:pdf,doc,docx', 'max:10240'],
        ], [
            'title.required' => '请输入标题',
            'title.max' => '标题最多 100 个字符',
            'photo_type.required' => '请选择照片类型',
            'period_type.required' => '请选择周期类型',
            'period_type.in' => '周期类型只能是周报 / 月报 / 自定义',
            'period_start.required' => '请选择周期开始日期',
            'period_end.required' => '请选择周期结束日期',
            'period_end.after_or_equal' => '结束日期不能早于开始日期',
            'file.mimes' => '仅支持 pdf / doc / docx 格式',
            'file.max' => '文件大小不能超过 10MB',
        ]);
    }

    /** 简化上传表单不再采集周期：新增默认当天自定义周期，更新时保留原周期。 */
    private function withPeriodDefaults(array $data): array
    {
        $today = now()->toDateString();

        return array_merge([
            'period_type' => SummaryPeriod::CUSTOM->value,
            'period_start' => $today,
            'period_end' => $today,
        ], array_filter($data, fn ($value) => $value !== null));
    }

    /** 管理员可操作全部人的工作照片，其余身份仅限本人 */
    private function own(Request $request, int $id): ?PersonalSummary
    {
        $query = PersonalSummary::where('id', $id);
        if (! $request->user()->isAdmin()) {
            $query->where('user_id', $request->user()->id);
        }

        return $query->first();
    }

    /** 校验待挂接的附件：必须是本人上传且尚未挂到其它工作照片 */
    private function findUsableAttachment(int $attachmentId, int $userId): ?Attachment
    {
        return Attachment::where('id', $attachmentId)
            ->where('uploader_id', $userId)
            ->where('related_type', 'personal_summary')
            ->where(function ($q) {
                $q->whereNull('related_id')->orWhere('related_id', 0);
            })
            ->first();
    }

    /** 文件落 Storage local/personal_summary/ 并建附件记录（related_id=0 表示待挂接） */
    private function storeFile(UploadedFile $file, int $userId, bool $photo = false): Attachment
    {
        $path = $file->store($photo ? 'personal_summary/photos' : 'personal_summary', 'local');

        return Attachment::create([
            'related_type' => 'personal_summary',
            'related_id' => 0,
            'path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'size' => $file->getSize(),
            'uploader_id' => $userId,
        ]);
    }

    /** 同步照片：传 null 保持不变；传数组则全量替换，移除的照片记录和文件一起清理。 */
    private function syncPhotos(PersonalSummary $summary, ?array $photoIds, int $userId, bool $create): void
    {
        if ($photoIds === null) {
            return;
        }
        $ids = array_values(array_unique(array_map('intval', $photoIds)));
        if ($create && ! $ids) {
            return;
        }
        $existing = $summary->attachments()->where('id', '!=', (int) $summary->attachment_id)->get()->keyBy('id');
        $kept = [];
        foreach ($ids as $id) {
            if (isset($kept[$id]) || $id === (int) $summary->attachment_id) {
                continue;
            }
            $photo = $existing->get($id);
            if ($photo) {
                $kept[$id] = $photo;
                continue;
            }
            $pending = $this->findUsableAttachment($id, $userId);
            if (! $pending || ! preg_match('/\.(jpe?g|png|webp)$/i', $pending->original_name)) {
                $this->deleteAttachment($pending);
                throw ValidationException::withMessages(['photo_attachment_ids' => '照片不存在、格式不正确或无权使用']);
            }
            $pending->update(['related_id' => $summary->id]);
            $kept[$id] = $pending;
        }
        foreach ($existing as $id => $photo) {
            if (! isset($kept[$id])) {
                $this->deleteAttachment($photo);
            }
        }
    }

    private function imageMime(string $name): string
    {
        return match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'application/octet-stream',
        };
    }

    private function attachFile(PersonalSummary $summary, UploadedFile $file, int $userId): void
    {
        $this->attachExisting($summary, $this->storeFile($file, $userId));
    }

    private function attachExisting(PersonalSummary $summary, Attachment $attachment): void
    {
        $attachment->update(['related_id' => $summary->id]);
        $summary->update(['attachment_id' => $attachment->id]);
    }

    private function deleteAttachment(?Attachment $attachment): void
    {
        if (! $attachment) {
            return;
        }
        if ($attachment->path && Storage::disk('local')->exists($attachment->path)) {
            Storage::disk('local')->delete($attachment->path);
        }
        $attachment->delete();
    }

    private function serve(Request $request, int $id, bool $preview)
    {
        $summary = $this->own($request, $id);
        if (! $summary) {
            return $this->fail(1002, '无权限');
        }

        $attachment = $summary->attachment;
        if (! $attachment || ! $attachment->path || ! Storage::disk('local')->exists($attachment->path)) {
            return $this->fail(3001, '附件不存在', 404);
        }

        $name = $attachment->original_name ?: basename($attachment->path);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (! in_array($ext, ['pdf', 'doc', 'docx'], true)) {
            $ext = strtolower(pathinfo($attachment->path, PATHINFO_EXTENSION));
        }
        $mime = match ($ext) {
            'pdf' => 'application/pdf',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'doc' => 'application/msword',
            default => 'application/octet-stream',
        };
        // PDF 可 inline；doc/docx 浏览器无法 inline，统一 attachment
        $disposition = ($preview && $ext === 'pdf') ? 'inline' : 'attachment';

        return response()->file(Storage::disk('local')->path($attachment->path), [
            'Content-Type' => $mime,
            'Content-Disposition' => $disposition."; filename*=UTF-8''".rawurlencode($name),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function toRow(PersonalSummary $summary): array
    {
        $attachment = $summary->attachment;

        return [
            'id' => $summary->id,
            'user_id' => $summary->user_id,
            'user_name' => $summary->user?->username,
            'title' => $summary->title,
            'period_type' => $summary->period_type?->value,
            'period_type_label' => $summary->period_type?->label(),
            'period_start' => $summary->period_start?->format('Y-m-d'),
            'period_end' => $summary->period_end?->format('Y-m-d'),
            'description' => $summary->description,
            'attachment_id' => $summary->attachment_id,
            'photo_type' => $summary->photo_type?->value,
            'photo_type_label' => $summary->photo_type?->label(),
            'photos' => $summary->attachments
                ->filter(fn ($item) => (int) $item->id !== (int) $summary->attachment_id)
                ->values()->map(fn ($item) => [
                    'id' => $item->id,
                    'original_name' => $item->original_name,
                    'size' => $item->size,
                ])->all(),
            'attachment' => $attachment ? [
                'id' => $attachment->id,
                'original_name' => $attachment->original_name,
                'size' => $attachment->size,
            ] : null,
            'attachment_original_name' => $attachment?->original_name,
            'attachment_size' => $attachment?->size,
            'created_at' => $summary->created_at?->format('Y-m-d H:i'),
            'updated_at' => $summary->updated_at?->format('Y-m-d H:i'),
        ];
    }
}
