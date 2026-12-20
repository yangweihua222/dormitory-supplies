<?php

namespace App\Http\Controllers\Api;

use App\Enums\AssetStatus;
use App\Enums\ScrapReason;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\ScrapApplication;
use App\Support\ApiResponse;
use App\Support\ExportsExcel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 报废审批单：表头+明细(JSON)+签字区，对应文件4打印版。
 * 是动作凭证，不是资产状态；提交时把明细里带了 asset_id 的系统资产 status 改为报废。
 */
class ScrapApplicationController extends Controller
{
    use ApiResponse, ExportsExcel;

    /** GET /api/scrap-applications 列表（筛选 applicant/日期/关键词） */
    public function index(Request $request): JsonResponse
    {
        $query = ScrapApplication::query();
        $this->applyFilters($query, $request);
        $paginator = $query->orderByDesc('apply_date')->orderByDesc('id')
            ->paginate((int) $request->input('pageSize', 10));
        $paginator->setCollection($paginator->getCollection()->map(fn ($s) => $this->toRow($s)));

        return $this->page($paginator);
    }

    /** GET /api/scrap-applications/options 字典（登录即可） */
    public function options(): JsonResponse
    {
        return $this->ok([
            'scrapReasons' => ScrapReason::options(),
        ]);
    }

    /** POST /api/scrap-applications 新增（提交即联动资产报废） */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(), $this->messages());
        $items = $data['items'] ?? [];
        $data['items'] = $items;
        $data['total_count'] = count($items);
        $data['total_price'] = collect($items)->sum(fn ($it) => (float) ($it['unit_price'] ?? 0));
        $row = ScrapApplication::create($data);
        $this->syncAssetsScrapped($items);

        return $this->ok($this->toRow($row), '已提交');
    }

    /** GET /api/scrap-applications/{scrapApplication} 详情 */
    public function show(ScrapApplication $scrapApplication): JsonResponse
    {
        return $this->ok($this->toRow($scrapApplication));
    }

    /** PUT /api/scrap-applications/{scrapApplication} 编辑（不回退资产状态） */
    public function update(Request $request, ScrapApplication $scrapApplication): JsonResponse
    {
        $data = $request->validate($this->rules(), $this->messages());
        $items = $data['items'] ?? [];
        $data['items'] = $items;
        $data['total_count'] = count($items);
        $data['total_price'] = collect($items)->sum(fn ($it) => (float) ($it['unit_price'] ?? 0));
        $scrapApplication->update($data);
        $this->syncAssetsScrapped($items);

        return $this->ok($this->toRow($scrapApplication->refresh()), '已保存');
    }

    /** DELETE /api/scrap-applications/{scrapApplication} 删除（单据登记完即历史，不回退资产状态） */
    public function destroy(ScrapApplication $scrapApplication): JsonResponse
    {
        $scrapApplication->delete();

        return $this->ok(null, '已删除');
    }

    /** GET /api/scrap-applications/export 导出明细（对应文件4 8列） */
    public function export(Request $request)
    {
        $query = ScrapApplication::query();
        $this->applyFilters($query, $request);
        $rows = [];
        foreach ($query->orderByDesc('apply_date')->orderByDesc('id')->get() as $s) {
            foreach ($s->items ?? [] as $it) {
                $rows[] = [
                    $it['asset_no'] ?? '',
                    $it['device_name'] ?? '',
                    $it['spec_model'] ?? '',
                    $it['unit_price'] ?? '',
                    $it['purchase_date'] ?? '',
                    $this->reasonLabel($it['scrap_reason'] ?? ''),
                    $it['location'] ?? '',
                ];
            }
        }

        return $this->xlsxDownload('资产报废审批明细', [
            '资产编号', '设备名称', '规格型号', '单价', '购置年月', '报废原因', '存放地点',
        ], $rows);
    }

    /** 明细里带 asset_id 的系统资产 → status 改报废，并回写报废原因 */
    private function syncAssetsScrapped(array $items): void
    {
        foreach ($items as $it) {
            $id = $it['asset_id'] ?? null;
            if (! $id) {
                continue;
            }
            $data = ['status' => AssetStatus::SCRAPPED->value];
            if (! empty($it['scrap_reason'])) {
                $data['scrap_reason'] = $it['scrap_reason'];
            }
            Asset::whereKey($id)->update($data);
        }
    }

    private function applyFilters($query, Request $request): void
    {
        if ($applicant = trim((string) $request->input('applicant', ''))) {
            $query->where('applicant', 'like', "%{$applicant}%");
        }
        if ($date = $request->input('apply_date')) {
            $query->whereDate('apply_date', $date);
        }
        if ($kw = trim((string) $request->input('keyword', ''))) {
            $query->where(function ($q) use ($kw) {
                $q->where('applicant', 'like', "%{$kw}%")
                    ->orWhere('form_unit', 'like', "%{$kw}%");
            });
        }
    }

    private function rules(): array
    {
        return [
            'form_unit' => ['nullable', 'string', 'max:100'],
            'applicant' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:50'],
            'apply_date' => ['nullable', 'date'],
            'items' => ['nullable', 'array'],
            'items.*.asset_id' => ['nullable', 'integer'],
            'items.*.asset_no' => ['nullable', 'string', 'max:100'],
            'items.*.device_name' => ['nullable', 'string', 'max:100'],
            'items.*.spec_model' => ['nullable', 'string', 'max:100'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.purchase_date' => ['nullable', 'string', 'max:30'],
            'items.*.scrap_reason' => ['nullable', 'in:over_age,unsafe,obsolete,useless'],
            'items.*.location' => ['nullable', 'string', 'max:100'],
            'signer_applicant' => ['nullable', 'string', 'max:100'],
            'date_applicant' => ['nullable', 'string', 'max:30'],
            'signer_unit_head' => ['nullable', 'string', 'max:100'],
            'date_unit_head' => ['nullable', 'string', 'max:30'],
            'signer_second_unit' => ['nullable', 'string', 'max:100'],
            'date_second_unit' => ['nullable', 'string', 'max:30'],
            'signer_logistics' => ['nullable', 'string', 'max:100'],
            'date_logistics' => ['nullable', 'string', 'max:30'],
            'signer_asset_office' => ['nullable', 'string', 'max:100'],
            'date_asset_office' => ['nullable', 'string', 'max:30'],
            'signer_receiver' => ['nullable', 'string', 'max:100'],
            'date_receiver' => ['nullable', 'string', 'max:30'],
        ];
    }

    private function messages(): array
    {
        return [];
    }

    private function reasonLabel(string $code): string
    {
        if ($code === '') {
            return '';
        }
        $r = ScrapReason::tryFrom($code);

        return $r ? $r->label() : $code;
    }

    private function toRow(ScrapApplication $s): array
    {
        return array_merge($s->toArray(), [
            'apply_date' => $s->apply_date?->format('Y-m-d'),
        ]);
    }
}
