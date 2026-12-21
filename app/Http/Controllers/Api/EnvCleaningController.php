<?php

namespace App\Http\Controllers\Api;

use App\Enums\EnvCleaningStatus;
use App\Enums\EnvCleaningType;
use App\Http\Controllers\Controller;
use App\Models\EnvCleaning;
use App\Support\ApiResponse;
use App\Support\ExportsExcel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** 环境卫生：环境消杀 / 窗帘清洗 / 油烟机清洗，一张表用类型区分 */
class EnvCleaningController extends Controller
{
    use ApiResponse, ExportsExcel;

    /** 全院总量（进度分母参考值） */
    private const TOTALS = ['rooms' => 400, 'curtains' => 800];

    /** GET /api/env-cleanings 列表（筛选：type/status/日期/关键词） */
    public function index(Request $request): JsonResponse
    {
        $query = EnvCleaning::with('reporter');
        $this->applyFilters($query, $request);
        $paginator = $query->orderByDesc('start_at')->orderByDesc('id')
            ->paginate((int) $request->input('pageSize', 10));
        $paginator->setCollection($paginator->getCollection()->map(fn ($r) => $this->toRow($r)));

        return $this->page($paginator);
    }

    /** GET /api/env-cleanings/options 字典（登录即可） */
    public function options(): JsonResponse
    {
        return $this->ok([
            'types' => EnvCleaningType::options(),
            'statuses' => EnvCleaningStatus::options(),
            'disinfection_contents' => [
                ['value' => '杀虫灭蟑', 'label' => '杀虫灭蟑'],
                ['value' => '其他', 'label' => '其他'],
            ],
            'totals' => self::TOTALS,
        ]);
    }

    /** POST /api/env-cleanings 登记（start_at 自动取系统时间） */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(), $this->messages());
        $data['start_at'] = now();
        $data['reporter_id'] = $request->user()->id;
        $row = EnvCleaning::create($data);

        return $this->ok($this->toRow($row->load('reporter')), '已登记');
    }

    /** PUT /api/env-cleanings/{envCleaning} 编辑（start_at 不变） */
    public function update(Request $request, EnvCleaning $envCleaning): JsonResponse
    {
        $data = $request->validate($this->rules(), $this->messages());
        unset($data['start_at']);
        $envCleaning->update($data);

        return $this->ok($this->toRow($envCleaning->refresh()->load('reporter')), '已保存');
    }

    /** DELETE /api/env-cleanings/{envCleaning} 删除 */
    public function destroy(EnvCleaning $envCleaning): JsonResponse
    {
        $envCleaning->delete();

        return $this->ok(null, '已删除');
    }

    /** GET /api/env-cleanings/export 导出 xlsx（跟随当前筛选） */
    public function export(Request $request)
    {
        $query = EnvCleaning::with('reporter');
        $this->applyFilters($query, $request);
        $rows = $query->orderByDesc('start_at')->orderByDesc('id')->get()->map(fn ($r) => [
            $r->start_at?->format('Y-m-d H:i:s'),
            $r->type->label(),
            $r->area ?? '',
            $r->room_count ?? '',
            $r->curtain_count ?? '',
            $r->install_at?->format('Y-m-d') ?? '',
            $r->floor ?? '',
            $r->cleaning_company ?? '',
            $r->cleaning_count ?? '',
            $r->amount ?? '',
            $r->disinfection_area ?? '',
            $r->disinfection_content ?? '',
            $r->status->label(),
            $r->reporter?->username ?? '',
            $r->remark ?? '',
        ])->all();

        return $this->xlsxDownload('环境卫生导出', [
            '开始时间', '类型', '消杀区域', '清洗房间数', '清洗床帘数',
            '安装时间', '清洗楼层', '清洗公司', '清洗数量', '金额',
            '消杀面积（平方米）', '消杀内容', '状态', '登记人', '备注',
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
            $query->whereDate('start_at', $date);
        }
        if ($kw = trim((string) $request->input('keyword', ''))) {
            $query->where(function ($q) use ($kw) {
                $q->where('area', 'like', "%{$kw}%")
                    ->orWhere('floor', 'like', "%{$kw}%")
                    ->orWhere('cleaning_company', 'like', "%{$kw}%")
                    ->orWhere('disinfection_content', 'like', "%{$kw}%")
                    ->orWhere('remark', 'like', "%{$kw}%");
            });
        }
    }

    private function rules(): array
    {
        return [
            'type' => ['required', 'in:disinfect,curtain,hood'],
            'area' => ['nullable', 'string', 'max:200'],
            'room_count' => ['nullable', 'integer', 'min:0'],
            'curtain_count' => ['nullable', 'integer', 'min:0'],
            'install_at' => ['nullable', 'date'],
            'floor' => ['nullable', 'string', 'max:50'],
            'cleaning_company' => ['nullable', 'string', 'max:200'],
            'cleaning_count' => ['nullable', 'integer', 'min:0'],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'disinfection_area' => ['nullable', 'numeric', 'min:0'],
            'disinfection_content' => ['nullable', Rule::in(['杀虫灭蟑', '其他'])],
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

    private function toRow(EnvCleaning $row): array
    {
        return array_merge($row->toArray(), [
            'type_label' => $row->type->label(),
            'type_tag' => $row->type->tagType(),
            'status_label' => $row->status->label(),
            'status_tag' => $row->status->tagType(),
            'reporter' => $row->reporter?->username,
        ]);
    }
}
