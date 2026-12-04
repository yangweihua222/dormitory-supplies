<?php

namespace App\Http\Controllers\Api;

use App\Enums\RoomType;
use App\Http\Controllers\Controller;
use App\Models\Room;
use App\Models\RoomFurniture;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 房源管理（需求 §5.1）
 * 房间物资 = room_furnitures（家具种类 × 数量，可多条），是 §8 物资校验的数据源
 */
class RoomController extends Controller
{
    use ApiResponse;

    /** 家具种类（兼容历史物资数据；房源表单已不维护家具） */
    public const FURNITURE_KINDS = ['床类', '桌椅类', '柜类', '其他'];

    /** 宿舍类型名称（严格取自 新版-房源信息.xlsx 的枚举列） */
    public const DORM_TYPES = [
        '学生宿舍', '留学生2人间', '留学生3人间', '留学生大三人间', '奖学金宿舍',
        '不可用', '非本校学籍', '应急保障用房', '晾衣室',
    ];

    /** GET /api/rooms 列表（筛选：房间编码 / 房间号 / 类型） */
    public function index(Request $request): JsonResponse
    {
        $query = Room::with('furnitures');

        if ($kw = trim((string) $request->input('room_code', ''))) {
            $query->where('room_code', 'like', "%{$kw}%");
        }
        if ($kw = trim((string) $request->input('room_no', ''))) {
            $query->where('room_no', 'like', "%{$kw}%");
        }
        if ($type = $request->input('type')) {
            $query->where('type', $type);
        }

        $paginator = $query->orderBy('room_code')
            ->paginate((int) $request->input('pageSize', 10));

        $paginator->setCollection($paginator->getCollection()->map(fn ($r) => $this->toRow($r)));

        return $this->page($paginator);
    }

    /**
     * GET /api/rooms/grid 房源网格（按楼层分组的房间卡片 + 四态）。
     * 筛选：floor / gender / dorm_type / state（full|partial|empty|disabled）/ room_no。
     * 房间四态实时计算，不落库；occupied = status=living 的在住人数（沿用现有口径）。
     */
    public function grid(Request $request): JsonResponse
    {
        $query = Room::withCount(['accommodations as occupied' => fn ($q) => $q->where('status', 'living')]);

        if ($floor = $request->input('floor')) {
            $query->where('floor', $floor);
        }
        if ($gender = $request->input('gender')) {
            $query->where('gender', $gender);
        }
        if ($dormType = $request->input('dorm_type')) {
            $query->where('dorm_type', $dormType);
        }
        if ($kw = trim((string) $request->input('room_no', ''))) {
            $query->where('room_no', 'like', "%{$kw}%");
        }

        $rooms = $query->orderBy('floor')->orderBy('room_no')->get()->map(function ($r) {
            $occupied = (int) $r->occupied;
            return [
                'id' => $r->id,
                'room_no' => $r->room_no,
                'gender' => $r->gender,
                'beds' => (int) $r->beds,
                'dorm_type' => $r->dorm_type,
                'floor' => $r->floor === null ? null : (int) $r->floor,
                'lodging_standard' => $r->lodging_standard,
                'area' => $r->area,
                'extended_bed' => (bool) $r->extended_bed,
                'updated_by_name' => $r->updated_by_name,
                'updated_at' => $r->updated_at?->format('Y-m-d H:i'),
                'occupied' => $occupied,
                'state' => $r->gridState($occupied),
            ];
        });

        // state 筛选（内存过滤，因四态是计算值）
        if ($state = $request->input('state')) {
            $rooms = $rooms->filter(fn ($r) => $r['state'] === $state)->values();
        }

        $floors = $rooms->groupBy('floor')->map(fn ($items, $floor) => [
            'floor' => $floor,
            'rooms' => $items->values()->all(),
        ])->sortKeys()->values()->all();

        return $this->ok([
            'floors' => $floors,
            'rooms' => $rooms->all(),
            'stats' => [
                'total' => $rooms->count(),
                'full' => $rooms->where('state', 'full')->count(),
                'partial' => $rooms->where('state', 'partial')->count(),
                'empty' => $rooms->where('state', 'empty')->count(),
                'disabled' => $rooms->where('state', 'disabled')->count(),
                'beds' => $rooms->sum('beds'),
                'occupied' => $rooms->sum('occupied'),
            ],
        ]);
    }

    /**
     * GET /api/rooms/{room}/beds 房间床位窗（每个床位住谁）。
     * 床位号来自 accommodations.bed_no；历史数据 bed_no 为空时按在住记录顺序占位。
     */
    public function beds(Room $room): JsonResponse
    {
        $living = $room->accommodations()
            ->where('status', 'living')
            ->orderBy('bed_no')
            ->orderBy('id')
            ->get(['id', 'name', 'student_no', 'gender', 'nationality', 'bed_no']);

        $byBed = [];
        $noBed = [];
        foreach ($living as $a) {
            if ($a->bed_no !== null) {
                $byBed[(int) $a->bed_no] = $a;
            } else {
                $noBed[] = $a;
            }
        }

        $beds = [];
        $fallbackIdx = 0;
        for ($i = 1; $i <= (int) $room->beds; $i++) {
            $a = $byBed[$i] ?? null;
            if (!$a && $fallbackIdx < count($noBed)) {
                $a = $noBed[$fallbackIdx++];
            }
            $beds[] = [
                'bed_no' => $i,
                'occupied' => (bool) $a,
                'student' => $a ? [
                    'name' => $a->name,
                    'student_no' => $a->student_no,
                    'gender' => $a->gender,
                    'nationality' => $a->nationality,
                ] : null,
            ];
        }

        return $this->ok([
            'room_id' => $room->id,
            'room_no' => $room->room_no,
            'beds' => (int) $room->beds,
            'occupied' => $living->count(),
            'bed_list' => $beds,
        ]);
    }

    /** GET /api/rooms/all 房间下拉（住宿 / 房卡表单用；?type= 可按类型过滤，如 type=dorm 只出宿舍） */
    public function all(Request $request): JsonResponse
    {
        $type = $request->input('type');

        return $this->ok(
            Room::when($type, fn ($q) => $q->where('type', $type))
                ->withCount(['accommodations as living_count' => fn ($q) => $q->where('status', 'living')])
                ->orderBy('room_code')
                ->get()
                ->map(fn ($r) => [
                    'id' => $r->id,
                    'room_code' => $r->room_code,
                    'room_no' => $r->room_no,
                    'beds' => $r->beds,
                    // 住宿表单据此显示剩余床位并把满房房间置灰
                    'living_count' => (int) $r->living_count,
                    'full' => (int) $r->living_count >= (int) $r->beds,
                ])
        );
    }

    /** GET /api/rooms/options 类型、家具种类、网格筛选项 */
    public function options(): JsonResponse
    {
        return $this->ok([
            'types' => RoomType::options(),
            'furniture_kinds' => self::FURNITURE_KINDS,
            'genders' => ['男', '女'],
            'dorm_types' => self::DORM_TYPES,
            'floors' => Room::whereNotNull('floor')->distinct()->orderBy('floor')->pluck('floor')->all(),
        ]);
    }

    /**
     * POST /api/rooms 添加房源
     * 表单字段严格按 新版-房源信息.xlsx 的 10 列：房间号/房间性别/床位数/住宿标准/
     * 宿舍类型名称/楼层/房间面积/是否加长床位/修改人（修改时间由系统记录）。
     * room_code、type、room_furnitures、remark 为兼容字段，前端不再维护：
     * room_code 自动取 room_no；type 固定 dorm（住宿/房卡/物资校验依赖）；家具留空。
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'room_no' => ['required', 'string', 'max:50', 'unique:rooms,room_no'],
            'beds' => ['required', 'integer', 'min:0'],
            'gender' => ['nullable', 'string', 'max:10'],
            'lodging_standard' => ['nullable', 'numeric', 'min:0'],
            'dorm_type' => ['nullable', 'string', 'max:50'],
            'floor' => ['nullable', 'integer', 'min:0', 'max:200'],
            'area' => ['nullable', 'numeric', 'min:0'],
            'extended_bed' => ['nullable', 'boolean'],
            'updated_by_name' => ['nullable', 'string', 'max:50'],
        ], [
            'room_no.required' => '请填写房间号',
            'room_no.unique' => '该房间号已存在',
            'beds.required' => '请填写床位数',
        ]);

        $room = Room::create([
            'room_code' => $data['room_no'],
            'room_no' => $data['room_no'],
            'type' => 'dorm',
            'beds' => $data['beds'],
            'gender' => $data['gender'] ?? null,
            'lodging_standard' => $data['lodging_standard'] ?? null,
            'dorm_type' => $data['dorm_type'] ?? null,
            'floor' => $data['floor'] ?? null,
            'area' => $data['area'] ?? null,
            'extended_bed' => $data['extended_bed'] ?? false,
            'updated_by_name' => $data['updated_by_name'] ?? null,
        ]);

        return $this->ok($this->toRow($room), '已添加');
    }

    /** PUT /api/rooms/{room} 编辑（字段口径同 store，兼容字段不改动） */
    public function update(Request $request, Room $room): JsonResponse
    {
        $data = $request->validate([
            'room_no' => ['required', 'string', 'max:50', 'unique:rooms,room_no,'.$room->id],
            'beds' => ['required', 'integer', 'min:0'],
            'gender' => ['nullable', 'string', 'max:10'],
            'lodging_standard' => ['nullable', 'numeric', 'min:0'],
            'dorm_type' => ['nullable', 'string', 'max:50'],
            'floor' => ['nullable', 'integer', 'min:0', 'max:200'],
            'area' => ['nullable', 'numeric', 'min:0'],
            'extended_bed' => ['nullable', 'boolean'],
            'updated_by_name' => ['nullable', 'string', 'max:50'],
        ], [
            'room_no.required' => '请填写房间号',
            'room_no.unique' => '该房间号已存在',
            'beds.required' => '请填写床位数',
        ]);

        $room->fill([
            'room_code' => $data['room_no'],
            'room_no' => $data['room_no'],
            'beds' => $data['beds'],
            'gender' => $data['gender'] ?? null,
            'lodging_standard' => $data['lodging_standard'] ?? null,
            'dorm_type' => $data['dorm_type'] ?? null,
            'floor' => $data['floor'] ?? null,
            'area' => $data['area'] ?? null,
            'extended_bed' => $data['extended_bed'] ?? false,
            'updated_by_name' => $data['updated_by_name'] ?? null,
        ])->save();

        return $this->ok($this->toRow($room->refresh()), '已保存');
    }

    /** DELETE /api/rooms/{room} 删除（有在住学生的不能删） */
    public function destroy(Room $room): JsonResponse
    {
        $living = $room->accommodations()->where('status', 'living')->count();
        if ($living > 0) {
            return $this->fail(3001, "该房间还有 {$living} 名在住学生，不能删除");
        }

        DB::transaction(function () use ($room) {
            RoomFurniture::where('room_id', $room->id)->delete();
            $room->delete();
        });

        return $this->ok(null, '已删除');
    }

    /** 同步房间家具（全量覆盖，按 kind 去重） */
    private function syncFurnitures(Room $room, array $items): void
    {
        $rows = [];
        foreach ($items as $it) {
            $kind = trim((string) ($it['kind'] ?? ''));
            if ($kind === '') {
                continue;
            }
            $rows[$kind] = (int) ($it['count'] ?? 0);
        }

        RoomFurniture::where('room_id', $room->id)->delete();
        foreach ($rows as $kind => $count) {
            RoomFurniture::create(['room_id' => $room->id, 'kind' => $kind, 'count' => $count]);
        }
    }

    private function toRow(Room $room): array
    {
        $furnitures = $room->furnitures->map(fn ($f) => [
            'kind' => $f->kind,
            'count' => $f->count,
        ])->all();

        return [
            'id' => $room->id,
            'room_code' => $room->room_code,
            'room_no' => $room->room_no,
            'type' => $room->type->value,
            'type_label' => $room->type->label(),
            'beds' => $room->beds,
            'furnitures' => $furnitures,
            'furniture_text' => $furnitures
                ? implode('；', array_map(fn ($f) => $f['kind'].'×'.$f['count'], $furnitures))
                : null,
            'living_count' => $room->livingCount(),
            'gender' => $room->gender,
            'lodging_standard' => $room->lodging_standard,
            'dorm_type' => $room->dorm_type,
            'floor' => $room->floor === null ? null : (int) $room->floor,
            'area' => $room->area,
            'extended_bed' => (bool) $room->extended_bed,
            'updated_by_name' => $room->updated_by_name,
            'state' => $room->gridState(),
            'remark' => $room->remark,
            'created_at' => $room->created_at?->format('Y-m-d H:i'),
            'updated_at' => $room->updated_at?->format('Y-m-d H:i'),
        ];
    }
}
