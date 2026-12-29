<?php

namespace App\Http\Controllers\Api;

use App\Enums\NoticeStatus;
use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\Notice;
use App\Models\NoticeRead;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * 公告通知：
 * 查看公告（列表/详情/已读/全部已读）全员可用，不判断菜单权限；
 * menu:notice 控制侧边栏菜单可见性，以及新增/编辑/删除/发布/撤回/置顶等管理操作（超管恒可）。
 * 无 notice 菜单权限者只能看到 published；管理者可看全部状态。
 */
class NoticeController extends Controller
{
    use ApiResponse;

    // —— 用户侧 ——

    /** GET /api/notices —— 管理者可见全部状态并按发布状态筛选，普通用户仅 published；keyword 搜索，分页 */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $canManage = $this->canManage($request);
        $query = Notice::with([
            'creator:id,username',
            'publisher:id,username',
            'reads' => fn ($q) => $q->where('user_id', $user->id),
        ]);
        // 普通用户（含无 notice 菜单者）只能看到已发布；管理者看全部状态
        if (! $canManage) {
            $query->where('status', NoticeStatus::PUBLISHED);
        }

        if ($kw = trim((string) $request->input('keyword', ''))) {
            $query->where(function ($q) use ($kw) {
                $q->where('title', 'like', "%{$kw}%")->orWhere('content', 'like', "%{$kw}%");
            });
        }

        // 发布状态筛选：published=发布状态；unpublished=未发布状态（草稿 + 已撤回）
        if ($request->filled('status')) {
            $status = (string) $request->input('status');
            if ($status === 'published') {
                $query->where('status', NoticeStatus::PUBLISHED);
            } elseif ($status === 'unpublished') {
                $query->whereIn('status', [NoticeStatus::DRAFT, NoticeStatus::WITHDRAWN]);
            }
        }

        // 历史 is_read 筛选：前端已改用发布状态，保留兼容既有调用/测试
        if ($request->filled('is_read')) {
            $read = filter_var($request->input('is_read'), FILTER_VALIDATE_BOOLEAN);
            $scope = fn ($q) => $q->where('user_id', $user->id);
            $read
                ? $query->whereHas('reads', $scope)
                : $query->whereDoesntHave('reads', $scope);
        }

        $paginator = $query->orderByDesc('is_pinned')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->paginate((int) $request->input('pageSize', 10));

        $paginator->setCollection($paginator->getCollection()
            ->map(fn (Notice $n) => $this->toRow($n, $user->id)));

        return $this->page($paginator);
    }

    /** GET /api/notices/{id} —— published 或可管理者可见，并标记已读 */
    public function show(Request $request, int $id): JsonResponse
    {
        $notice = Notice::with(['creator:id,username', 'publisher:id,username'])->findOrFail($id);
        if (! $this->canView($request, $notice)) {
            return $this->fail(1002, '无权限');
        }

        $this->markRead($notice, $request->user()->id);

        return $this->ok($this->toRow($notice, $request->user()->id, true));
    }

    /** POST /api/notices/{id}/read */
    public function read(Request $request, int $id): JsonResponse
    {
        $notice = Notice::findOrFail($id);
        if (! $this->canView($request, $notice)) {
            return $this->fail(1002, '无权限');
        }

        $this->markRead($notice, $request->user()->id);

        return $this->ok(null, '已标记为已读');
    }

    /** POST /api/notices/read-all —— 全部 published 未读置为已读 */
    public function readAll(Request $request): JsonResponse
    {
        $uid = $request->user()->id;
        $ids = Notice::where('status', NoticeStatus::PUBLISHED)
            ->whereDoesntHave('reads', fn ($q) => $q->where('user_id', $uid))
            ->pluck('id');

        $now = now();
        DB::table('notice_reads')->insertOrIgnore(
            $ids->map(fn ($id) => ['notice_id' => $id, 'user_id' => $uid, 'read_at' => $now])->all()
        );

        return $this->ok(['count' => $ids->count()], '已全部标记为已读');
    }

    /** GET /api/notices/{id}/attachments/{attachmentId}/download —— 已发布公告全员可预览/下载附件 */
    public function downloadAttachment(Request $request, int $id, int $attachmentId)
    {
        $notice = Notice::findOrFail($id);
        if (! $this->canView($request, $notice)) {
            return $this->fail(1002, '无权限', 403);
        }
        $attachment = $notice->attachments()->where('id', $attachmentId)->first();
        if (! $attachment || ! $attachment->path || ! Storage::disk('local')->exists($attachment->path)) {
            return $this->fail(3001, '附件不存在', 404);
        }

        $name = $attachment->original_name ?: basename($attachment->path);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $inline = $request->boolean('preview')
            && in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp', 'pdf'], true);

        return response()->file(Storage::disk('local')->path($attachment->path), [
            'Content-Type' => $this->attachmentMime($ext),
            'Content-Disposition' => ($inline ? 'inline' : 'attachment')."; filename*=UTF-8''".rawurlencode($name),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    // —— 管理侧（menu:notice）——

    /** POST /api/notices/upload —— 先传附件，返回附件 id 列表（related_id=0 待挂接） */
    public function upload(Request $request): JsonResponse
    {
        $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:20'],
            'files.*' => [
                'file', 'max:20480',
                'mimes:jpg,jpeg,png,webp,gif,bmp,pdf,doc,docx,xls,xlsx,ppt,pptx,txt,csv,zip,rar,7z',
            ],
        ], [
            'files.required' => '请选择要上传的附件',
            'files.array' => '附件格式不正确',
            'files.max' => '单次最多上传 20 个附件',
            'files.*.file' => '附件格式不正确',
            'files.*.mimes' => '附件仅支持图片、PDF、Office 文档、文本及压缩包',
            'files.*.max' => '单个附件不能超过 20MB',
        ]);

        $items = [];
        foreach ($request->file('files') as $file) {
            $attachment = $this->storeUpload($file, $request->user()->id);
            $items[] = $this->attachmentRow($attachment);
        }

        return $this->ok($items, '附件上传成功');
    }

    /** POST /api/notices —— 新增，初始为草稿 */
    public function store(Request $request): JsonResponse
    {
        if (! $this->canManage($request)) {
            return $this->fail(1002, '无权限');
        }

        $data = $this->validateData($request);
        $notice = Notice::create([
            'title' => $data['title'],
            'content' => $data['content'],
            'status' => NoticeStatus::DRAFT,
            'is_pinned' => (bool) ($data['is_pinned'] ?? false),
            'published_at' => null,
            'published_by' => null,
            'created_by' => $request->user()->id,
        ]);

        $this->syncAttachments($notice, $data['attachment_ids'] ?? null, $request->user()->id);

        return $this->ok($this->toRow($notice->load('creator'), $request->user()->id, false), '已创建草稿');
    }

    /** PUT /api/notices/{id} —— 编辑；status=draft 存为草稿，status=published/不传 维持发布态 */
    public function update(Request $request, int $id): JsonResponse
    {
        if (! $this->canManage($request)) {
            return $this->fail(1002, '无权限');
        }

        $notice = Notice::findOrFail($id);
        $data = $this->validateData($request);
        $fill = [
            'title' => $data['title'],
            'content' => $data['content'],
            'is_pinned' => (bool) ($data['is_pinned'] ?? false),
        ];

        // 前端「保存」= 草稿（未发布状态）：把已发布公告退回草稿，清空发布历史
        if (($data['status'] ?? null) === 'draft') {
            $fill['status'] = NoticeStatus::DRAFT;
            $fill['published_at'] = null;
            $fill['published_by'] = null;
        }
        // 前端「发布」= 未发布公告编辑时直接发布；已发布公告保留原发布时间
        elseif (($data['status'] ?? null) === 'published' && $notice->status !== NoticeStatus::PUBLISHED) {
            $fill['status'] = NoticeStatus::PUBLISHED;
            $fill['published_at'] = now();
            $fill['published_by'] = $request->user()->id;
        }

        $notice->fill($fill)->save();
        $this->syncAttachments($notice, $data['attachment_ids'] ?? null, $request->user()->id);

        return $this->ok($this->toRow($notice->refresh()->load(['creator', 'publisher']), $request->user()->id, false), '已保存');
    }

    /** DELETE /api/notices/{id} —— 连同已读回执一并清除 */
    public function destroy(Request $request, int $id): JsonResponse
    {
        if (! $this->canManage($request)) {
            return $this->fail(1002, '无权限');
        }

        $notice = Notice::findOrFail($id);
        DB::transaction(function () use ($notice) {
            NoticeRead::where('notice_id', $notice->id)->delete();
            foreach ($notice->attachments()->get() as $attachment) {
                $this->deleteUpload($attachment);
            }
            $notice->delete();
        });

        return $this->ok(null, '已删除');
    }

    /** POST /api/notices/{id}/publish —— 发布后即对普通用户可见 */
    public function publish(Request $request, int $id): JsonResponse
    {
        if (! $this->canManage($request)) {
            return $this->fail(1002, '无权限');
        }

        $notice = Notice::findOrFail($id);
        if ($notice->status === NoticeStatus::PUBLISHED) {
            return $this->fail(3001, '公告已发布');
        }

        $notice->update([
            'status' => NoticeStatus::PUBLISHED,
            'published_at' => now(),
            'published_by' => $request->user()->id,
        ]);

        return $this->ok($this->toRow($notice->refresh()->load('publisher'), $request->user()->id, false), '已发布');
    }

    /** POST /api/notices/{id}/withdraw —— 撤回后立即对普通用户不可见 */
    public function withdraw(Request $request, int $id): JsonResponse
    {
        if (! $this->canManage($request)) {
            return $this->fail(1002, '无权限');
        }

        $notice = Notice::findOrFail($id);
        if ($notice->status !== NoticeStatus::PUBLISHED) {
            return $this->fail(3001, '公告未发布，无法撤回');
        }

        // 保留 published_at / published_by 作为发布历史，仅改状态控制可见性
        $notice->update(['status' => NoticeStatus::WITHDRAWN]);

        return $this->ok($this->toRow($notice->refresh()->load('publisher'), $request->user()->id, false), '已撤回');
    }

    /** POST /api/notices/{id}/pin —— 列表置顶开关：只改 is_pinned，不动发布状态 */
    public function pin(Request $request, int $id): JsonResponse
    {
        if (! $this->canManage($request)) {
            return $this->fail(1002, '无权限');
        }

        $notice = Notice::findOrFail($id);
        $data = $request->validate([
            'is_pinned' => ['required', 'boolean'],
        ]);
        $notice->update(['is_pinned' => (bool) $data['is_pinned']]);

        return $this->ok($this->toRow($notice->refresh()->load(['creator', 'publisher']), $request->user()->id, false), '已更新置顶');
    }

    // —— 内部方法 ——

    private function validateData(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'content' => ['required', 'string'],
            'is_pinned' => ['nullable', 'boolean'],
            'status' => ['nullable', 'string', 'in:draft,published'],
            'attachment_ids' => ['nullable', 'array', 'max:20'],
            'attachment_ids.*' => ['integer'],
        ], [
            'title.required' => '请输入公告标题',
            'title.max' => '标题最多 150 个字符',
            'content.required' => '请输入公告内容',
        ]);
    }

    private function canManage(Request $request): bool
    {
        return $request->user()->hasMenu('notice');
    }

    private function canView(Request $request, Notice $notice): bool
    {
        return $notice->status === NoticeStatus::PUBLISHED || $this->canManage($request);
    }

    private function markRead(Notice $notice, int $userId): void
    {
        DB::table('notice_reads')->insertOrIgnore([
            'notice_id' => $notice->id, 'user_id' => $userId, 'read_at' => now(),
        ]);
    }

    private function toRow(Notice $notice, int $userId, ?bool $isRead = null): array
    {
        $isRead ??= $notice->relationLoaded('reads')
            ? $notice->reads->contains(fn (NoticeRead $r) => (int) $r->user_id === $userId)
            : NoticeRead::where('notice_id', $notice->id)->where('user_id', $userId)->exists();

        return [
            'id' => $notice->id,
            'title' => $notice->title,
            'content' => $notice->content,
            'content_summary' => mb_strimwidth(trim(preg_replace('/\s+/u', ' ', strip_tags((string) $notice->content))), 0, 80, '…'),
            'status' => $notice->status?->value,
            'status_label' => $notice->status?->label(),
            'status_tag' => $notice->status?->tagType(),
            'is_pinned' => (bool) $notice->is_pinned,
            'published_at' => $notice->published_at?->format('Y-m-d H:i'),
            'published_by' => $notice->published_by,
            'published_by_name' => $notice->publisher?->username,
            'created_by' => $notice->created_by,
            'created_by_name' => $notice->creator?->username,
            'is_read' => (bool) $isRead,
            'created_at' => $notice->created_at?->format('Y-m-d H:i'),
            'updated_at' => $notice->updated_at?->format('Y-m-d H:i'),
            'attachments' => $notice->attachments()->orderBy('id')->get()
                ->map(fn (Attachment $a) => $this->attachmentRow($a, $notice->id))->all(),
        ];
    }

    /** 文件落 Storage local/notices/ 并建附件记录（related_id=0 表示待挂接） */
    private function storeUpload(UploadedFile $file, int $userId): Attachment
    {
        return Attachment::create([
            'related_type' => 'notice',
            'related_id' => 0,
            'path' => $file->store('notices', 'local'),
            'original_name' => $file->getClientOriginalName(),
            'size' => $file->getSize(),
            'uploader_id' => $userId,
        ]);
    }

    /** 同步附件：传 null 保持不变；传数组则全量替换，移除的附件记录和文件一起清理 */
    private function syncAttachments(Notice $notice, ?array $attachmentIds, int $userId): void
    {
        if ($attachmentIds === null) {
            return;
        }
        $ids = array_values(array_unique(array_map('intval', $attachmentIds)));
        $existing = $notice->attachments()->get()->keyBy('id');
        $kept = [];
        foreach ($ids as $id) {
            if ($id <= 0 || isset($kept[$id])) {
                continue;
            }
            if (isset($existing[$id])) {
                $kept[$id] = $existing[$id];
                continue;
            }
            $pending = Attachment::where('id', $id)
                ->where('uploader_id', $userId)
                ->where('related_type', 'notice')
                ->where('related_id', 0)
                ->first();
            if ($pending) {
                $pending->update(['related_id' => $notice->id]);
                $kept[$id] = $pending;
            }
        }
        foreach ($existing as $id => $attachment) {
            if (! isset($kept[$id])) {
                $this->deleteUpload($attachment);
            }
        }
    }

    private function deleteUpload(?Attachment $attachment): void
    {
        if (! $attachment) {
            return;
        }
        if ($attachment->path && Storage::disk('local')->exists($attachment->path)) {
            Storage::disk('local')->delete($attachment->path);
        }
        $attachment->delete();
    }

    private function attachmentRow(Attachment $attachment, ?int $noticeId = null): array
    {
        return [
            'id' => $attachment->id,
            'name' => $attachment->original_name,
            'size' => $attachment->size,
            'url' => $noticeId ? "/api/notices/{$noticeId}/attachments/{$attachment->id}/download" : null,
        ];
    }

    private function attachmentMime(string $ext): string
    {
        return match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            'bmp' => 'image/bmp',
            'pdf' => 'application/pdf',
            'doc' => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xls' => 'application/vnd.ms-excel',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'ppt' => 'application/vnd.ms-powerpoint',
            'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'txt', 'csv' => 'text/plain; charset=utf-8',
            'zip' => 'application/zip',
            'rar' => 'application/x-rar-compressed',
            '7z' => 'application/x-7z-compressed',
            default => 'application/octet-stream',
        };
    }
}
