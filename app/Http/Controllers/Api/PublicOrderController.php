<?php

namespace App\Http\Controllers\Api;

use App\Enums\Identity;
use App\Http\Controllers\Controller;
use App\Models\PublicOrderRecord;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 公共秩序巡查：每个内保人员每天一条，早/中/晚三次勾选。
 * - 记录由每日 06:00 定时命令统一生成，页面查询不写数据、不依赖内保登录。
 * - 数据范围：内保/工作人员只看本人；管理员、主管看全部。
 */
class PublicOrderController extends Controller
{
    use ApiResponse;

    /**
     * GET /api/public-order-records 列表。
     * 筛选：user_id（管理员）/ date_from / date_to / status(done|pending)。
     */
    public function index(Request $request): JsonResponse
    {
        $query = PublicOrderRecord::query()->with('user');

        if (! $this->canSeeAll($request->user())) {
            $query->where('user_id', $request->user()->id);
        } elseif ($userId = $request->input('user_id')) {
            $query->where('user_id', $userId);
        }
        if ($from = $request->input('date_from')) {
            $query->whereDate('record_date', '>=', $from);
        }
        if ($to = $request->input('date_to')) {
            $query->whereDate('record_date', '<=', $to);
        }

        $records = $query->orderByDesc('record_date')->orderByDesc('id')
            ->get()->map(fn ($r) => $this->toRow($r));

        $status = $request->input('status');
        if ($status === 'done' || $status === 'pending') {
            $records = $records->filter(fn ($r) => $r['status'] === $status)->values();
        }

        $total = $records->count();
        // 兼容旧调用：不传 pageSize 时返回全量；传了才分页（status 为派生值，先筛后分页）
        $pageSize = (int) $request->input('pageSize', 0);
        if ($pageSize > 0) {
            $page = max(1, (int) $request->input('page', 1));
            $records = $records->slice(($page - 1) * $pageSize, $pageSize)->values();
        }

        return $this->ok([
            'list' => $records,
            'total' => $total,
            'security_users' => $this->securityUsers(),
            'can_see_all' => $this->canSeeAll($request->user()),
        ]);
    }

    /** GET /api/public-order-records/options 内保人员下拉（登录即可） */
    public function options(): JsonResponse
    {
        return $this->ok(['security_users' => $this->securityUsers()]);
    }

    /**
     * PUT /api/public-order-records/{record} 勾选/取消早中晚巡。
     * 仅本人可改；管理员/主管可改全部。系统不自动勾选，只记操作人和时间。
     */
    public function update(Request $request, PublicOrderRecord $record): JsonResponse
    {
        $user = $request->user();
        if (! $user->isAdmin() && ! $this->canSeeAll($user) && $record->user_id !== $user->id) {
            return $this->fail(1002, '只能修改本人巡查记录');
        }

        $data = $request->validate([
            'morning' => ['sometimes', 'boolean'],
            'noon' => ['sometimes', 'boolean'],
            'evening' => ['sometimes', 'boolean'],
        ]);

        $record->fill(array_intersect_key($data, array_flip(['morning', 'noon', 'evening'])))->save();

        return $this->ok($this->toRow($record->refresh()), '已保存');
    }

    /** staff / 内保人员只看本人；管理员、主管看全部（与全局数据权限口径一致） */
    private function canSeeAll($user): bool
    {
        return in_array($user->identity, [Identity::Admin, Identity::Supervisor], true);
    }

    /** 内保人员下拉：identity=security 的用户 */
    private function securityUsers(): array
    {
        return User::where('identity', Identity::Security->value)
            ->orderBy('employee_no')->get(['id', 'username', 'employee_no'])
            ->map(fn ($u) => ['id' => $u->id, 'name' => $u->username, 'employee_no' => $u->employee_no])
            ->all();
    }

    private function toRow(PublicOrderRecord $r): array
    {
        return [
            'id' => $r->id,
            'user_id' => $r->user_id,
            'user_name' => $r->user?->username,
            'employee_no' => $r->user?->employee_no,
            'record_date' => $r->record_date?->format('Y-m-d'),
            'morning' => (bool) $r->morning,
            'noon' => (bool) $r->noon,
            'evening' => (bool) $r->evening,
            'status' => $r->isDone() ? 'done' : 'pending',
            'status_label' => $r->statusLabel(),
            'updated_at' => $r->updated_at?->format('Y-m-d H:i'),
        ];
    }
}
