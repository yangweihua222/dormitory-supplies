<?php

namespace App\Http\Controllers\Api;

use App\Enums\RoomType;
use App\Enums\SafetyCategory;
use App\Http\Controllers\Controller;
use App\Models\Room;
use App\Models\SafetyCheck;
use App\Models\RoomFurniture;
use App\Support\ApiResponse;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * 房源管理（需求 §5.1）
 * 房间家具配置 = room_furnitures（家具种类 × 数量，可多条），供房源信息展示
 */
class RoomController extends Controller
{
    use ApiResponse;

    /** 家具种类（兼容历史数据；房源表单已不维护家具） */
    public const FURNITURE_KINDS = ['床类', '桌椅类', '柜类', '其他'];

    /**
     * 房间号判重按「楼层 + 房间号」：不同楼层可同号。
     * 返回 unique 规则的 where 闭包；floor 为空时按 whereNull 匹配（避免 where('floor', null) 恒 false）。
     */
    private function sameFloorClosure($floor): \Closure
    {
        return function ($query) use ($floor) {
            if ($floor === null || $floor === '') {
                $query->whereNull('floor');
            } else {
                $query->where('floor', (int) $floor);
            }
        };
    }

    /**
     * 兼容旧库残留的 room_code 唯一索引：软删除记录仍占着 room_code，
     * 重建同号房间时数据库会抛 500（Duplicate entry）。这里在写入前把占用目标 room_code
     * 的软删除记录的 room_code 改写为带 id 的占位值，释放唯一键，新记录即可正常写入。
     * 若数据库已删掉该唯一索引，此操作也无副作用（软删记录不参与任何业务查询）。
     */
    private function releaseTrashedRoomCode(string $roomCode, ?int $exceptId = null): void
    {
        $query = Room::onlyTrashed()->where('room_code', $roomCode);
        if ($exceptId !== null) {
            $query->where('id', '!=', $exceptId);
        }
        $query->get()->each(function (Room $trashed) {
            $trashed->updateQuietly(['room_code' => $trashed->room_code.'#del'.$trashed->id]);
        });
    }

    /** 有效在住：status=living 且退宿时间未到期（与 Accommodation::scopeEffectiveLiving 口径一致） */
    private function applyEffectiveLiving($query)
    {
        return $query->where('status', 'living')
            ->where(function ($q) {
                $q->whereNull('check_out_at')->orWhere('check_out_at', '>', Carbon::today());
            });
    }

    /** 宿舍类型名称（严格取自 新版-房源信息.xlsx 的枚举列） */
    public const DORM_TYPES = [
        '学生宿舍', '留学生2人间', '留学生3人间', '留学生大三人间', '奖学金宿舍',
        '非本校学籍', '应急保障用房', '晾衣室',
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
     * GET /api/rooms/grid 房源网格（按楼层分组的房间卡片 + 三态）。
     * 筛选：floor / gender / dorm_type / state（full|partial|empty）/ room_no。
     * 房间三态实时计算，不落库；occupied = status=living 的在住人数（沿用现有口径）。
     */
    public function grid(Request $request): JsonResponse
    {
        $query = Room::withCount(['accommodations as occupied' => fn ($q) => $this->applyEffectiveLiving($q)]);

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

        // 每个房间最新一次入室安全检查的「房间卫生」综合等级（一次查询，不 N+1）
        $hygieneGrades = SafetyCheck::query()
            ->where('category', SafetyCategory::DORM_FIRE->value)
            ->whereNotNull('hygiene_grade')
            ->orderByDesc('check_date')->orderByDesc('id')
            ->get(['room_id', 'hygiene_grade'])
            ->unique('room_id')
            ->pluck('hygiene_grade', 'room_id');

        $rooms = $query->orderBy('floor')->orderBy('room_no')->get()->map(function ($r) use ($hygieneGrades) {
            $occupied = (int) $r->occupied;
            $grade = $hygieneGrades[$r->id] ?? null;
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
                'hygiene_grade' => $grade,
                'hygiene_grade_label' => $grade ? (SafetyCheck::HYGIENE_GRADES[$grade] ?? $grade) : null,
            ];
        });

        // state 筛选（内存过滤，因三态是计算值）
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
            ->effectiveLiving()
            ->orderBy('bed_no')
            ->orderBy('id')
            ->get(); // 取全字段：床位窗需要 id + 完整档案以做详情/删人/调宿/退宿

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

        // 预安排入住已落为「待入住」真实记录，会随 $living 返回并计入 occupied，
        // 床位窗直接展示真实档案与详情/编辑/调宿/退宿/删除入口。
        for ($i = 1; $i <= (int) $room->beds; $i++) {
            $a = $byBed[$i] ?? null;
            if (!$a && $fallbackIdx < count($noBed)) {
                $a = $noBed[$fallbackIdx++];
            }
            if ($a) {
                $stayInfo = $a->stayStatusInfo();
                $student = [
                    'id' => $a->id,
                    'name' => $a->name,
                    'student_no' => $a->student_no,
                    'gender' => $a->gender,
                    'gender_label' => $a->gender === 'male' ? '男' : ($a->gender === 'female' ? '女' : null),
                    'nationality' => $a->nationality,
                    'student_category' => $a->student_category,
                    'college' => $a->college,
                    'major' => $a->major,
                    'check_in_at' => $a->check_in_at?->format('Y-m-d'),
                    'is_procedure_done' => (bool) $a->is_procedure_done,
                    'stay_status' => $stayInfo['status'],
                    'stay_status_label' => $stayInfo['label'],
                ];
                $beds[] = [
                    'bed_no' => $i,
                    'occupied' => true,
                    'student' => $student,
                ];

                continue;
            }

            $beds[] = [
                'bed_no' => $i,
                'occupied' => false,
                'student' => null,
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
                ->withCount(['accommodations as living_count' => fn ($q) => $this->applyEffectiveLiving($q)])
                ->orderBy('room_code')
                ->get()
                ->map(fn ($r) => [
                    'id' => $r->id,
                    'room_code' => $r->room_code,
                    'room_no' => $r->room_no,
                    'floor' => $r->floor === null ? null : (int) $r->floor,
                    'type' => $r->type->value,
                    'type_label' => $r->type->label(),
                    'lodging_standard' => $r->lodging_standard,
                    'dorm_type' => $r->dorm_type, // 住宿表单「房间类型」按房源宿舍类型名称带出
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

    /** 房源 xlsx 列顺序（与 新版-房源信息.xlsx 的 10 列一致，修改时间由系统记录不导入） */
    private const ROOM_IMPORT_HEADERS = [
        '房间号', '房间性别', '床位数', '住宿标准', '宿舍类型名称',
        '楼层', '房间面积(平米)', '是否加长床位', '修改人', '修改时间',
    ];

    /** GET /api/rooms/template 下载房源导入模板 */
    public function template()
    {
        $headers = self::ROOM_IMPORT_HEADERS;
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('房源导入');
        foreach ($headers as $i => $h) {
            $sheet->setCellValue($this->colLetter($i + 1).'1', $h);
        }
        $headerStyle = $sheet->getStyle('A1:'.$this->colLetter(count($headers)).'1');
        $headerStyle->getFont()->setBold(true);
        $headerStyle->getFill()->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setARGB('FFD9E1F2');
        foreach (range(1, count($headers)) as $c) {
            $sheet->getColumnDimension($this->colLetter($c))->setWidth(18);
        }

        $notes = $spreadsheet->createSheet();
        $notes->setTitle('导入说明');
        $lines = [
            '房源 Excel 导入说明',
            '',
            '1. 请按「房源导入」页的列顺序填写，不要增删列、不要改列名。',
            '2. 表头（第 1 行）为字段名，请勿删除；数据从第 2 行开始填写。',
            '3. 必填：房间号、床位数；房间号不可重复（重复的行会跳过）。',
            '4. 房间性别填「男」或「女」；宿舍类型按页面下拉的 9 种之一填写。',
            '5. 是否加长床位填「是」或「否」；楼层、面积、住宿标准填数字。',
            '6. 修改人/修改时间可填，留空则系统自动记录当前操作人与导入时间。',
        ];
        foreach ($lines as $i => $line) {
            $notes->setCellValue('A'.($i + 1), $line);
        }
        $notes->getStyle('A1')->getFont()->setBold(true);
        $notes->getColumnDimension('A')->setWidth(90);

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, '房源导入模板.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /** POST /api/rooms/import 导入房源（列序见 ROOM_IMPORT_HEADERS；按 room_no 判重跳过） */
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
            return $this->fail(5002, '文件无法解析，请按模板列顺序填写后再上传');
        }

        $rows = $spreadsheet->getSheet(0)->toArray(null, true, true, true);

        $imported = 0;
        $skipped = 0;
        $errors = [];
        $userName = $request->user()?->username;

        foreach ($rows as $line => $row) {
            if ($line === 1) {
                continue; // 表头
            }
            $roomNo = trim((string) ($row['A'] ?? ''));
            $bedsRaw = $row['C'] ?? null;
            if ($roomNo === '' && ($bedsRaw === null || $bedsRaw === '')) {
                continue; // 空行
            }
            if ($roomNo === '') {
                $errors[] = "第{$line}行：房间号为空";

                continue;
            }
            if (! is_numeric($bedsRaw)) {
                $errors[] = "第{$line}行：床位数不是数字";

                continue;
            }
            $floor = is_numeric($row['F'] ?? null) ? (int) $row['F'] : null;
            // 判重按「楼层 + 房间号」，且排除软删除（删掉的房间号可重新导入）
            $dupQuery = Room::where('room_no', $roomNo);
            $floor === null ? $dupQuery->whereNull('floor') : $dupQuery->where('floor', $floor);
            if ($dupQuery->exists()) {
                $skipped++;

                continue; // 判重跳过
            }

            $gender = trim((string) ($row['B'] ?? ''));
            $extRaw = $row['H'] ?? null;
            $extended = in_array(trim((string) $extRaw), ['是', '1', 'true', 'TRUE'], true);

            $this->releaseTrashedRoomCode($roomNo);

            Room::create([
                'room_code' => $roomNo,
                'room_no' => $roomNo,
                'type' => 'dorm',
                'beds' => (int) $bedsRaw,
                'gender' => $gender !== '' ? $gender : null,
                'lodging_standard' => is_numeric($row['D'] ?? null) ? $row['D'] : null,
                'dorm_type' => trim((string) ($row['E'] ?? '')) ?: null,
                'floor' => $floor,
                'area' => is_numeric($row['G'] ?? null) ? $row['G'] : null,
                'extended_bed' => $extended,
                'updated_by_name' => $userName, // 强制当前登录人（不再取 Excel 的修改人列）
                'created_at' => $this->normalizeDateTime($row['J'] ?? null) ?? now(),
                'updated_at' => $this->normalizeDateTime($row['J'] ?? null) ?? now(),
            ]);
            $imported++;
        }

        $msg = "已导入 {$imported} 条";
        if ($skipped) {
            $msg .= "，跳过重复 {$skipped} 条";
        }

        return $this->ok(['imported' => $imported, 'skipped' => $skipped, 'errors' => $errors], $msg);
    }

    /** GET /api/rooms/export 导出房源（按当前筛选条件） */
    public function export(Request $request)
    {
        $query = Room::query();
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
        $rows = $query->orderBy('floor')->orderBy('room_no')->get();

        $headers = self::ROOM_IMPORT_HEADERS;
        array_unshift($headers, '序号'); // 统一导出口径：首列序号（导入模板常量不动）
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        foreach ($headers as $i => $h) {
            $sheet->setCellValue($this->colLetter($i + 1).'1', $h);
        }
        $headerStyle = $sheet->getStyle('A1:'.$this->colLetter(count($headers)).'1');
        $headerStyle->getFont()->setBold(true);
        $headerStyle->getFill()->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setARGB('FFD9E1F2');

        foreach ($rows as $r => $row) {
            $values = [
                $row->room_no,
                $row->gender,
                $row->beds,
                $row->lodging_standard,
                $row->dorm_type,
                $row->floor,
                $row->area,
                $row->extended_bed ? '是' : '否',
                $row->updated_by_name,
                $row->updated_at?->format('Y-m-d H:i:s'),
            ];
            $sheet->setCellValue('A'.($r + 2), $r + 1); // 序号
            foreach ($values as $c => $v) {
                $sheet->setCellValue($this->colLetter($c + 2).($r + 2), $v);
            }
        }
        foreach (range(1, count($headers)) as $c) {
            $sheet->getColumnDimension($this->colLetter($c))->setWidth($c === 1 ? 8 : 18);
        }

        $filename = '房源信息导出_'.now()->format('Ymd_His').'.xlsx';
        ob_start();
        (new Xlsx($spreadsheet))->save('php://output');
        $content = ob_get_clean();

        return response($content, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename*=UTF-8''".rawurlencode($filename),
        ]);
    }

    /** Excel 日期/时间归一化：支持日期单元格 / 序列号 / 字符串 */
    private function normalizeDateTime(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if (is_numeric($value)) {
            return gmdate('Y-m-d H:i:s', (int) (($value - 25569) * 86400));
        }
        try {
            return (new \DateTimeImmutable(str_replace(['/', '.'], '-', trim((string) $value))))->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** 1 → A，27 → AA */
    private function colLetter(int $column): string
    {
        $letter = '';
        while ($column > 0) {
            $mod = ($column - 1) % 26;
            $letter = chr(65 + $mod).$letter;
            $column = intdiv($column - $mod, 26);
        }

        return $letter;
    }

    /**
     * POST /api/rooms 添加房源
     * 表单可填列按 新版-房源信息.xlsx：房间号/房间性别/床位数/住宿标准/宿舍类型名称/
     * 楼层/房间面积/是否加长床位；修改人、修改时间由系统自动录入（不接收前端传值）。
     * room_code、type、room_furnitures、remark 为兼容字段，前端不再维护：
     * room_code 自动取 room_no；type 固定 dorm（住宿/房卡依赖）；家具留空。
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'room_no' => ['required', 'string', 'max:50',
                Rule::unique('rooms', 'room_no')
                    ->where($this->sameFloorClosure($request->input('floor')))
                    ->whereNull('deleted_at'),
            ],
            'beds' => ['required', 'integer', 'min:0'],
            'gender' => ['nullable', 'string', 'max:10'],
            'lodging_standard' => ['nullable', 'numeric', 'min:0'],
            'dorm_type' => ['nullable', 'string', 'max:50'],
            'floor' => ['required', 'integer', 'min:0', 'max:200'],
            'area' => ['nullable', 'numeric', 'min:0'],
            'extended_bed' => ['nullable', 'boolean'],
        ], [
            'room_no.required' => '请填写房间号',
            'room_no.unique' => '该楼层的房间号已存在',
            'beds.required' => '请填写床位数',
            'floor.required' => '请填写楼层',
        ]);

        $this->releaseTrashedRoomCode($data['room_no']);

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
            'updated_by_name' => $request->user()?->username,
        ]);

        return $this->ok($this->toRow($room), '已添加');
    }

    /** PUT /api/rooms/{room} 编辑（字段口径同 store，兼容字段不改动） */
    public function update(Request $request, Room $room): JsonResponse
    {
        $data = $request->validate([
            'room_no' => ['required', 'string', 'max:50',
                Rule::unique('rooms', 'room_no')
                    ->where($this->sameFloorClosure($request->input('floor')))
                    ->whereNull('deleted_at')
                    ->ignore($room->id),
            ],
            'beds' => ['required', 'integer', 'min:0'],
            'gender' => ['nullable', 'string', 'max:10'],
            'lodging_standard' => ['nullable', 'numeric', 'min:0'],
            'dorm_type' => ['nullable', 'string', 'max:50'],
            'floor' => ['required', 'integer', 'min:0', 'max:200'],
            'area' => ['nullable', 'numeric', 'min:0'],
            'extended_bed' => ['nullable', 'boolean'],
        ], [
            'room_no.required' => '请填写房间号',
            'room_no.unique' => '该楼层的房间号已存在',
            'beds.required' => '请填写床位数',
            'floor.required' => '请填写楼层',
        ]);

        $this->releaseTrashedRoomCode($data['room_no'], $room->id);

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
            'updated_by_name' => $request->user()?->username,
        ])->save();

        return $this->ok($this->toRow($room->refresh()), '已保存');
    }

    /** DELETE /api/rooms/{room} 删除（有在住学生的不能删） */
    public function destroy(Room $room): JsonResponse
    {
        $living = $room->accommodations()->effectiveLiving()->count();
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
