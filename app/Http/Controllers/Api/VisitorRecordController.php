<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\VisitorRecord;
use App\Support\ApiResponse;
use App\Support\ExportsExcel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VisitorRecordController extends Controller
{
    use ApiResponse, ExportsExcel;

    public function index(Request $request): JsonResponse
    {
        $query = VisitorRecord::query();
        if ($date = $request->input('date')) {
            $query->whereDate('visit_date', $date);
        }
        if ($name = trim((string) $request->input('visitor_name', ''))) {
            $query->where('visitor_name', 'like', "%{$name}%");
        }
        $paginator = $query->orderByDesc('visit_date')->orderByDesc('visit_time')->orderByDesc('id')
            ->paginate((int) $request->input('pageSize', 10));

        return $this->page($paginator);
    }

    public function export(Request $request)
    {
        $query = VisitorRecord::query();
        if ($date = $request->input('date')) {
            $query->whereDate('visit_date', $date);
        }
        if ($name = trim((string) $request->input('visitor_name', ''))) {
            $query->where('visitor_name', 'like', "%{$name}%");
        }
        $rows = $query->orderByDesc('visit_date')->orderByDesc('visit_time')->orderByDesc('id')->get()
            ->map(fn ($r) => [
                $r->visit_date?->format('Y-m-d'), $r->visit_time, $r->visitor_name, $r->id_number,
                $r->phone, $r->purpose, $r->leave_time, $r->remark,
            ])->all();

        return $this->xlsxDownload('人员来访导出', ['日期', '时间', '来访客姓名', '证件号码', '联系电话', '事由', '离开时间', '备注'], $rows);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules());
        $data['created_by'] = $request->user()->id;

        return $this->ok(VisitorRecord::create($data), '已新增');
    }

    public function update(Request $request, VisitorRecord $visitorRecord): JsonResponse
    {
        $data = $request->validate($this->rules());
        $visitorRecord->update($data);

        return $this->ok($visitorRecord->refresh(), '已保存');
    }

    public function destroy(VisitorRecord $visitorRecord): JsonResponse
    {
        $visitorRecord->delete();

        return $this->ok(null, '已删除');
    }

    private function rules(): array
    {
        return [
            'visit_date' => ['required', 'date'],
            'visit_time' => ['required', 'date_format:H:i'],
            'visitor_name' => ['required', 'string', 'max:50'],
            'id_number' => ['nullable', 'string', 'max:30'],
            'phone' => ['nullable', 'string', 'max:30'],
            'purpose' => ['nullable', 'string', 'max:500'],
            'leave_time' => ['nullable', 'date_format:H:i'],
            'remark' => ['nullable', 'string', 'max:500'],
        ];
    }
}
