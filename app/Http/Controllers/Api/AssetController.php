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
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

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
        // ConvertEmptyStringsToNull 中间件会把 ?status= 的空串转成 null，
        // 而 exportHeaders() 要求 string，需显式兜底为 ''（全部资产视图走这里）。
        $status = trim((string) ($request->input('status') ?? ''));
        $query = Asset::query();
        $this->applyFilters($query, $request);
        $inUseView = $status === AssetStatus::IN_USE->value;
        $rows = $query->orderBy('location')->orderByDesc('id')->get()
            ->map(fn ($a) => $this->exportRow($a, $inUseView))->all();
        $headers = $this->exportHeaders($status);

        return $this->xlsxDownload('资产台账导出', $headers, $rows);
    }

    /** GET /api/assets/template 资产导入模板 */
    public function template()
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('资产导入');

        $headers = ['资产编号', '资产名称', '规格型号', '单价', '购置年限', '备注'];
        foreach ($headers as $i => $h) {
            $sheet->setCellValue(chr(65 + $i).'1', $h);
        }
        $headerStyle = $sheet->getStyle('A1:F1');
        $headerStyle->getFont()->setBold(true);
        $headerStyle->getFill()->setFillType('solid')->getStartColor()->setRGB('E8F0FE');
        foreach (range('A', 'F') as $col) {
            $sheet->getColumnDimension($col)->setWidth($col === 'B' ? 24 : 18);
        }

        $notes = $spreadsheet->createSheet();
        $notes->setTitle('导入说明');
        $lines = [
            '资产 Excel 导入说明',
            '',
            '1. 请按「资产导入」页的列顺序填写，不要增删列、不要改列名；数据从第 2 行开始。',
            '2. 必填项：资产名称；资产编号可空（台账里多数为空）。',
            '3. 导入的资产统一进入「库存资产」，之后可领用、申请报废。',
            '4. 单价填数字（如 132.00）；购置年限填年份或日期（如 2018 / 2012.8.20）。',
            '5. 资产名称可填具体物品名，或 5 种家具：单人铁床 / 上下铁床 / 写字桌 / 椅子 / 衣柜。',
        ];
        foreach ($lines as $i => $line) {
            $notes->setCellValue('A'.($i + 1), $line);
        }
        $notes->getStyle('A1')->getFont()->setBold(true);
        $notes->getColumnDimension('A')->setWidth(100);

        $writer = new Xlsx($spreadsheet);

        return response()->streamDownload(function () use ($writer, $spreadsheet) {
            $writer->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, '资产导入模板.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /** POST /api/assets/import 导入资产（统一进入库存，status=stock） */
    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls'],
        ], [
            'file.required' => '请选择要导入的 Excel 文件',
            'file.mimes' => '仅支持 .xlsx / .xls 格式文件',
        ]);

        try {
            $spreadsheet = IOFactory::load($request->file('file')->getRealPath());
        } catch (\Throwable $e) {
            return $this->fail(5002, '文件无法解析，请先下载模板并按格式填写');
        }

        $sheet = $spreadsheet->sheetNameExists('资产导入')
            ? $spreadsheet->getSheetByName('资产导入')
            : $spreadsheet->getSheet(0);
        $rows = $sheet->toArray(null, true, true, true);

        $imported = 0;
        $errors = [];

        foreach ($rows as $line => $row) {
            if ($line === 1) {
                continue;
            }
            $no = trim((string) ($row['A'] ?? ''));
            $name = trim((string) ($row['B'] ?? ''));
            $spec = trim((string) ($row['C'] ?? ''));
            $priceRaw = $row['D'] ?? null;
            $purchase = trim((string) ($row['E'] ?? ''));
            $remark = trim((string) ($row['F'] ?? ''));
            if ($no === '' && $name === '' && $spec === '' && ($priceRaw === null || $priceRaw === '') && $purchase === '' && $remark === '') {
                continue;
            }
            if ($name === '') {
                $errors[] = "第{$line}行：资产名称为空";

                continue;
            }
            if (mb_strlen($name) > 100) {
                $errors[] = "第{$line}行：资产名称超过 100 字";

                continue;
            }

            Asset::create([
                'asset_no' => $no ?: null,
                'asset_name' => $name,
                'spec_model' => $spec ?: null,
                'unit_price' => is_numeric($priceRaw) ? (float) $priceRaw : null,
                'purchase_date' => $purchase ?: null,
                'remark' => $remark ?: null,
                'status' => AssetStatus::STOCK->value,
            ]);
            $imported++;
        }

        if ($imported === 0) {
            return $this->fail(5003, '未导入任何数据'.($errors ? '：'.implode('；', array_slice($errors, 0, 5)) : ''), 200, ['errors' => $errors]);
        }

        return $this->ok(['imported' => $imported, 'errors' => $errors], "已导入 {$imported} 条");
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
        return ['asset_name.required' => '请填写资产名称'];
    }

    private function exportHeaders(string $status): array
    {
        if ($status === AssetStatus::IN_USE->value) {
            return ['使用地点', '资产名称', '资产编号', '购置年限', '使用状态', '管理人', '备注'];
        }

        return ['资产编号', '资产名称', '规格型号', '单价', '购置年限', '报废原因', '备注'];
    }

    private function exportRow(Asset $a, bool $inUseView = false): array
    {
        if ($inUseView && $a->status === AssetStatus::IN_USE) {
            return [
                $a->location ?? '', $a->asset_name, $a->asset_no ?? '', $a->purchase_date ?? '',
                $a->use_status ?? '', $a->manager ?? '', $a->remark ?? '',
            ];
        }

        return [
            $a->asset_no ?? '', $a->asset_name, $a->spec_model ?? '',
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
