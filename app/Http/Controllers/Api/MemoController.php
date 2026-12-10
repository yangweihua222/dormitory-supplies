<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PersonalMemo;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/** 个人备忘（/me/memos）：严格本人隔离，置顶优先 */
class MemoController extends Controller
{
    use ApiResponse;

    /** GET /api/me/memos */
    public function index(Request $request): JsonResponse
    {
        if (! Schema::hasTable('personal_memos')) {
            return $this->ok(['list' => [], 'total' => 0, 'page' => 1, 'pageSize' => 10]);
        }
        $paginator = PersonalMemo::where('user_id', $request->user()->id)
            ->orderByDesc('is_pinned')
            ->orderByDesc('updated_at')
            ->paginate((int) $request->input('pageSize', 10));

        $paginator->setCollection($paginator->getCollection()->map(fn (PersonalMemo $m) => $this->toRow($m)));

        return $this->page($paginator);
    }

    /** POST /api/me/memos */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validateData($request);

        $memo = PersonalMemo::create([
            'user_id' => $request->user()->id,
            'title' => $data['title'],
            'content' => $data['content'],
            'is_pinned' => (bool) ($data['is_pinned'] ?? false),
        ]);

        return $this->ok($this->toRow($memo), '已创建');
    }

    /** PUT /api/me/memos/{id} */
    public function update(Request $request, int $id): JsonResponse
    {
        $memo = PersonalMemo::where('id', $id)->where('user_id', $request->user()->id)->first();
        if (! $memo) {
            return $this->fail(1002, '无权限');
        }

        $data = $this->validateData($request);
        $memo->fill([
            'title' => $data['title'],
            'content' => $data['content'],
            'is_pinned' => (bool) ($data['is_pinned'] ?? false),
        ])->save();

        return $this->ok($this->toRow($memo->refresh()), '已保存');
    }

    /** DELETE /api/me/memos/{id} */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $memo = PersonalMemo::where('id', $id)->where('user_id', $request->user()->id)->first();
        if (! $memo) {
            return $this->fail(1002, '无权限');
        }

        $memo->delete();

        return $this->ok(null, '已删除');
    }

    private function validateData(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:100'],
            'content' => ['required', 'string'],
            'is_pinned' => ['nullable', 'boolean'],
        ], [
            'title.required' => '请输入标题',
            'title.max' => '标题最多 100 个字符',
            'content.required' => '请输入内容',
        ]);
    }

    private function toRow(PersonalMemo $memo): array
    {
        return [
            'id' => $memo->id,
            'user_id' => $memo->user_id,
            'title' => $memo->title,
            'content' => $memo->content,
            'is_pinned' => (bool) $memo->is_pinned,
            'created_at' => $memo->created_at?->format('Y-m-d H:i'),
            'updated_at' => $memo->updated_at?->format('Y-m-d H:i'),
        ];
    }
}
