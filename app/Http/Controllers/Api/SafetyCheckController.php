<?php

namespace App\Http\Controllers\Api;

use App\Enums\CheckResult;
use App\Enums\EmergencyCategory;
use App\Enums\SafetyCategory;
use App\Http\Controllers\Controller;
use App\Models\Room;
use App\Models\SafetyCheck;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\ExportsExcel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * 安全检查列表（需求 §7.1，UI 对齐原型）
 * 一张表承载 6 个子类：检查类（宿舍消防安全检查，
 * 逐房间用电安全表单：房间号 + 检查人员 + 外来排查人员 + 6 项用电检查 + 检查结果 + 整改状态 + 备注）
 * 与事件类（公共秩序 / 财产安全 / 人身安全 / 环境卫生安全 / 突发类安全事件）。
 * 原型无导入 / 模板下载；P3 报表导出增值需求，提供导出接口。
 */
class SafetyCheckController extends Controller
{
    use ApiResponse;
    use ExportsExcel;

    /** 6 项用电安全检查（key / 标签与原型表单一致） */
    public const FIRE_ITEMS = [
        ['key' => 'private_wiring', 'label' => '是否私拉乱接电线', 'en' => 'Private wiring'],
        ['key' => 'strip_overload', 'label' => '插线板是否串联', 'en' => 'Power strip daisy-chaining'],
        ['key' => 'high_wattage', 'label' => '是否使用大于或者等于1000瓦电器设备', 'en' => 'High-wattage appliance (≥1000W)'],
        ['key' => 'power_off', 'label' => '是否人走断电', 'en' => 'Power-off on leaving'],
        ['key' => 'trash_at_door', 'label' => '门口是否存放垃圾、废旧物品', 'en' => 'Block fire exit with trash'],
        ['key' => 'smoke_blocked', 'label' => '遮挡烟感报警器', 'en' => 'Block smoke detector'],
    ];

    /** 房间卫生 4 项评分（等级：优秀/良好/合格/不合格，选填） */
    public const HYGIENE_ITEMS = [
        ['key' => 'floor_clean', 'label' => '室内及卫生间地面干净无痕'],
        ['key' => 'desk_tidy', 'label' => '桌面物品摆放整齐，无杂物'],
        ['key' => 'bed_tidy', 'label' => '床面整洁，床品叠放整齐'],
        ['key' => 'trash_clean', 'label' => '室内垃圾及时清理，无异味'],
    ];

    /** 旧 5 项评分 key（仅用于历史记录兼容映射，不再作为表单项） */
    private const LEGACY_HYGIENE_KEYS = ['desk_floor_clean', 'garbage_sort', 'no_bed_move', 'bathroom_clean'];

    /** GET /api/safety-checks 列表（筛选：类别多选 / 楼层 / 检查结果 / 整改状态 / 日期） */
    public function index(Request $request): JsonResponse
    {
        $query = SafetyCheck::query();

        $categories = array_values(array_filter((array) $request->input('categories', [])));
        if ($categories) {
            $query->whereIn('category', $categories);
        }

        // 检查结果 / 整改状态 / 楼层仅对检查类记录有意义（原型口径；检查类仅宿舍消防安全检查）
        if ($result = $request->input('result')) {
            $query->where('category', SafetyCategory::DORM_FIRE->value)
                ->where('result', $result);
        }
        if ($rectify = $request->input('rectify')) {
            $query->where('category', SafetyCategory::DORM_FIRE->value)
                ->where('result', 'abnormal')
                ->where('rectify', $rectify);
        }
        if ($floor = $request->input('floor')) {
            $roomIds = Room::all()
                ->filter(fn ($r) => self::floorOf($r->room_no) === (int) $floor)
                ->pluck('id');
            $query->whereIn('room_id', $roomIds);
        }
        if ($date = $request->input('date')) {
            $query->whereDate('check_date', $date);
        }

        $paginator = $query->with('room')
            ->orderByDesc('check_date')->orderByDesc('id')
            ->paginate((int) $request->input('pageSize', 10));

        $paginator->setCollection($paginator->getCollection()->map(fn ($c) => $this->toRow($c)));

        return $this->page($paginator);
    }

    /** GET /api/safety-checks/options 字典 + 检查人员 / 房间下拉 + 楼层 */
    public function options(): JsonResponse
    {
        $rooms = Room::orderBy('room_no')->get(['id', 'room_no']);
        $floors = $rooms->map(fn ($r) => self::floorOf($r->room_no))
            ->filter()->unique()->sort()->values();

        return $this->ok([
            'categories' => SafetyCategory::options(),
            'results' => CheckResult::options(),
            'event_categories' => EmergencyCategory::options(),
            'fire_items' => self::FIRE_ITEMS,
            'hygiene_items' => self::HYGIENE_ITEMS,
            'hygiene_grades' => SafetyCheck::HYGIENE_GRADES,
            'rooms' => $rooms->map(fn ($r) => [
                'id' => $r->id,
                'room_no' => $r->room_no,
                'floor' => self::floorOf($r->room_no),
            ])->all(),
            'floors' => $floors->all(),
            'users' => User::withoutBuiltin()->orderBy('username')
                ->get(['id', 'username'])
                ->map(fn ($u) => ['id' => $u->id, 'name' => $u->username])
                ->all(),
        ]);
    }

    /** GET /api/safety-checks/export 导出（复用列表筛选；检查类含 6 项用电检查，事件类含事件字段） */
    public function export(Request $request)
    {
        $query = SafetyCheck::query();

        $categories = array_values(array_filter((array) $request->input('categories', [])));
        if ($categories) {
            $query->whereIn('category', $categories);
        }
        if ($result = $request->input('result')) {
            $query->where('category', SafetyCategory::DORM_FIRE->value)
                ->where('result', $result);
        }
        if ($rectify = $request->input('rectify')) {
            $query->where('category', SafetyCategory::DORM_FIRE->value)
                ->where('result', 'abnormal')
                ->where('rectify', $rectify);
        }
        if ($floor = $request->input('floor')) {
            $roomIds = Room::all()
                ->filter(fn ($r) => self::floorOf($r->room_no) === (int) $floor)
                ->pluck('id');
            $query->whereIn('room_id', $roomIds);
        }
        if ($date = $request->input('date')) {
            $query->whereDate('check_date', $date);
        }

        $rows = $query->with('room')->orderByDesc('check_date')->orderByDesc('id')->get()
            ->map(function ($c) {
                $isEvent = $c->category === SafetyCategory::EMERGENCY;

                return [
                    $c->category->label(),
                    $c->check_date?->format('Y-m-d'),
                    $isEvent ? $c->place : $c->room?->room_no,
                    $isEvent ? $c->event_time?->format('Y-m-d H:i') : $c->result?->label(),
                    $isEvent ? $c->event_category?->label() : ($c->result?->value === 'abnormal' ? $c->rectifyLabel() : '—'),
                    $isEvent ? null : ($c->category->isCheck() ? ($c->external_inspector ?: implode('、', $c->inspectorNames())) : implode('、', $c->inspectorNames())),
                    $isEvent ? $c->person : null,
                    $isEvent ? $c->process : null,
                    $c->remark,
                ];
            })->all();

        $headers = ['类别', '日期', '房间号/地点', '检查结果/事件时间', '整改状态/事件类别', '检查人/外部人员', '当事人', '处理过程', '备注'];

        return $this->xlsxDownload('安全检查导出', $headers, $rows);
    }

    /**
     * GET /api/room-safety/checks?room_id=xx 入室安全检查：某房间的检查记录列表。
     * 只返回宿舍消防安全检查类（dorm_fire），按日期倒序，含全部检查字段。
     */
    public function roomChecks(Request $request): JsonResponse
    {
        $query = SafetyCheck::query()
            ->where('category', SafetyCategory::DORM_FIRE->value)
            ->with('room');

        if ($roomId = $request->input('room_id')) {
            $query->where('room_id', $roomId);
        }
        if ($kw = trim((string) $request->input('keyword', ''))) {
            $query->where(function ($q) use ($kw) {
                $q->where('remark', 'like', "%{$kw}%")
                    ->orWhere('rectify_measure', 'like', "%{$kw}%")
                    ->orWhere('external_inspector', 'like', "%{$kw}%");
            });
        }
        if ($rectify = $request->input('rectify')) {
            $query->where('rectify', $rectify);
        }
        if ($date = $request->input('date')) {
            $query->whereDate('check_date', $date);
        }

        $paginator = $query->orderByDesc('check_date')->orderByDesc('id')
            ->paginate((int) $request->input('pageSize', 10));
        $paginator->setCollection($paginator->getCollection()->map(fn ($c) => $this->toRow($c)));

        return $this->page($paginator);
    }

    /** GET /api/room-safety/checks/{safetyCheck} 入室安全检查：单条详情 */
    public function roomShow(SafetyCheck $safetyCheck): JsonResponse
    {
        return $this->ok($this->toRow($safetyCheck->load('room')));
    }

    /**
     * GET /api/room-safety/checks/export 入室安全检查：历史检查导出。
     * 复用 roomChecks 的筛选口径（房间 + 日期 + 整改状态），导出当前筛选下的全部记录（不分页），
     * 列与历史检查表格一致；序号由 xlsxDownload 自动补。
     */
    public function roomChecksExport(Request $request)
    {
        $query = SafetyCheck::query()
            ->where('category', SafetyCategory::DORM_FIRE->value)
            ->with('room');

        if ($roomId = $request->input('room_id')) {
            $query->where('room_id', $roomId);
        }
        if ($rectify = $request->input('rectify')) {
            $query->where('rectify', $rectify);
        }
        if ($date = $request->input('date')) {
            $query->whereDate('check_date', $date);
        }

        // 图片列在 Excel 里无法直接显示（导出的是相对路径，点不开），故不导出图片
        $rows = $query->orderByDesc('check_date')->orderByDesc('id')->get()
            ->map(function ($c) {
                return [
                    $c->check_date?->format('Y-m-d'),
                    implode('、', $c->inspectorNames()),
                    $c->remark,
                    $c->rectify_measure.($c->confiscated_items ? '（没收：'.$c->confiscated_items.'）' : ''),
                    $c->hygieneGradeLabel() ?? '—',
                    $c->rectifyLabel(),
                ];
            })->all();

        $roomNo = $request->input('room_no') ?: '房间';
        $headers = ['检查日期', '检查人员', '隐患问题描述', '采取措施', '房间卫生等级', '状态'];

        return $this->xlsxDownload($roomNo.'历史检查', $headers, $rows);
    }

    /**
     * GET /api/inspection-rectify 检查问题清单及整改：当前登录人参与的异常检查汇总（只读）。
     * 固定口径：检查人员包含当前登录人 + 宿舍消防安全检查 + 结果异常（只有 abnormal 才有整改状态）。
     * rectify 默认 pending，显式传空字符串表示全部；支持房间/楼层/日期/关键词筛选。
     */
    public function rectifyList(Request $request): JsonResponse
    {
        $paginator = $this->rectifyQuery($request)
            ->orderByDesc('check_date')->orderByDesc('id')
            ->paginate((int) $request->input('pageSize', 10));
        $paginator->setCollection($paginator->getCollection()->map(fn ($c) => $this->toRow($c)));

        return $this->page($paginator);
    }

    /**
     * GET /api/inspection-rectify/export 导出当前筛选下的全部问题（不分页，列与列表一致）。
     */
    public function rectifyExport(Request $request)
    {
        $rows = $this->rectifyQuery($request)
            ->orderByDesc('check_date')->orderByDesc('id')->get()
            ->map(fn ($c) => [
                $c->room?->room_no,
                $c->check_date?->format('Y-m-d'),
                implode('、', $c->inspectorNames()),
                $c->remark,
                $c->rectify_measure.($c->confiscated_items ? '（没收：'.$c->confiscated_items.'）' : ''),
                $c->rectifyLabel(),
            ])->all();

        $headers = ['房间号', '检查日期', '检查人员', '隐患问题描述', '采取措施', '状态'];

        return $this->xlsxDownload('检查问题清单', $headers, $rows);
    }

    /** GET /api/inspection-rectify/{safetyCheck} 清单详情（只读） */
    public function rectifyShow(Request $request, SafetyCheck $safetyCheck): JsonResponse
    {
        abort_unless(in_array((int) $request->user()->id, array_map('intval', $safetyCheck->inspector_ids ?? []), true), 404);

        return $this->ok($this->toRow($safetyCheck->load('room')));
    }

    /** 清单/导出共用的筛选口径：检查人员包含本人 + 消防检查 + 结果异常 + 状态/房间/日期/关键词 */
    private function rectifyQuery(Request $request)
    {
        $query = SafetyCheck::query()
            ->where('category', SafetyCategory::DORM_FIRE->value)
            ->where('result', 'abnormal')
            ->whereJsonContains('inspector_ids', (int) $request->user()->id)
            ->with('room');

        $rectify = $request->input('rectify', 'pending');
        if ($rectify !== '' && $rectify !== null) {
            $query->where('rectify', $rectify);
        }
        if ($roomId = $request->input('room_id')) {
            $query->where('room_id', $roomId);
        }
        if ($floor = $request->input('floor')) {
            $roomIds = Room::all()
                ->filter(fn ($r) => self::floorOf($r->room_no) === (int) $floor)
                ->pluck('id');
            $query->whereIn('room_id', $roomIds);
        }
        if ($date = $request->input('date')) {
            $query->whereDate('check_date', $date);
        }
        if ($kw = trim((string) $request->input('keyword', ''))) {
            $query->where(function ($q) use ($kw) {
                $q->where('remark', 'like', "%{$kw}%")
                    ->orWhere('rectify_measure', 'like', "%{$kw}%")
                    ->orWhere('external_inspector', 'like', "%{$kw}%");
            });
        }

        return $query;
    }

    /** POST /api/safety-checks 新增 */
    public function store(Request $request): JsonResponse
    {
        $category = SafetyCategory::tryFrom((string) $request->input('category', ''));
        if (! $category) {
            return $this->fail(1001, '请选择检查类别');
        }

        $data = $request->validate($this->rules($category), $this->messages($category));
        $data = $this->normalize($data, $category);
        $data['created_by'] = $request->user()->id;

        $check = SafetyCheck::create($data);

        return $this->ok($this->toRow($check->refresh()), '已添加');
    }

    /** PUT /api/safety-checks/{safetyCheck} 编辑 */
    public function update(Request $request, SafetyCheck $safetyCheck): JsonResponse
    {
        $category = SafetyCategory::tryFrom((string) $request->input('category', '')) ?: $safetyCheck->category;

        $data = $request->validate($this->rules($category), $this->messages($category));
        $data = $this->normalize($data, $category);

        $safetyCheck->fill($data)->save();

        return $this->ok($this->toRow($safetyCheck->refresh()), '已保存');
    }

    /** DELETE /api/safety-checks/{safetyCheck} 删除 */
    public function destroy(SafetyCheck $safetyCheck): JsonResponse
    {
        $safetyCheck->delete();

        return $this->ok(null, '已删除');
    }

    /** POST /api/safety-checks/upload 现场图片上传 */
    public function upload(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'image', 'mimes:jpg,jpeg,png', 'max:5120'],
        ], [
            'file.required' => '请选择要上传的图片',
            'file.image' => '只能上传图片文件',
            'file.mimes' => '仅支持 jpg / png 格式',
            'file.max' => '单张图片不能超过 5MB',
        ]);

        $path = $request->file('file')->store('safety', 'local');
        $name = basename($path);

        return $this->ok(['name' => $name, 'url' => "/api/safety-checks/image?name={$name}"], '上传成功');
    }

    /** GET /api/safety-checks/image?name=xxx.png 读取图片（不带后缀，兼容 php -S） */
    public function image(Request $request)
    {
        $name = (string) $request->input('name', '');
        if (! preg_match('/^[A-Za-z0-9_\-]{10,80}\.(jpg|jpeg|png)$/', $name)) {
            abort(404);
        }

        $disk = Storage::disk('local');
        if (! $disk->exists("safety/{$name}")) {
            abort(404);
        }

        return response()->file($disk->path("safety/{$name}"), ['Cache-Control' => 'private, max-age=86400']);
    }

    /** 房间号 → 楼层（原型口径：如 A栋301室 → 3 层） */
    public static function floorOf(string $roomNo): ?int
    {
        if (! preg_match('/(\d+)室/', $roomNo, $m)) {
            return null;
        }

        return intdiv((int) $m[1], 100);
    }

    private function rules(SafetyCategory $category): array
    {
        $base = [
            'category' => ['required', 'in:'.implode(',', array_column(SafetyCategory::cases(), 'value'))],
            'check_date' => ['required', 'date'],
        ];

        if ($category->isCheck()) {
            return $base + [
                'room_id' => ['required', 'exists:rooms,id'],
                'inspector_ids' => ['required', 'array', 'min:1'],
                'inspector_ids.*' => ['integer', 'exists:users,id'],
                'external_inspector' => ['nullable', 'string', 'max:200'],
                'result' => ['required', 'in:normal,abnormal'],
                'rectify' => ['nullable', 'in:done,pending'],
                'remark' => ['nullable', 'string', 'max:500'],
                // 入室安全检查：7 个勾选项全部要在规则里声明，否则 validate() 会丢弃未声明字段
                'private_wiring' => ['nullable', 'boolean'],
                'strip_overload' => ['nullable', 'boolean'],
                'high_wattage' => ['nullable', 'boolean'],
                'other_appliance' => ['nullable', 'boolean'],
                'power_off' => ['nullable', 'boolean'],
                'trash_at_door' => ['nullable', 'boolean'],
                'smoke_blocked' => ['nullable', 'boolean'],
                'rectify_measure' => ['nullable', 'string', 'max:1000'],
                'confiscated_items' => ['nullable', 'string', 'max:500'],
                'hygiene_items' => ['nullable', 'array'],
                'hygiene_items.*' => ['nullable', 'in:'.implode(',', array_keys(SafetyCheck::HYGIENE_GRADES))],
                'images' => ['nullable', 'array'],
                'images.*' => ['string', 'max:120'],
            ];
        }

        $event = [
            'event_desc' => ['required', 'string'],
            'event_time' => ['required', 'date'],
            'place' => ['nullable', 'string', 'max:200'],
            'person' => ['nullable', 'string', 'max:200'],
            'process' => ['nullable', 'string'],
            'images' => ['nullable', 'array'],
            'images.*' => ['string', 'max:120'],
        ];

        if ($category === SafetyCategory::EMERGENCY) {
            $event['event_category'] = ['required', 'in:fire,health,mental,disaster,mass'];
        }

        return $base + $event;
    }

    private function messages(SafetyCategory $category): array
    {
        return [
            'check_date.required' => '请选择检查日期',
            'room_id.required' => '请选择房间号',
            'inspector_ids.required' => '请选择检查人员',
            'inspector_ids.min' => '请选择检查人员',
            'result.required' => '请选择检查结果',
            'rectify.in' => '整改状态不正确',
            'event_desc.required' => '请填写事件描述',
            'event_time.required' => '请选择事件时间',
            'event_category.required' => '请选择事件类别',
        ];
    }

    /**
     * 历史 5 项卫生评分映射到新 4 项（不改库数据，只做读取/保存兼容）。
     * 旧 desk_floor_clean 同时涉及地面与桌面，bathroom_clean 涉及地面；
     * 两者共同映射到 floor_clean 时取较低等级，避免抬高历史评分。
     */
    private function mapLegacyHygieneItems(?array $items): array
    {
        if (! $items) {
            return [];
        }

        $grades = SafetyCheck::HYGIENE_GRADES;
        $scores = SafetyCheck::HYGIENE_SCORES;
        $valid = fn ($v) => is_string($v) && isset($grades[$v]);
        $lower = fn (?string $a, ?string $b) => $a === null ? $b
            : ($b === null ? $a : ($scores[$a] <= $scores[$b] ? $a : $b));
        $pick = fn (string $key) => $valid($items[$key] ?? null) ? $items[$key] : null;

        $newKeys = array_column(self::HYGIENE_ITEMS, 'key');
        $hasLegacy = array_intersect(self::LEGACY_HYGIENE_KEYS, array_keys($items)) !== [];
        if (! $hasLegacy) {
            return array_filter(
                array_intersect_key($items, array_flip($newKeys)),
                $valid
            );
        }

        $mapped = [
            'floor_clean' => $lower($pick('desk_floor_clean'), $pick('bathroom_clean')),
            'desk_tidy' => $pick('desk_floor_clean'),
            'bed_tidy' => $pick('bed_tidy'),
            'trash_clean' => $pick('garbage_sort'),
        ];
        // 若同时含新 key，以新 key 为准
        foreach ($newKeys as $key) {
            if ($pick($key) !== null) {
                $mapped[$key] = $pick($key);
            }
        }

        return array_filter($mapped, fn ($v) => $v !== null);
    }

    /** 按类别清洗：检查类清空事件字段，事件类清空检查字段 */
    private function normalize(array $data, SafetyCategory $category): array
    {
        if ($category->isCheck()) {
            // 检查结果 = 正常时，整改状态无意义，置空（原型：正常时整改状态禁用）
            if (($data['result'] ?? '') === 'normal') {
                $data['rectify'] = null;
            }
            // 房间卫生综合等级按 4 项分值求平均后四舍五入派生，选填；旧 key 兼容映射
            $data['hygiene_items'] = $this->mapLegacyHygieneItems($data['hygiene_items'] ?? null);
            $data['hygiene_grade'] = SafetyCheck::computeHygieneGrade($data['hygiene_items']);
            // 仅在「是否没收违规物品」选「是」时保留没收物品说明
            if (($data['rectify_measure'] ?? null) !== '是') {
                $data['confiscated_items'] = null;
            }
            $nulls = [
                'event_desc', 'event_time', 'place', 'person', 'process', 'event_category',
                'scope_range', 'location', 'content', 'summary',
            ];
        } else {
            $nulls = [
                'room_id', 'external_inspector', 'rectify', 'rectify_measure', 'confiscated_items', 'hygiene_items', 'hygiene_grade', 'other_appliance',
                'private_wiring', 'strip_overload', 'high_wattage', 'power_off', 'trash_at_door', 'smoke_blocked',
                'scope_range', 'location', 'content', 'result', 'summary', 'inspector_ids',
            ];
            if ($category !== SafetyCategory::EMERGENCY) {
                $nulls[] = 'event_category';
            }
        }

        foreach ($nulls as $field) {
            $data[$field] = null;
        }

        return $data;
    }

    private function toRow(SafetyCheck $c): array
    {
        $items = [];
        foreach (self::FIRE_ITEMS as $it) {
            $items[$it['key']] = [
                'label' => $it['label'],
                'value' => $c->{$it['key']},
                'text' => $c->{$it['key']} === null ? null : ($c->{$it['key']} ? '是' : '否'),
            ];
        }

        return [
            'id' => $c->id,
            'category' => $c->category->value,
            'category_label' => $c->category->label(),
            'kind' => $c->category->kind(),
            'check_date' => $c->check_date?->format('Y-m-d'),
            'room_id' => $c->room_id,
            'room_no' => $c->room?->room_no,
            'floor' => $c->room ? self::floorOf($c->room->room_no) : null,
            'fire_items' => $items,
            'result' => $c->result?->value,
            'result_label' => $c->result?->label(),
            'result_type' => $c->result?->tagType(),
            'rectify' => $c->rectify,
            'rectify_label' => $c->rectifyLabel(),
            'rectify_measure' => $c->rectify_measure,
            'confiscated_items' => $c->confiscated_items,
            'hygiene_items' => $this->mapLegacyHygieneItems($c->hygiene_items),
            'hygiene_grade' => $c->hygiene_grade,
            'hygiene_grade_label' => $c->hygieneGradeLabel(),
            'high_wattage' => $c->high_wattage,
            'other_appliance' => $c->other_appliance,
            'external_inspector' => $c->external_inspector,
            'remark' => $c->remark,
            'inspector_ids' => $c->inspector_ids ?? [],
            'inspectors' => $c->inspectorNames(),
            'inspectors_text' => implode('、', $c->inspectorNames()),
            'event_desc' => $c->event_desc,
            'event_time' => $c->event_time?->format('Y-m-d H:i'),
            'place' => $c->place,
            'person' => $c->person,
            'process' => $c->process,
            'images' => array_map(fn ($n) => "/api/safety-checks/image?name={$n}", $c->images ?? []),
            'event_category' => $c->event_category?->value,
            'event_category_label' => $c->event_category?->label(),
            'creator' => $c->creator?->username,
            'created_at' => $c->created_at?->format('Y-m-d H:i'),
            'updated_at' => $c->updated_at?->format('Y-m-d H:i'),
        ];
    }
}
