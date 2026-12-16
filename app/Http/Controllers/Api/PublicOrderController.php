<?php

namespace App\Http\Controllers\Api;

use App\Enums\Identity;
use App\Http\Controllers\Controller;
use App\Models\PublicOrderRecord;
use App\Models\User;
use App\Support\ApiResponse;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 公共秩序巡查：每个内保人员每天一条，早/中/晚三次勾选。
 * - 补生成：进入页面时按当前用户补齐缺失日期（幂等），不做服务器定时任务。
 * - 数据范围：内保/工作人员只看本人；管理员、主管看全部。
 */
class PublicOrderController extends Controller
{
    use ApiResponse;

    /** 补生成时最多回填天数（防止长期不登录一次生成过多） */
    private const MAX_BACKFILL_DAYS = 30;

    /**
     * GET /api/public-order-records 列表（进入页面先补生成）。
     * 筛选：user_id（管理员）/ date_from / date_to / status(done|pending)。
     */
    public function index(Request $request): JsonResponse
    {
        // 只有内保人员进入页面才补生成自己的记录；管理员/主管只查看，不生成
        if ($request->user()->identity === Identity::Security) {
            $this->ensureRecords($request->user());
        }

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

    /**
     * 补生成：首次进入只建今天；之后从「最后一条记录次日」补到今天，最多 30 天。
     * 全部以未勾选状态生成，绝不替内保人员自动打勾。
     */
    private function ensureRecords($user): void
    {
        $today = Carbon::today();
        $lastDate = PublicOrderRecord::where('user_id', $user->id)
            ->max('record_date');

        if ($lastDate === null) {
            $this->createFor($user, $today);
            return;
        }

        $cursor = Carbon::parse($lastDate)->addDay();
        $created = 0;
        while ($cursor->lte($today) && $created < self::MAX_BACKFILL_DAYS) {
            $this->createFor($user, $cursor->copy());
            $created++;
            $cursor->addDay();
        }
    }

    private function createFor($user, Carbon $date): void
    {
        PublicOrderRecord::firstOrCreate(
            ['user_id' => $user->id, 'record_date' => $date->toDateString()],
            [
                'morning' => false,
                'noon' => false,
                'evening' => false,
                'created_by' => $user->id,
            ]
        );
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
