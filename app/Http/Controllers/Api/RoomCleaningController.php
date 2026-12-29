<?php

namespace App\Http\Controllers\Api;

use App\Enums\EnvCleaningStatus;
use App\Enums\RoomCleaningAcceptance;
use App\Http\Controllers\Controller;
use App\Models\Room;
use App\Models\RoomCleaning;
use App\Services\RoomVacancyService;
use App\Support\ApiResponse;
use App\Support\ExportsExcel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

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

    /** GET /api/room-cleanings/grid 房间保洁网图：全部房间按楼层分组 + 待保洁标记 */
    public function grid(): JsonResponse
    {
        $lastCleanedByRoom = RoomVacancyService::lastCleanedAtByRoom();
        $rooms = Room::query()
            ->withCount(['accommodations as occupied' => fn ($q) => $q->effectiveLiving()])
            ->orderBy('floor')->orderBy('room_no')->get()
            ->map(function ($r) use ($lastCleanedByRoom) {
                $occupied = (int) $r->occupied;
                $lastCleaned = isset($lastCleanedByRoom[$r->id])
                    ? \Carbon\Carbon::parse($lastCleanedByRoom[$r->id]) : null;
                $lastVacated = $r->last_vacated_at;
                // 已保洁：存在保洁完成记录，且最近保洁不早于最近一次全员退宿腾空
                $cleaned = $lastCleaned !== null
                    && ($lastVacated === null || ! $lastCleaned->lt($lastVacated));

                return [
                    'id' => $r->id,
                    'room_no' => $r->room_no,
                    'gender' => $r->gender,
                    'dorm_type' => $r->dorm_type,
                    'floor' => $r->floor === null ? null : (int) $r->floor,
                    'beds' => (int) $r->beds,
                    'occupied' => $occupied,
                    'state' => $r->gridState($occupied),
                    'needs_cleaning' => RoomVacancyService::needsCleaning($r, $lastCleaned, $occupied),
                    'cleaned' => $cleaned,
                    'last_vacated_at' => $lastVacated?->format('Y-m-d H:i'),
                ];
            });

        $floors = $rooms->groupBy('floor')->map(fn ($items, $floor) => [
            'floor' => $floor,
            'rooms' => $items->values()->all(),
        ])->sortKeys()->values()->all();

        return $this->ok([
            'floors' => $floors,
            'rooms' => $rooms->all(),
            'stats' => [
                'total' => $rooms->count(),
                'needs_cleaning' => $rooms->where('needs_cleaning', true)->count(),
            ],
        ]);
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

    /** POST /api/room-cleanings/photo 拍照完成保洁（至少 1 张照片，默认合格已完成，图标消失） */
    public function photo(Request $request): JsonResponse
    {
        $data = $request->validate([
            'room_id' => ['required', 'exists:rooms,id'],
            'photos' => ['required', 'array', 'min:1'],
            'photos.*' => ['required', 'string'],
        ], [
            'room_id.required' => '请选择房间',
            'photos.required' => '请至少上传 1 张保洁照片',
            'photos.min' => '请至少上传 1 张保洁照片',
        ]);

        $room = Room::findOrFail($data['room_id']);
        $row = RoomCleaning::create([
            'cleaned_at' => now(),
            'room_no' => $room->room_no,
            'room_id' => $room->id,
            'acceptance' => RoomCleaningAcceptance::PASS->value,
            'status' => EnvCleaningStatus::DONE->value,
            'photos' => array_values($data['photos']),
            'reporter_id' => $request->user()?->id,
        ]);

        return $this->ok($this->toRow($row->load('reporter')), '保洁拍照已完成');
    }

    /** GET /api/room-cleanings/{roomCleaning}/photos 查看某条保洁记录照片 */
    public function photos(RoomCleaning $roomCleaning): JsonResponse
    {
        return $this->ok([
            'photos' => array_map(
                fn ($name) => ['name' => $name, 'url' => "/api/room-cleanings/image?name={$name}"],
                $roomCleaning->photos ?? []
            ),
        ]);
    }

    /** POST /api/room-cleanings/upload 上传保洁照片（jpg/png ≤5MB） */
    public function upload(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'mimes:jpg,jpeg,png', 'max:5120']], [
            'file.mimes' => '仅支持 jpg / png 格式',
            'file.max' => '单张图片不能超过 5MB',
        ]);
        $path = $request->file('file')->store('room_cleaning', 'local');
        $name = basename($path);

        return $this->ok(['name' => $name, 'url' => "/api/room-cleanings/image?name={$name}"], '上传成功');
    }

    /** GET /api/room-cleanings/image?name=xxx 读取保洁照片 */
    public function image(Request $request)
    {
        $name = (string) $request->input('name', '');
        if (! preg_match('/^[A-Za-z0-9_\-]{10,80}\.(jpg|jpeg|png)$/', $name)) {
            abort(404);
        }
        $disk = Storage::disk('local');
        if (! $disk->exists("room_cleaning/{$name}")) {
            abort(404);
        }

        return response()->file($disk->path("room_cleaning/{$name}"), ['Cache-Control' => 'private, max-age=86400']);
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
