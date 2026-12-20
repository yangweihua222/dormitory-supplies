<?php

namespace App\Http\Controllers\Api;

use App\Enums\AssetStatus;
use App\Enums\FurnitureType;
use App\Enums\ScrapReason;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Support\ApiResponse;
use App\Support\ExportsExcel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 资产台账：一张 assets 表用 status 区分库存/在用/报废。
 * 三视图都读这张表；库存/报废统计按类型实时聚合；入库/领用/退库是状态切换，不生成单据。
 */
class AssetController extends Controller
{
    use ApiResponse, ExportsExcel;

    /** GET /api/assets 列表（status 必填；筛选 asset_name/asset_no/location/manager/keyword） */
    public function index(Request $request): JsonResponse
    {
        $query = Asset::query();
        $this->applyFilters($query, $request);
        $paginator = $query->orderBy('location')->orderByDesc('id')
            ->paginate((int) $request->input('pageSize', 10));
        $paginator->setCollection($paginator->getCollection()->map(fn ($a) => $this->toRow($a)));

        return $this->page($paginator);
    }

    /** GET /api/assets/summary 按类型聚合数量（库存/报废统计视图，对应文件2/3） */
    public function summary(Request $request): JsonResponse
    {
        $status = $request->input('status', AssetStatus::STOCK->value);
        $query = Asset::query()->where('status', $status);
        if ($kw = trim((string) $request->input('asset_name', ''))) {
            $query->where('asset_name', 'like', "%{$kw}%");
        }
        $rows = $query->selectRaw('asset_name, COUNT(*) AS qty')
            ->groupBy('asset_name')->orderByDesc('qty')->get()
            ->map(fn ($r) => ['asset_name' => $r->asset_name, 'qty' => (int) $r->qty])->all();

        return $this->ok($rows);
    }

    /** GET /api/assets/options 字典（登录即可） */
    public function options(): JsonResponse
    {
        return $this->ok([
            'statuses' => AssetStatus::options(),
            'furnitureTypes' => FurnitureType::options(),
            'useStatuses' => [['value' => '在用', 'label' => '在用'], ['value' => '存储', 'label' => '存储']],
            'scrapReasons' => ScrapReason::options(),
        ]);
    }

    /** POST /api/assets 入库登记（status 强制 stock） */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(), $this->messages());
        $data['status'] = AssetStatus::STOCK->value;
        $row = Asset::create($data);

        return $this->ok($this->toRow($row), '已入库');
    }

    /** PUT /api/assets/{asset} 编辑（不改 status，状态靠动作切换） */
    public function update(Request $request, Asset $asset): JsonResponse
    {
        $data = $request->validate($this->rules(), $this->messages());
        unset($data['status']);
        $asset->update($data);

        return $this->ok($this->toRow($asset->refresh()), '已保存');
    }

    /** POST /api/assets/{asset}/use 领用：库存 → 在用（填房间/管理人/使用状态） */
    public function use(Request $request, Asset $asset): JsonResponse
    {
        if ($asset->status !== AssetStatus::STOCK) {
            return $this->fail(2003, '只有库存资产可以领用');
        }
        $data = $request->validate([
            'location' => ['required', 'string', 'max:100'],
            'manager' => ['nullable', 'string', 'max:100'],
            'use_status' => ['nullable', 'in:在用,存储'],
        ], ['location.required' => '请填写使用地点']);
        $asset->update([
            'status' => AssetStatus::IN_USE->value,
            'location' => $data['location'],
            'manager' => $data['manager'] ?? null,
            'use_status' => $data['use_status'] ?? '在用',
        ]);

        return $this->ok($this->toRow($asset->refresh()), '已领用');
    }

    /** POST /api/assets/{asset}/return 退库：在用 → 库存（清空房间/管理人/使用状态） */
    public function returnToStock(Asset $asset): JsonResponse
    {
        if ($asset->status !== AssetStatus::IN_USE) {
            return $this->fail(2003, '只有在用资产可以退库');
        }
        $asset->update([
            'status' => AssetStatus::STOCK->value,
            'location' => null,
            'manager' => null,
            'use_status' => null,
        ]);

        return $this->ok($this->toRow($asset->refresh()), '已退库');
    }

    /** DELETE /api/assets/{asset} 删除 */
    public function destroy(Asset $asset): JsonResponse
    {
        $asset->delete();

        return $this->ok(null, '已删除');
    }

    /** GET /api/assets/export 导出 xlsx（跟随当前筛选，按状态给出对应列） */
    public function export(Request $request)
    {
        $query = Asset::query();
        $this->applyFilters($query, $request);
        $rows = $query->orderBy('location')->orderByDesc('id')->get()->map(fn ($a) => $this->exportRow($a))->all();
        $headers = $this->exportHeaders($request->input('status', ''));

        return $this->xlsxDownload('资产台账导出', $headers, $rows);
    }

    private function applyFilters($query, Request $request): void
    {
        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }
        if ($name = trim((string) $request->input('asset_name', ''))) {
            $query->where('asset_name', 'like', "%{$name}%");
        }
        if ($no = trim((string) $request->input('asset_no', ''))) {
            $query->where('asset_no', 'like', "%{$no}%");
        }
        if ($loc = trim((string) $request->input('location', ''))) {
            $query->where('location', 'like', "%{$loc}%");
        }
        if ($mgr = trim((string) $request->input('manager', ''))) {
            $query->where('manager', 'like', "%{$mgr}%");
        }
        if ($kw = trim((string) $request->input('keyword', ''))) {
            $query->where(function ($q) use ($kw) {
                $q->where('asset_name', 'like', "%{$kw}%")
                    ->orWhere('asset_no', 'like', "%{$kw}%")
                    ->orWhere('location', 'like', "%{$kw}%")
                    ->orWhere('manager', 'like', "%{$kw}%")
                    ->orWhere('remark', 'like', "%{$kw}%");
            });
        }
    }

    private function rules(): array
    {
        return [
            'asset_no' => ['nullable', 'string', 'max:100'],
            'asset_name' => ['required', 'string', 'max:100'],
            'spec_model' => ['nullable', 'string', 'max:100'],
            'unit_price' => ['nullable', 'numeric', 'min:0'],
            'purchase_date' => ['nullable', 'string', 'max:30'],
            'use_status' => ['nullable', 'in:在用,存储'],
            'location' => ['nullable', 'string', 'max:100'],
            'manager' => ['nullable', 'string', 'max:100'],
            'scrap_reason' => ['nullable', 'in:over_age,unsafe,obsolete,useless'],
            'remark' => ['nullable', 'string', 'max:1000'],
        ];
    }

    private function messages(): array
    {
        return ['asset_name.required' => '请填写资产名称/家具类型'];
    }

    private function exportHeaders(string $status): array
    {
        if ($status === AssetStatus::IN_USE->value) {
            return ['使用地点', '资产名称', '资产编号', '购置年限', '使用状态', '管理人', '备注'];
        }

        return ['家具类型', '资产编号', '规格型号', '单价', '购置年限', '报废原因', '备注'];
    }

    private function exportRow(Asset $a): array
    {
        if ($a->status === AssetStatus::IN_USE) {
            return [
                $a->location ?? '', $a->asset_name, $a->asset_no ?? '', $a->purchase_date ?? '',
                $a->use_status ?? '', $a->manager ?? '', $a->remark ?? '',
            ];
        }

        return [
            $a->asset_name, $a->asset_no ?? '', $a->spec_model ?? '',
            $a->unit_price ?? '', $a->purchase_date ?? '',
            $a->scrap_reason?->label() ?? '', $a->remark ?? '',
        ];
    }

    private function toRow(Asset $a): array
    {
        return array_merge($a->toArray(), [
            'status_label' => $a->status->label(),
            'status_tag' => $a->status->tagType(),
            'scrap_reason_label' => $a->scrap_reason?->label(),
        ]);
    }
}
