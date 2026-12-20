<?php

namespace App\Http\Controllers\Api;

use App\Enums\EnvCleaningStatus;
use App\Enums\RoomCleaningAcceptance;
use App\Http\Controllers\Controller;
use App\Models\RoomCleaning;
use App\Support\ApiResponse;
use App\Support\ExportsExcel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 房间保洁：独立表，保洁时间由用户填写（前端默认当前时间） */
class RoomCleaningController extends Controller
{
    use ApiResponse, ExportsExcel;

    /** GET /api/room-cleanings 列表（筛选：acceptance/status/日期/房间号） */
    public function index(Request $request): JsonResponse
    {
        $query = RoomCleaning::with('reporter');
        $this->applyFilters($query, $request);
        $paginator = $query->orderByDesc('cleaned_at')->orderByDesc('id')
            ->paginate((int) $request->input('pageSize', 10));
        $paginator->setCollection($paginator->getCollection()->map(fn ($r) => $this->toRow($r)));

        return $this->page($paginator);
    }

    /** GET /api/room-cleanings/options 字典（登录即可） */
    public function options(): JsonResponse
    {
        return $this->ok([
            'acceptances' => RoomCleaningAcceptance::options(),
            'statuses' => EnvCleaningStatus::options(),
        ]);
    }

    /** POST /api/room-cleanings 登记（cleaned_at 由前端传入，默认当前时间） */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(), $this->messages());
        $data['reporter_id'] = $request->user()->id;
        $row = RoomCleaning::create($data);

        return $this->ok($this->toRow($row->load('reporter')), '已登记');
    }

    /** PUT /api/room-cleanings/{roomCleaning} 编辑（cleaned_at 可改） */
    public function update(Request $request, RoomCleaning $roomCleaning): JsonResponse
    {
        $data = $request->validate($this->rules(), $this->messages());
        $roomCleaning->update($data);

        return $this->ok($this->toRow($roomCleaning->refresh()->load('reporter')), '已保存');
    }

    /** DELETE /api/room-cleanings/{roomCleaning} 删除 */
    public function destroy(RoomCleaning $roomCleaning): JsonResponse
    {
        $roomCleaning->delete();

        return $this->ok(null, '已删除');
    }

    /** GET /api/room-cleanings/export 导出 xlsx（跟随当前筛选） */
    public function export(Request $request)
    {
        $query = RoomCleaning::with('reporter');
        $this->applyFilters($query, $request);
        $rows = $query->orderByDesc('cleaned_at')->orderByDesc('id')->get()->map(fn ($r) => [
            $r->cleaned_at?->format('Y-m-d H:i:s'),
            $r->room_no,
            $r->acceptance->label(),
            $r->status->label(),
            $r->reporter?->username ?? '',
            $r->remark ?? '',
        ])->all();

        return $this->xlsxDownload('房间保洁导出', [
            '保洁时间', '保洁房间', '验收情况', '状态', '登记人', '备注',
        ], $rows);
    }

    private function applyFilters($query, Request $request): void
    {
        if ($acceptance = $request->input('acceptance')) {
            $query->where('acceptance', $acceptance);
        }
        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }
        if ($date = $request->input('date')) {
            $query->whereDate('cleaned_at', $date);
        }
        if ($room = trim((string) $request->input('room_no', ''))) {
            $query->where('room_no', 'like', "%{$room}%");
        }
    }

    private function rules(): array
    {
        return [
            'cleaned_at' => ['required', 'date'],
            'room_no' => ['required', 'string', 'max:50'],
            'acceptance' => ['required', 'in:pass,fail'],
            'status' => ['required', 'in:pending,done'],
            'remark' => ['nullable', 'string', 'max:1000'],
        ];
    }

    private function messages(): array
    {
        return [
            'cleaned_at.required' => '请选择保洁时间',
            'cleaned_at.date' => '保洁时间格式不正确',
            'room_no.required' => '请填写保洁房间',
            'acceptance.required' => '请选择验收情况',
            'status.required' => '请选择状态',
        ];
    }

    private function toRow(RoomCleaning $row): array
    {
        return array_merge($row->toArray(), [
            'acceptance_label' => $row->acceptance->label(),
            'acceptance_tag' => $row->acceptance->tagType(),
            'status_label' => $row->status->label(),
            'status_tag' => $row->status->tagType(),
            'reporter' => $row->reporter?->username,
        ]);
    }
}
