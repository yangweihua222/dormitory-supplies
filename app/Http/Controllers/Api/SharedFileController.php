<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SharedFile;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * 共享空间（/shared-files）：全员可看全部人上传的文件，编辑/删除限本人或管理员。
 * 支持图片 / 视频 / 文档 / 压缩包，视频预览支持 Range 断点播放。
 */
class SharedFileController extends Controller
{
    use ApiResponse;

    /** 扩展名 → 类型；每类独立大小上限（KB） */
    private const TYPES = [
        'image'    => ['ext' => ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp'], 'max' => 10240],
        'video'    => ['ext' => ['mp4', 'webm', 'mov', 'm4v', 'ogg'], 'max' => 102400],
        'document' => ['ext' => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv', 'rtf'], 'max' => 20480],
        'archive'  => ['ext' => ['zip', 'rar', '7z', 'tar', 'gz'], 'max' => 51200],
    ];

    /** GET /api/shared-files —— 全员可见全部，按上传时间倒序 */
    public function index(Request $request): JsonResponse
    {
        $query = SharedFile::with('uploader');
        $type = $request->input('file_type');
        if ($type && array_key_exists($type, self::TYPES)) {
            $query->where('file_type', $type);
        }
        $paginator = $query->orderByDesc('created_at')->orderByDesc('id')
            ->paginate((int) $request->input('pageSize', 20));

        $paginator->setCollection($paginator->getCollection()->map(fn (SharedFile $f) => $this->toRow($f)));

        return $this->page($paginator);
    }

    /** POST /api/shared-files —— 上传单个文件 */
    public function store(Request $request): JsonResponse
    {
        $file = $request->file('file');
        if (! $file instanceof UploadedFile || ! $file->isValid()) {
            return $this->fail(3001, '请选择要上传的文件');
        }

        $ext = strtolower($file->getClientOriginalExtension());
        $type = $this->typeOfExt($ext);
        if (! $type) {
            return $this->fail(3001, '不支持的文件格式，仅支持图片、视频、文档与压缩包');
        }

        $request->validate([
            'title' => ['nullable', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:500'],
            'file' => ['required', 'file', 'mimes:'.implode(',', self::TYPES[$type]['ext']), 'max:'.self::TYPES[$type]['max']],
        ], [
            'file.mimes' => '文件格式与扩展名不匹配或不受支持',
            'file.max' => '文件超过该类大小上限（图片 10MB / 文档 20MB / 压缩包 50MB / 视频 100MB）',
        ]);

        $path = $file->store('shared_files/'.now()->format('Ym'), 'local');
        $row = SharedFile::create([
            'uploader_id' => $request->user()->id,
            'title' => $request->input('title') ?: Str::limit($file->getClientOriginalName(), 150, ''),
            'original_name' => $file->getClientOriginalName(),
            'file_type' => $type,
            'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
            'size' => $file->getSize(),
            'path' => $path,
            'description' => $request->input('description'),
        ]);

        return $this->ok($this->toRow($row->load('uploader')), '上传成功');
    }

    /** PUT /api/shared-files/{id} —— 编辑标题/备注，限本人或管理员 */
    public function update(Request $request, int $id): JsonResponse
    {
        $row = SharedFile::find($id);
        if (! $row) {
            return $this->fail(3001, '文件不存在', 404);
        }
        if (! $this->canManage($request, $row)) {
            return $this->fail(1002, '无权限');
        }

        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:500'],
        ], [
            'title.required' => '请输入标题',
            'title.max' => '标题最多 150 个字符',
        ]);

        $row->fill(['title' => $data['title'], 'description' => $data['description'] ?? null])->save();

        return $this->ok($this->toRow($row->load('uploader')), '已保存');
    }

    /** DELETE /api/shared-files/{id} —— 限本人或管理员，同时清理物理文件 */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $row = SharedFile::find($id);
        if (! $row) {
            return $this->fail(3001, '文件不存在', 404);
        }
        if (! $this->canManage($request, $row)) {
            return $this->fail(1002, '无权限');
        }

        if ($row->path && Storage::disk('local')->exists($row->path)) {
            Storage::disk('local')->delete($row->path);
        }
        $row->delete();

        return $this->ok(null, '已删除');
    }

    /** GET /api/shared-files/{id}/preview —— 图片/视频/PDF inline，视频支持 Range；其余附件下载 */
    public function preview(Request $request, int $id)
    {
        return $this->serve($request, $id, true);
    }

    /** GET /api/shared-files/{id}/download —— 强制附件下载 */
    public function download(Request $request, int $id)
    {
        return $this->serve($request, $id, false);
    }

    // —— 内部方法 ——

    private function typeOfExt(string $ext): ?string
    {
        foreach (self::TYPES as $type => $cfg) {
            if (in_array($ext, $cfg['ext'], true)) {
                return $type;
            }
        }

        return null;
    }

    private function canManage(Request $request, SharedFile $row): bool
    {
        $user = $request->user();

        return $user->isAdmin() || (int) $row->uploader_id === (int) $user->id;
    }

    private function serve(Request $request, int $id, bool $preview)
    {
        $row = SharedFile::find($id);
        if (! $row) {
            return $this->fail(3001, '文件不存在', 404);
        }
        if (! $row->path || ! Storage::disk('local')->exists($row->path)) {
            return $this->fail(3001, '文件已丢失', 404);
        }

        $fullPath = Storage::disk('local')->path($row->path);
        $size = filesize($fullPath) ?: 0;
        $ext = strtolower(pathinfo($row->original_name, PATHINFO_EXTENSION));
        $mime = $this->mimeOf($ext, $row->file_type, $row->mime_type);

        // inline 仅限图片 / 视频 / PDF；其余文档（doc/docx/zip 等）统一下载，防止浏览器误渲染
        $inline = $preview && ($row->file_type === 'image' || $row->file_type === 'video' || $ext === 'pdf');
        $disposition = ($inline ? 'inline' : 'attachment')."; filename*=UTF-8''".rawurlencode($row->original_name);
        $headers = [
            'Content-Type' => $mime,
            'Content-Disposition' => $disposition,
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];

        // Range 断点播放（视频拖动进度条必需）
        $range = $request->header('Range');
        if ($inline && $range && preg_match('/bytes=(\d*)-(\d*)/', $range, $m)) {
            $start = $m[1] === '' ? max(0, $size - (int) ($m[2] ?: $size)) : (int) $m[1];
            $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
            if ($start > $end || $start >= $size) {
                return response('', 416)->header('Content-Range', "bytes */{$size}");
            }
            $length = $end - $start + 1;

            return response()->stream(function () use ($fullPath, $start, $length) {
                $fp = fopen($fullPath, 'rb');
                fseek($fp, $start);
                $remaining = $length;
                while ($remaining > 0 && ! feof($fp)) {
                    $chunk = fread($fp, min(65536, $remaining));
                    echo $chunk;
                    $remaining -= strlen($chunk);
                }
                fclose($fp);
            }, 206, $headers + [
                'Content-Length' => $length,
                'Content-Range' => "bytes {$start}-{$end}/{$size}",
            ]);
        }

        return response()->stream(function () use ($fullPath) {
            readfile($fullPath);
        }, 200, $headers + ['Content-Length' => $size]);
    }

    private function mimeOf(string $ext, string $fileType, ?string $fallback): string
    {
        $map = [
            'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
            'webp' => 'image/webp', 'gif' => 'image/gif', 'bmp' => 'image/bmp',
            'mp4' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime',
            'm4v' => 'video/x-m4v', 'ogg' => 'video/ogg',
            'pdf' => 'application/pdf',
        ];

        return $map[$ext] ?? match ($fileType) {
            'image' => $fallback ?: 'image/jpeg',
            'video' => $fallback ?: 'video/mp4',
            default => 'application/octet-stream',
        };
    }

    private function toRow(SharedFile $f): array
    {
        return [
            'id' => $f->id,
            'uploader_id' => $f->uploader_id,
            'uploader_name' => $f->uploader?->username,
            'title' => $f->title,
            'original_name' => $f->original_name,
            'file_type' => $f->file_type,
            'file_type_label' => ['image' => '图片', 'video' => '视频', 'document' => '文档', 'archive' => '压缩包'][$f->file_type] ?? '文件',
            'size' => $f->size,
            'description' => $f->description,
            'preview_url' => '/api/shared-files/'.$f->id.'/preview',
            'download_url' => '/api/shared-files/'.$f->id.'/download',
            'created_at' => $f->created_at?->format('Y-m-d H:i'),
            'updated_at' => $f->updated_at?->format('Y-m-d H:i'),
        ];
    }
}
