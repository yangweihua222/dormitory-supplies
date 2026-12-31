<?php

namespace App\Http\Controllers\Api;

use App\Enums\EnvCleaningStatus;
use App\Enums\RepairFollowType;
use App\Http\Controllers\Controller;
use App\Models\RepairFollow;
use App\Support\ApiResponse;
use App\Support\ExportsExcel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 维修跟修：旗杆维护 / 设施改造，一张表用类型区分；检修时间登记时自动取系统时间 */
class RepairFollowController extends Controller
{
    use ApiResponse, ExportsExcel;

    /** 时间维度数据权限与设施报修一致：工作人员/内保仅看近 3 天，管理员/主管看全部历史 */
    private function applyDateScope($query, Request $request): void
    {
        if (! $request->user()->canSeeFullHistory()) {
            $query->where('check_at', '>=', now()->subDays(2)->startOfDay())
                // 工作人员不展示已完成的跟修记录（2026-12-31）
                ->where('status', '!=', EnvCleaningStatus::DONE->value);
        }
    }

    /** GET /api/repair-follows 列表（筛选：type/status/日期/关键词） */
    public function index(Request $request): JsonResponse
    {
        $query = RepairFollow::with('reporter');
        $this->applyDateScope($query, $request);
        $this->applyFilters($query, $request);
        $paginator = $query->orderByDesc('check_at')->orderByDesc('id')
            ->paginate((int) $request->input('pageSize', 10));
        $paginator->setCollection($paginator->getCollection()->map(fn ($r) => $this->toRow($r)));

        return $this->page($paginator);
    }

    /** GET /api/repair-follows/options 字典（登录即可） */
    public function options(): JsonResponse
    {
        return $this->ok([
            'types' => RepairFollowType::options(),
            'statuses' => EnvCleaningStatus::options(),
            'yesNo' => [['value' => 'yes', 'label' => '是'], ['value' => 'no', 'label' => '否']],
        ]);
    }

    /** POST /api/repair-follows 登记（check_at 自动取系统时间） */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(), $this->messages());
        $data['check_at'] = now();
        $data['reporter_id'] = $request->user()->id;
        $row = RepairFollow::create($data);

        return $this->ok($this->toRow($row->load('reporter')), '已登记');
    }

    /** PUT /api/repair-follows/{repairFollow} 编辑（check_at 不变；2026-12-31：仅填报人本人或管理员/主管） */
    public function update(Request $request, RepairFollow $repairFollow): JsonResponse
    {
        $user = $request->user();
        if (! $user->canSeeFullHistory() && (int) $repairFollow->reporter_id !== (int) $user->id) {
            return $this->fail(1002, '只能编辑自己填报的跟修记录');
        }
        $data = $request->validate($this->rules(), $this->messages());
        unset($data['check_at']);
        $repairFollow->update($data);

        return $this->ok($this->toRow($repairFollow->refresh()->load('reporter')), '已保存');
    }

    /** DELETE /api/repair-follows/{repairFollow} 删除（2026-12-31：仅填报人本人或管理员/主管） */
    public function destroy(Request $request, RepairFollow $repairFollow): JsonResponse
    {
        $user = $request->user();
        if (! $user->canSeeFullHistory() && (int) $repairFollow->reporter_id !== (int) $user->id) {
            return $this->fail(1002, '只能删除自己填报的跟修记录');
        }
        $repairFollow->delete();

        return $this->ok(null, '已删除');
    }

    /** GET /api/repair-follows/export 导出 xlsx（跟随当前筛选） */
    public function export(Request $request)
    {
        $query = RepairFollow::with('reporter');
        $this->applyDateScope($query, $request);
        $this->applyFilters($query, $request);
        $rows = $query->orderByDesc('check_at')->orderByDesc('id')->get()->map(fn ($r) => [
            $r->check_at?->format('Y-m-d H:i:s'),
            $r->type->label(),
            $r->maintain_content ?? '',
            $r->maintain_unit ?? '',
            $r->maintain_cost ?? '',
            $r->location ?? '',
            $r->problem_desc ?? '',
            $r->submitted === 'yes' ? '是' : ($r->submitted === 'no' ? '否' : ''),
            $r->approved === 'yes' ? '是' : ($r->approved === 'no' ? '否' : ''),
            $r->status->label(),
            $r->reporter?->username ?? '',
            $r->remark ?? '',
        ])->all();

        return $this->xlsxDownload('维修跟修导出', [
            '检修时间', '类型', '维护内容', '维护单位', '维护费用',
            '改造地点', '问题描述', '是否提交申请', '申请是否已通过', '状态', '填报人', '备注',
        ], $rows);
    }

    private function applyFilters($query, Request $request): void
    {
        if ($type = $request->input('type')) {
            $query->where('type', $type);
        }
        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }
        if ($date = $request->input('date')) {
            $query->whereDate('check_at', $date);
        }
        if ($kw = trim((string) $request->input('keyword', ''))) {
            $query->where(function ($q) use ($kw) {
                $q->where('maintain_content', 'like', "%{$kw}%")
                    ->orWhere('maintain_unit', 'like', "%{$kw}%")
                    ->orWhere('location', 'like', "%{$kw}%")
                    ->orWhere('problem_desc', 'like', "%{$kw}%")
                    ->orWhere('remark', 'like', "%{$kw}%");
            });
        }
    }

    private function rules(): array
    {
        return [
            'type' => ['required', 'in:pole,facility'],
            'maintain_content' => ['nullable', 'string', 'max:500'],
            'maintain_unit' => ['nullable', 'string', 'max:100'],
            'maintain_cost' => ['nullable', 'numeric', 'min:0'],
            'location' => ['nullable', 'string', 'max:100'],
            'problem_desc' => ['nullable', 'string', 'max:1000'],
            'submitted' => ['nullable', 'in:yes,no'],
            'approved' => ['nullable', 'in:yes,no'],
            'status' => ['required', 'in:pending,done'],
            'remark' => ['nullable', 'string', 'max:1000'],
        ];
    }

    private function messages(): array
    {
        return [
            'type.required' => '请选择类型',
            'status.required' => '请选择状态',
        ];
    }

    private function toRow(RepairFollow $row): array
    {
        return array_merge($row->toArray(), [
            'type_label' => $row->type->label(),
            'status_label' => $row->status->label(),
            'status_tag' => $row->status->tagType(),
            'reporter' => $row->reporter?->username,
        ]);
    }
}
