<?php

namespace App\Http\Controllers\Api;

use App\Enums\AccommodationStatus;
use App\Enums\RoomType;
use App\Enums\TodoStatus;
use App\Enums\TodoType;
use App\Http\Controllers\Controller;
use App\Models\Accommodation;
use App\Models\AccommodationFlow;
use App\Models\AccommodationRequest;
use App\Models\Room;
use App\Models\Todo;
use App\Models\TodoAssignee;
use App\Models\User;
use App\Services\HandoverService;
use App\Support\ApiResponse;
use App\Support\WorkloadRecorder;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * 住宿管理（需求 §5.2）
 * 三视图：房间列表 / 房间详情（当前在住）/ 历史记录
 * 三种业务：入住 / 退宿 / 调宿
 */
class AccommodationController extends Controller
{
    use ApiResponse;

    /** GET /api/accommodations 房间维度列表（筛选：房间号 / 状态是否满 / 业务类型） */
    public function index(Request $request): JsonResponse
    {
        $roomNo = trim((string) $request->input('room_no', ''));
        $fullStatus = $request->input('full_status'); // full / available
        $bizType = $request->input('biz_type');       // checkin / checkout / transfer

        $rooms = Room::withCount([
            'accommodations as living_count' => fn ($q) => $this->applyEffectiveLiving($q),
        ])
            // 住宿业务只面向宿舍（需求 §5.2）：库房/厨房/晾衣间/办公室等房源不出现在住宿管理
            ->where('type', RoomType::DORM)
            ->when($roomNo, fn ($q) => $q->where('room_no', 'like', "%{$roomNo}%"))
            ->when($bizType, fn ($q) => $q->whereHas(
                'accommodations',
                fn ($q2) => $q2->where('biz_type', $bizType)
            ))
            ->orderBy('room_code')
            ->get();

        $filtered = $rooms->filter(function ($room) use ($fullStatus) {
            if ($fullStatus === 'full') {
                return $room->living_count >= (int) $room->beds;
            }
            if ($fullStatus === 'available') {
                return $room->living_count < (int) $room->beds;
            }

            return true;
        })->values();

        $page = max(1, (int) $request->input('page', 1));
        $pageSize = (int) $request->input('pageSize', 10);
        $total = $filtered->count();
        $items = $filtered->slice(($page - 1) * $pageSize, $pageSize)->values();

        return $this->ok([
            'list' => $items->map(function ($room) {
                $full = $room->living_count >= (int) $room->beds;

                return [
                    'id' => $room->id,
                    'room_no' => $room->room_no,
                    'room_code' => $room->room_code,
                    'beds' => $room->beds,
                    'living_count' => $room->living_count,
                    'count_text' => $room->living_count.' / '.$room->beds.' 人',
                    'is_full' => $full,
                    'status_text' => $full ? '已满' : '有空床',
                    'status_tag' => $full ? 'success' : 'primary',
                    'created_at' => $room->created_at?->format('Y-m-d H:i'),
                    'updated_at' => $room->updated_at?->format('Y-m-d H:i'),
                ];
            })->all(),
            'total' => $total,
            'page' => $page,
            'pageSize' => $pageSize,
        ]);
    }

    /**
     * GET /api/accommodations/people 按人列表（住宿管理主视图）。
     * 一个列表展示全部在住人员，手续未完成(is_procedure_done=0)优先排前。
     * 参数：keyword=姓名/学号、stay_status=住宿状态、page/pageSize；tab 兼容旧过滤(todo=未完成/done=已完成)，不传则不过滤。
     */
    public function people(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'stay_status' => ['nullable', 'in:pending_checkin,normal,pending_checkout,moved_out'],
        ]);
        $keyword = trim((string) $request->input('keyword', ''));

        $query = Accommodation::with('room');
        // 历史记录（调宿/退宿留下的 moved_out）不进列表：留痕在流水表，住宿表只放当前状态
        $query->where('status', '!=', AccommodationStatus::MOVED_OUT);
        // 兼容旧版 tab 参数：显式传入才过滤；不传则展示全部（新口径）
        if ($request->filled('tab')) {
            $query->where('is_procedure_done', $request->input('tab') === 'done');
        }
        if ($stayStatus = $validated['stay_status'] ?? null) {
            $this->applyStayStatusFilter($query, $stayStatus);
        }
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->where('name', 'like', "%{$keyword}%")
                    ->orWhere('student_no', 'like', "%{$keyword}%");
            });
        }

        // 手续未完成优先（is_procedure_done=0 在前），其次按入住时间倒序
        $paginator = $query->orderBy('is_procedure_done')->orderByDesc('check_in_at')->orderByDesc('id')
            ->paginate((int) $request->input('pageSize', 10));

        $paginator->setCollection($paginator->getCollection()->map(fn ($a) => $this->toRow($a)));

        return $this->page($paginator);
    }

    /** GET /api/accommodations/{accommodation} 单人详情（xlsx 全字段 + 表单字段） */
    public function show(Accommodation $accommodation): JsonResponse
    {
        return $this->ok($this->toRow($accommodation->load('room')));
    }

    /**
     * POST /api/accommodations/{accommodation}/transfer 调宿（去掉原房间号，只选新房间）。
     * 原地更新：直接把当前记录换到新房间/床位，不再产生第二条记录；
     * 调宿前的来源房间留痕写流水表（from_room_no）。受目标房间容量约束。
     */
    public function transfer(Request $request, Accommodation $accommodation): JsonResponse
    {
        $data = $request->validate([
            'room_id' => ['required', 'exists:rooms,id'],
            'check_in_at' => ['required', 'date'],
            'bed_no' => ['required', 'integer', 'min:1'],
            'has_transfer_application' => ['nullable', 'boolean'],
            'card_transferred' => ['nullable', 'boolean'],
            'is_belongings_cleared' => ['nullable', 'boolean'],
            'furniture_state' => ['nullable', 'in:complete,missing,damaged'],
            'remark' => ['nullable', 'string', 'max:500'],
            'planned_transfer_at' => ['nullable', 'date'],
        ], [
            'room_id.required' => '请选择新房间',
            'check_in_at.required' => '请选择调宿时间',
            'bed_no.required' => '请填写床位号',
            'bed_no.integer' => '床位号需为正整数',
            'bed_no.min' => '床位号需为正整数',
        ]);

        // 计划调宿：仅登记计划并写预调宿流水，到期由定时任务执行真换房（不写工作量/待办）
        if (! empty($data['planned_transfer_at']) && Carbon::parse($data['planned_transfer_at'])->gt(Carbon::today())) {
            $accommodation->fill($this->existingColumnsOnly([
                'planned_transfer_at' => $data['planned_transfer_at'],
                'planned_room_id' => $data['room_id'],
                'planned_bed_no' => $data['bed_no'],
                'transfer_finalized_at' => null,
                'created_by_name' => $request->user()?->username,
            ]))->save();

            $targetRoom = Room::find($data['room_id']);
            $this->writeFlow($accommodation->refresh(), 'transfer', now()->toDateTimeString(), [
                'from_room_no' => $accommodation->room?->room_no,
                'room_no' => $targetRoom?->room_no,
                'bed_no' => $data['bed_no'],
                'remark' => '计划调宿日期：'.$data['planned_transfer_at'],
                '_stage' => 'pre',
            ], $request->user()?->username);

            return $this->ok($this->toRow($accommodation->refresh()), '计划调宿已登记，到期自动办理');
        }

        $operatorName = $request->user()?->username;
        [$result, $fromRoomNo] = DB::transaction(function () use ($accommodation, $data, $operatorName) {
            $room = Room::findOrFail($data['room_id']);
            $this->assertRoomNotFull($room, $accommodation->id);

            $fromRoomId = $accommodation->room_id; // 来源房间留痕（更新前取）
            $fromRoomNo = $accommodation->room?->room_no; // 来源房间留痕（更新前取）

            // 原地更新：同一条记录换到新房间/床位，住宿表只保留当前状态
            $accommodation->update($this->existingColumnsOnly([
                'room_id' => $data['room_id'],
                'bed_no' => $data['bed_no'],
                'check_in_at' => $data['check_in_at'],
                'check_out_at' => null, // 换房后原退宿计划作废
                'original_room_no' => null, // 用户确认去掉原房间号
                'biz_type' => 'transfer',
                'status' => AccommodationStatus::LIVING,
                'planned_transfer_at' => null,
                'planned_room_id' => null,
                'planned_bed_no' => null,
                'transfer_finalized_at' => now(),
                'remark' => $data['remark'] ?? $accommodation->remark,
                // 调宿办理字段（精简弹窗）
                'has_transfer_application' => $data['has_transfer_application'] ?? null,
                'card_transferred' => $data['card_transferred'] ?? null,
                'is_belongings_cleared' => $data['is_belongings_cleared'] ?? null,
                'furniture_state' => $data['furniture_state'] ?? null,
                'created_by_name' => $operatorName, // 操作人=本次调宿办理人
            ]));
            \App\Services\RoomVacancyService::clearIfOccupied($data['room_id']);
            \App\Services\RoomVacancyService::markVacatedIfEmpty($fromRoomId);

            return [$accommodation->refresh(), $fromRoomNo];
        });

        $this->writeFlow($result, 'transfer', $data['check_in_at'], [
            'from_room_no' => $fromRoomNo,
            'room_no' => $result->room?->room_no,
            'bed_no' => $data['bed_no'],
            'has_transfer_application' => $data['has_transfer_application'] ?? null,
            'card_transferred' => $data['card_transferred'] ?? null,
            'is_belongings_cleared' => $data['is_belongings_cleared'] ?? null,
            'furniture_state' => $data['furniture_state'] ?? null,
            'remark' => $data['remark'] ?? null,
            '_request_id' => $request->input('_request_id'),
        ]);

        WorkloadRecorder::accommodation($result, 'transfer', $request->user());

        return $this->ok($this->toRow($result), '调宿已保存');
    }

    /**
     * POST /api/accommodations/{accommodation}/checkout 退宿（两段式第一段）。
     * 写退宿时间与退宿办理字段；status 仍保持 living（待退宿仍占床位），
     * 到期(<=今天)后由 effectiveLiving/toRow 自动判定为已退宿并释放床位。
     */
    public function checkout(Request $request, Accommodation $accommodation): JsonResponse
    {
        $data = $request->validate([
            'check_out_at' => ['required', 'date'],
            'access_action' => ['nullable', 'in:cancel,keep'],
            'has_checkout_order' => ['nullable', 'boolean'],
            'card_returned' => ['nullable', 'boolean'],
            'is_belongings_cleared' => ['nullable', 'boolean'],
            'furniture_state' => ['nullable', 'in:complete,missing,damaged'],
            'remark' => ['nullable', 'string', 'max:500'],
        ], [
            'check_out_at.required' => '请选择退宿时间',
        ]);

        $accommodation->fill($this->existingColumnsOnly([
            'check_out_at' => $data['check_out_at'],
            'created_by_name' => $request->user()?->username, // 操作人=本次退宿办理人
            'access_action' => $data['access_action'] ?? null,
            'has_checkout_order' => $data['has_checkout_order'] ?? null,
            'card_returned' => $data['card_returned'] ?? null,
            'is_belongings_cleared' => $data['is_belongings_cleared'] ?? null,
            'furniture_state' => $data['furniture_state'] ?? null,
            'remark' => $data['remark'] ?? $accommodation->remark,
            'biz_type' => 'checkout',
            'checkout_finalized_at' => now(), // 人工已办结，定时任务不重复写流水/工作量
            'planned_transfer_at' => null,
            'planned_room_id' => null,
            'planned_bed_no' => null,
            'transfer_finalized_at' => null,
            // status 保持 living：待退宿未到期仍占床位
        ]))->save();

        $fresh = $accommodation->refresh();
        $this->writeFlow($fresh, 'checkout', $data['check_out_at'], $data + [
            '_request_id' => $request->input('_request_id'),
        ]);
        WorkloadRecorder::accommodation($fresh, 'checkout', $request->user());
        // 到期当日立即释放床位时直接触发待保洁；未来到期由定时任务 syncAll 覆盖
        \App\Services\RoomVacancyService::markVacatedIfEmpty($fresh->room_id);

        return $this->ok($this->toRow($fresh), '退宿已保存');
    }

    /**
     * 住宿状态筛选：与 Accommodation::stayStatusInfo() 的派生优先级保持一致。
     * 在 SQL 层过滤后再分页，避免先取全量再过滤导致 total/页码错误。
     */
    private function applyStayStatusFilter($query, string $stayStatus): void
    {
        if ($stayStatus === 'moved_out') {
            $query->whereDate('check_out_at', '<=', Carbon::today());

            return;
        }

        if ($stayStatus === 'pending_checkout') {
            $query->where(function ($q) {
                $q->where('check_out_at', '>', Carbon::today())
                    ->orWhere(function ($q2) {
                        $q2->whereNull('check_out_at')->where('stay_status', 'pending_checkout');
                    });
            });

            return;
        }
        $query->whereNull('check_out_at');
        if ($stayStatus === 'normal') {
            $query->where(function ($q) {
                $q->where(function ($q2) {
                    $q2->where('is_procedure_done', true)->whereNotNull('check_in_at');
                })->orWhere('stay_status', 'normal');
            });

            return;
        }
        if ($stayStatus === 'pending_checkin') {
            $query->where(function ($q) {
                $q->where(function ($q2) {
                    $q2->where('is_procedure_done', false)->orWhereNull('check_in_at');
                })->where(function ($q2) {
                    $q2->where(function ($q3) {
                        $q3->whereNull('stay_status')->orWhere('stay_status', '!=', 'normal');
                    })->where(function ($q3) {
                        $q3->whereNull('stay_status')->orWhere('stay_status', '!=', 'pending_checkout');
                    });
                });
            });
        }
    }

    /**
     * 有效在住条件：status=living 且退宿时间未到期。
     * 用于床位占用统计、在住列表，与 Accommodation::scopeEffectiveLiving 口径一致。
     */
    private function applyEffectiveLiving($query)
    {
        return $query->where('status', AccommodationStatus::LIVING)
            ->where(function ($q) {
                $q->whereNull('check_out_at')->orWhere('check_out_at', '>', Carbon::today());
            });
    }

    /**
     * 写一条住宿流水账单（入住/调宿/退宿）。只记录，暂不展示。
     */
    public function writeFlow(Accommodation $a, string $action, ?string $actionAt, array $extra = [], ?string $operatorName = null): void
    {
        // 流水是「只记录、暂不展示」的辅助功能，绝不能因它失败而阻断调宿/退宿主业务。
        // 典型场景：线上尚未执行建表 SQL（accommodation_flows 不存在）。此时记日志跳过即可。
        try {
            if (! Schema::hasTable('accommodation_flows')) {
                Log::warning('住宿流水表不存在，跳过流水记录：accommodation_flows');
                return;
            }
            $stage = ($extra['_stage'] ?? null) === 'pre' ? 'pre' : 'complete';
            $requestId = $extra['_request_id'] ?? null;
            $labelMap = ['checkin' => '入住', 'transfer' => '调宿', 'checkout' => '退宿'];
            $baseLabel = $labelMap[$action] ?? $action;
            $preLabels = ['checkin' => '预安排入住', 'transfer' => '预调宿', 'checkout' => '预退宿'];
            $payload = [
                'accommodation_id' => $a->id,
                'student_no' => $a->student_no,
                'name' => $a->name,
                'action' => $action,
                'action_label' => $stage === 'pre' ? ($preLabels[$action] ?? $baseLabel) : '办理'.$baseLabel,
                'room_id' => $a->room_id,
                'room_no' => $extra['room_no'] ?? $a->room?->room_no,
                'from_room_no' => $extra['from_room_no'] ?? $a->original_room_no,
                'action_at' => $actionAt,
                'operator' => $operatorName ?? request()->user()?->username,
                'is_belongings_cleared' => $extra['is_belongings_cleared'] ?? null,
                'furniture_state' => $extra['furniture_state'] ?? null,
                'has_transfer_application' => $extra['has_transfer_application'] ?? null,
                'has_checkout_order' => $extra['has_checkout_order'] ?? null,
                'remark' => $extra['remark'] ?? $a->remark,
            ];
            // 后补列：线上已建旧表可能没有，做列存在判断避免写流水失败
            if (Schema::hasColumn('accommodation_flows', 'bed_no')) {
                $payload['bed_no'] = $extra['bed_no'] ?? $a->bed_no;
            }
            foreach (['card_returned', 'card_transferred'] as $column) {
                if (Schema::hasColumn('accommodation_flows', $column)) {
                    $payload[$column] = $extra[$column] ?? null;
                }
            }
            if (Schema::hasColumn('accommodation_flows', 'stage')) {
                $payload['stage'] = $stage;
                $payload['request_id'] = $requestId;
                $payload['source_flow_id'] = $extra['_source_flow_id'] ?? null;
                if ($stage === 'complete' && $requestId && empty($payload['source_flow_id'])) {
                    $payload['source_flow_id'] = AccommodationFlow::where('request_id', $requestId)
                        ->where('stage', 'pre')->latest('id')->value('id');
                }
            }
            AccommodationFlow::create($payload);
        } catch (\Throwable $e) {
            // 任何流水写入异常都只记录、不影响主流程
            Log::warning('住宿流水写入失败（不影响主业务）：'.$e->getMessage());
        }
    }

    /** GET /api/accommodations/rooms/{room}/detail 该房间当前在住学生 */
    public function detail(Room $room): JsonResponse
    {
        $list = Accommodation::with('room')
            ->where('room_id', $room->id)
            ->effectiveLiving()
            ->orderByDesc('check_in_at')
            ->orderBy('id')
            ->get()
            ->map(fn ($a) => $this->toRow($a))
            ->all();

        return $this->ok([
            'room' => [
                'id' => $room->id,
                'room_no' => $room->room_no,
                'beds' => $room->beds,
                'living_count' => count($list),
            ],
            'list' => $list,
        ]);
    }

    /** GET /api/accommodations/rooms/{room}/history 该房间住过的学生 */
    public function history(Room $room): JsonResponse
    {
        $list = Accommodation::with('room')
            ->where('room_id', $room->id)
            ->where('status', AccommodationStatus::MOVED_OUT)
            ->orderByDesc('check_out_at')
            ->orderBy('id')
            ->get()
            ->map(fn ($a) => $this->toRow($a))
            ->all();

        return $this->ok([
            'room' => ['id' => $room->id, 'room_no' => $room->room_no, 'beds' => $room->beds],
            'list' => $list,
        ]);
    }

    /** POST /api/accommodations 住宿登记（入住 / 退宿 / 调宿） */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(), $this->messages());
        $this->validateBizRequired($request, $data['biz_type']);

        $operatorName = $request->user()?->username;
        $result = DB::transaction(function () use ($data, $operatorName) {
            $biz = $data['biz_type'];
            $room = Room::findOrFail($data['room_id']);

            // 入住 / 调宿：目标房间床位已满则拒绝（需求 §5.2 房间容量上限）
            if (in_array($biz, ['checkin', 'transfer'], true)) {
                $this->assertRoomNotFull($room);
            }

            // 退宿：原记录原地写退宿时间（status 保持 living，到期由查询口径判定搬离并释放床位）
            if ($biz === 'checkout' && ($data['source_id'] ?? null)) {
                $origin = Accommodation::findOrFail($data['source_id']);
                $origin->fill($this->bizFields($data, 'checkout'));
                $origin->status = AccommodationStatus::LIVING;
                $origin->biz_type = 'checkout';
                $origin->created_by_name = $operatorName;
                $origin->checkout_finalized_at = now();
                $origin->planned_transfer_at = null;
                $origin->planned_room_id = null;
                $origin->planned_bed_no = null;
                $origin->transfer_finalized_at = null;
                $origin->save();

                $origin->refresh();
                $this->writeFlow($origin, 'checkout', $origin->check_out_at, $data);
                \App\Services\RoomVacancyService::markVacatedIfEmpty($origin->room_id);

                return $origin;
            }

            // 调宿：原记录原地换房（来源房间留痕写流水表），不再产生第二条记录
            if ($biz === 'transfer' && ($data['source_id'] ?? null)) {
                $origin = Accommodation::findOrFail($data['source_id']);
                $fromRoomId = $origin->room_id;
                $fromRoomNo = $origin->room?->room_no;
                $origin->fill($this->existingColumnsOnly([
                    'room_id' => $data['room_id'],
                    'check_in_at' => $data['check_in_at'] ?? $origin->check_in_at,
                    'check_out_at' => null,
                    'biz_type' => 'transfer',
                    'status' => AccommodationStatus::LIVING,
                    'planned_transfer_at' => null,
                    'planned_room_id' => null,
                    'planned_bed_no' => null,
                    'transfer_finalized_at' => now(),
                    'created_by_name' => $operatorName,
                    'has_transfer_application' => $data['has_transfer_application'] ?? null,
                    'card_transferred' => $data['card_transferred'] ?? null,
                    'is_belongings_cleared' => $data['is_belongings_cleared'] ?? null,
                    'furniture_state' => $data['furniture_state'] ?? null,
                    'remark' => $data['remark'] ?? $origin->remark,
                ]))->save();

                $origin->refresh();
                $this->writeFlow($origin, 'transfer', $origin->check_in_at, [
                    'from_room_no' => $fromRoomNo,
                    'room_no' => $origin->room?->room_no,
                    'bed_no' => $origin->bed_no,
                    'card_transferred' => $data['card_transferred'] ?? null,
                ]);
                \App\Services\RoomVacancyService::clearIfOccupied($origin->room_id);
                \App\Services\RoomVacancyService::markVacatedIfEmpty($fromRoomId);

                return $origin;
            }

            $payload = $this->bizFields($data, $biz);
            $payload += $this->archiveFields($data);
            $payload['room_id'] = $data['room_id'];
            $payload['student_no'] = $data['student_no'];
            $payload['name'] = $data['name'];
            $payload['passport_no'] = $data['passport_no'] ?? null;
            $payload['nationality'] = $data['nationality'] ?? null;
            $payload['gender'] = $data['gender'];
            $payload['biz_type'] = $biz;
            // 退宿也保持 living：查询时按退宿时间判定搬离（待退宿仍占床位）
            $payload['status'] = AccommodationStatus::LIVING;
            $payload['created_by_name'] = $operatorName; // 操作人=当前登录人，忽略客户端传值

            return Accommodation::create($this->existingColumnsOnly($payload))->refresh();
        });

        // 全站统一住宿工作量留痕；不按入口页面重复计数。
        WorkloadRecorder::accommodation($result, match ($data['biz_type']) {
            'checkin' => 'arrange_checkin',
            'transfer' => 'transfer',
            'checkout' => 'checkout',
        }, $request->user());

        // 入住流水（退宿/调宿走各自接口写流水，避免重复）
        if ($data['biz_type'] === 'checkin') {
            $this->writeFlow($result, 'checkin', $data['check_in_at'] ?? null, $data);
        }
        if (in_array($data['biz_type'], ['checkin', 'transfer'], true) && ! ($data['source_id'] ?? null)) {
            \App\Services\RoomVacancyService::clearIfOccupied($result->room_id);
        }

        $label = match ($data['biz_type']) {
            'checkin' => '入住登记已保存',
            'checkout' => '退宿登记已保存',
            default => '调宿登记已保存',
        };

        return $this->ok($this->toRow($result), $label);
    }

    /** PUT /api/accommodations/{accommodation} 编辑 */
    public function update(Request $request, Accommodation $accommodation): JsonResponse
    {
        $data = $request->validate($this->rules(), $this->messages());

        $operatorName = $request->user()?->username;
        $procedureWasDone = (bool) $accommodation->is_procedure_done;
        DB::transaction(function () use ($accommodation, $data, $operatorName) {
            // 编辑仍在住的记录（含换房间）时，目标房间同样受床位上限约束（排除本条记录自身）
            if ($accommodation->status === AccommodationStatus::LIVING) {
                $this->assertRoomNotFull(Room::findOrFail($data['room_id']), $accommodation->id);
            }

            $payload = $this->bizFields($data, $data['biz_type']);
            $payload += $this->archiveFields($data);
            $payload['room_id'] = $data['room_id'];
            $payload['student_no'] = $data['student_no'];
            $payload['name'] = $data['name'];
            $payload['passport_no'] = $data['passport_no'] ?? null;
            $payload['nationality'] = $data['nationality'] ?? null;
            $payload['gender'] = $data['gender'];
            $payload['biz_type'] = $data['biz_type'];
            $payload['created_by_name'] = $operatorName; // 最后编辑人=当前登录人
            $accommodation->fill($this->existingColumnsOnly($payload))->save();
        });

        // 仅从未办结变为已办结时记一次入住办理，重复保存不重复计数。
        if (! $procedureWasDone && $accommodation->refresh()->is_procedure_done) {
            WorkloadRecorder::accommodation($accommodation, 'checkin_complete', $request->user());
        }

        return $this->ok($this->toRow($accommodation->refresh()), '已保存');
    }

    /** DELETE /api/accommodations/{accommodation} 删除 */
    public function destroy(Accommodation $accommodation): JsonResponse
    {
        $accommodation->delete();

        // 若删除的是「预安排入住」生成的待入住记录，同步关闭其 pending 申请单，
        // 避免住宿办理列表残留无法再办理的僵尸单。
        if (Schema::hasTable('accommodation_requests')) {
            \App\Models\AccommodationRequest::where('accommodation_id', $accommodation->id)
                ->where('status', 'pending')
                ->update(['status' => 'processed', 'processed_at' => now()]);
        }

        return $this->ok(null, '已删除');
    }

    /** POST /api/accommodations/{accommodation}/handover 交接（需求 §5.2.4） */
    public function handover(Request $request, Accommodation $accommodation): JsonResponse
    {
        if (! $accommodation->canHandOver()) {
            return $this->fail(3002, '该记录无需交接（手续已完成或交接已办结）');
        }

        $message = DB::transaction(function () use ($accommodation, $request) {
            $accommodation->update($this->existingColumnsOnly([
                'is_handed_over' => true,
                'created_by_name' => $request->user()?->username, // 操作人=本次交接办理人
            ]));

            // 交接口径（2026-12-09）：按点交接的人当天班次接力——早班→当天晚班、晚班→次日早班，
            // 且接收人须有「住宿」菜单权限；目标班次无人时由服务按两级兜底。
            [$nextUsers, $sourceLabel] = app(HandoverService::class)
                ->resolveReceivers($request->user(), now(), 'accommodation', 'accommodation');

            $fallback = str_contains($sourceLabel, '无');
            $notified = $nextUsers->pluck('username')->filter()->implode('、');

            $todo = Todo::create([
                'type' => TodoType::HANDOVER,
                'title' => '住宿交接：'.($accommodation->room?->room_no ?? '—').' '.$accommodation->name,
                'content' => sprintf(
                    '%s（学号 %s）的%s记录手续未办理完成，请跟进处理。',
                    $accommodation->name,
                    $accommodation->student_no,
                    $accommodation->biz_type->label()
                ),
                'status' => TodoStatus::PENDING,
                'source_type' => Accommodation::class,
                'source_id' => $accommodation->id,
                'created_by' => $request->user()?->id,
                'first_handover_at' => now(),
            ]);

            foreach ($nextUsers as $u) {
                TodoAssignee::create(['todo_id' => $todo->id, 'user_id' => $u->id]);
            }

            WorkloadRecorder::accommodation($accommodation, 'handover', $request->user());

            return $fallback
                ? '目标班次无人排班，已通知主管/管理员：'.($notified ?: '无')
                : '交接完成（'.$sourceLabel.'）：'.($notified ?: '无');
        });

        return $this->ok($this->toRow($accommodation->refresh()), $message ?: '交接完成');
    }

    /** GET /api/accommodations/export 导出（按搜索条件导出房间及其学生） */
    public function export(Request $request)
    {
        $roomNo = trim((string) $request->input('room_no', ''));
        $bizType = $request->input('biz_type');
        $fullStatus = $request->input('full_status');

        $query = Accommodation::with('room')
            ->when($roomNo, fn ($q) => $q->whereHas('room', fn ($q2) => $q2->where('room_no', 'like', "%{$roomNo}%")))
            ->when($bizType, fn ($q) => $q->where('biz_type', $bizType))
            // 历史记录（moved_out）不导出：留痕在流水表
            ->where('status', '!=', AccommodationStatus::MOVED_OUT);

        if ($fullStatus) {
            $roomIds = Room::withCount([
                'accommodations as living_count' => fn ($q) => $this->applyEffectiveLiving($q),
            ])->get()
                ->filter(fn ($r) => $fullStatus === 'full'
                    ? $r->living_count >= (int) $r->beds
                    : $r->living_count < (int) $r->beds)
                ->pluck('id');
            $query->whereIn('room_id', $roomIds);
        }

        $rows = $query->orderBy('room_id')->orderBy('id')->get();

        $headers = [
            '业务类型', '学号', '姓名', '护照号', '国籍', '性别', '房间号', '床位号', '原房间号', '入住时间', '退宿时间',
            '学生类别', '学生状态', '年级', '离校年度', '联系方式', '学院', '专业', '学制', '班级', '床位标准', '经费来源', '房间类型', '操作人',
            '安全员责任书', '家具确认单', '外国人住宿登记', '床垫', '床品', '门禁系统',
            '住宿协议状态', '手续办理是否完成', '备注', '创建时间', '修改时间',
            '调宿房卡', '退宿房卡',
        ];
        array_unshift($headers, '序号'); // 统一导出口径：首列序号

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        foreach ($headers as $i => $h) {
            $sheet->setCellValue($this->colLetter($i + 1).'1', $h);
        }
        $lastCol = $this->colLetter(count($headers));
        $headerStyle = $sheet->getStyle("A1:{$lastCol}1");
        $headerStyle->getFont()->setBold(true);
        $headerStyle->getFill()->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setARGB('FFD9E1F2');

        foreach ($rows as $r => $row) {
            $values = [
                $row->biz_type->label(),
                $row->student_no,
                $row->name,
                $row->passport_no,
                $row->nationality,
                $this->genderLabel($row->gender),
                $row->room?->room_no,
                $row->bed_no,
                $row->original_room_no,
                $row->check_in_at?->format('Y-m-d'),
                $row->check_out_at?->format('Y-m-d'),
                $row->student_category,
                $row->student_status,
                $row->grade,
                $row->leave_year,
                $row->contact,
                $row->college,
                $row->major,
                $row->schooling,
                $row->class_name,
                $row->room?->lodging_standard ?? $row->bed_standard,
                $row->funding_source,
                $row->room?->dorm_type ?? $row->room_type, // 房间类型=房间宿舍类型名称（实时关联）
                $row->created_by_name,
                $this->enumLabel($row->safety_duty_status, ['signed' => '已签', 'unsigned' => '未签']),
                $this->enumLabel($row->furniture_confirm, ['signed' => '已签', 'unsigned' => '未签']),
                $this->enumLabel($row->foreigner_registration, ['registered' => '已登记', 'unregistered' => '未登记']),
                $this->enumLabel($row->mattress, ['issued' => '已发', 'unissued' => '未发']),
                $this->enumLabel($row->bedding, ['purchased' => '已购', 'unpurchased' => '未购']),
                $this->enumLabel($row->access_control, $row->biz_type->value === 'checkout'
                    ? ['authorized' => '已取消', 'unauthorized' => '未取消']
                    : ['authorized' => '已授权', 'unauthorized' => '未授权']),
                $this->enumLabel($row->agreement_status, ['signed' => '已签', 'unsigned' => '未签']),
                $row->is_procedure_done ? '是' : '否',
                $row->remark,
                $row->created_at?->format('Y-m-d H:i'),
                $row->updated_at?->format('Y-m-d H:i'),
                is_null($row->card_transferred) ? null : ($row->card_transferred ? '已调' : '未调'),
                is_null($row->card_returned) ? null : ($row->card_returned ? '已退' : '未退'),
            ];
            $sheet->setCellValue('A'.($r + 2), $r + 1); // 序号
            foreach ($values as $c => $v) {
                $coord = $this->colLetter($c + 2).($r + 2);
                // 学号/护照号等长数字须按文本写入，避免 Excel 显示成科学计数法
                if ($c === 1 || $c === 3) {
                    $sheet->setCellValueExplicit($coord, $v === null ? null : (string) $v, DataType::TYPE_STRING);
                } else {
                    $sheet->setCellValue($coord, $v);
                }
            }
        }

        foreach (range(1, count($headers)) as $c) {
            $sheet->getColumnDimension($this->colLetter($c))->setWidth($c === 1 ? 8 : 16);
        }
        // 学号列(第3列C)、护照号列(第5列E)设为文本格式
        $sheet->getStyle('C')->getNumberFormat()->setFormatCode('@');
        $sheet->getStyle('E')->getNumberFormat()->setFormatCode('@');

        $filename = '住宿办理导出_'.now()->format('Ymd_His').'.xlsx';
        ob_start();
        (new Xlsx($spreadsheet))->save('php://output');
        $content = ob_get_clean();

        return response($content, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename*=UTF-8''".rawurlencode($filename),
        ]);
    }

    /** 住宿 xlsx 34 列（26 列基础 + 8 列可选新字段；第1行枚举说明、第2行表头、第3行起数据）。
     *  新增列为可选：老 26 列底稿不含这些列也能导入（该字段留空）。 */
    private const ACCOM_IMPORT_HEADERS = [
        '学号', '姓名', '性别', '学生类别', '学生状态', '年级', '离校年度', '国籍', '护照号',
        '联系方式', '学院', '专业', '学制', '班级', '楼层', '房间编码', '房间号', '床位号',
        '入/退时间', '住宿状态', '床位标准', '经费来源', '房间类型', '操作人', '录入日期', '备注',
        // ↓ 以下为 2026-12-05 新增可选列（AA-AH），老底稿可不含
        '外国人住宿登记', '床垫', '床品', '门禁系统',
        '安全员责任书', '家具确认单', '住宿协议', '手续办理是否完成',
    ];

    /** GET /api/accommodations/template 下载住宿导入模板 */
    public function importTemplate()
    {
        $headers = self::ACCOM_IMPORT_HEADERS;
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('住宿导入');
        foreach ($headers as $i => $h) {
            $sheet->setCellValue($this->colLetter($i + 1).'1', $h);
        }
        $headerStyle = $sheet->getStyle('A1:'.$this->colLetter(count($headers)).'1');
        $headerStyle->getFont()->setBold(true);
        $headerStyle->getFill()->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setARGB('FFD9E1F2');
        foreach (range(1, count($headers)) as $c) {
            $sheet->getColumnDimension($this->colLetter($c))->setWidth(16);
        }

        $notes = $spreadsheet->createSheet();
        $notes->setTitle('导入说明');
        $lines = [
            '住宿 Excel 导入说明',
            '',
            '1. 请按「住宿导入」页的列顺序填写，不要改列名；前 26 列为基础列，第 27-34 列（外国人住宿登记/床垫/床品/门禁系统/安全员责任书/家具确认单/住宿协议/手续办理是否完成）为可选列。',
            '2. 表头（第 1 行）为字段名；若直接上传原始底稿（含第 1 行枚举说明 + 第 2 行表头），系统会自动跳过前两行。',
            '3. 必填：学号、姓名、房间号；房间号须先在「房源管理」中存在，否则该行跳过并提示。',
            '4. 性别填「男」或「女」；入/退时间格式 YYYY-MM-DD HH:MM:SS。',
            '5. 判重规则：学号 + 房间号 + 床位号 已存在则跳过，不覆盖历史数据。',
            '6. 学生导入按「预安排入住」处理：导入后生成「待入住」占位记录并占床位，同时在「住宿办理」生成一条待办理申请单；需在「住宿办理」里逐条办理入住后才转为已入住。',
            '7. 「手续办理是否完成」「入/退时间」在办理入住时生效，导入阶段不作为已入住判定。',
            '8. 可选列取值：外国人住宿登记(已登记/未登记)、床垫(已发/未发)、床品(已购/未购)、门禁系统(已授权/未授权)、安全员责任书/家具确认单/住宿协议(已签/未签)。',
            '9. 老版 26 列底稿不含可选列也能正常导入，对应字段留空，后续可在页面补录。',
        ];
        foreach ($lines as $i => $line) {
            $notes->setCellValue('A'.($i + 1), $line);
        }
        $notes->getStyle('A1')->getFont()->setBold(true);
        $notes->getColumnDimension('A')->setWidth(100);

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, '住宿导入模板.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * POST /api/accommodations/import 导入住宿人（26 列）。
     * 自动识别表头行（含"学号"的那一行），跳过其前的枚举说明行；按 学号+房间号+床位号 判重。
     */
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

        // 定位表头行：第一列值为「学号」的行；表头之前（枚举说明）跳过
        $headerLine = null;
        foreach ($rows as $line => $row) {
            if (trim((string) ($row['A'] ?? '')) === '学号') {
                $headerLine = $line;

                break;
            }
        }

        $imported = 0;
        $skipped = 0;
        $errors = [];
        $operatorName = $request->user()?->username; // 操作人=本次导入人，忽略 Excel 的操作人列

        // 房间号 → room_id 映射（一次查全，避免逐行查询）
        $roomMap = Room::query()->get()->keyBy(fn ($r) => (string) $r->room_no);

        foreach ($rows as $line => $row) {
            if ($headerLine !== null && $line <= $headerLine) {
                continue;
            }
            if ($headerLine === null && $line === 1) {
                continue;
            }

            $studentNo = trim((string) ($row['A'] ?? ''));
            $name = trim((string) ($row['B'] ?? ''));
            $roomNo = trim((string) ($row['Q'] ?? '')); // col16 房间号
            if ($studentNo === '' && $name === '' && $roomNo === '') {
                continue;
            }
            if ($studentNo === '' || $name === '' || $roomNo === '') {
                $errors[] = "第{$line}行：学号/姓名/房间号不完整";

                continue;
            }

            $room = $roomMap->get($roomNo);
            if (!$room) {
                $errors[] = "第{$line}行：房间号 {$roomNo} 在房源管理中不存在";

                continue;
            }

            $bedNo = is_numeric($row['R'] ?? null) ? (int) $row['R'] : null; // col17 床位号
            // 判重：学号 + 房间号 + 床位号
            $dupQuery = Accommodation::withTrashed()
                ->where('student_no', $studentNo)
                ->where('room_id', $room->id);
            if ($bedNo !== null) {
                $dupQuery->where('bed_no', $bedNo);
            }
            if ($dupQuery->exists()) {
                $skipped++;

                continue;
            }

            $gender = trim((string) ($row['C'] ?? ''));
            $genderVal = match ($gender) { '男' => 'male', '女' => 'female', default => null };
            if (!$genderVal) {
                $errors[] = "第{$line}行：性别无效（{$gender}）";

                continue;
            }

            $inputAt = $this->normalizeAccomDateTime($row['Y'] ?? null); // col24 录入日期

            // 学生导入=预安排入住（两段式）：落「待入住」占位记录并同步建一条待办理申请单，
            // 使「住宿办理」页可见，办理入住时才补全 check_in_at/已入住并写流水与工作量。
            DB::transaction(function () use ($row, $room, $studentNo, $name, $genderVal, $bedNo, $operatorName, $request, $line, &$errors) {
                $accommodation = Accommodation::create($this->existingColumnsOnly($this->clampOverlongValues([
                    'room_id' => $room->id,
                    'student_no' => $studentNo,
                    'name' => $name,
                    'gender' => $genderVal,
                    'passport_no' => trim((string) ($row['I'] ?? '')) ?: null,   // col8
                    'nationality' => trim((string) ($row['H'] ?? '')) ?: null,   // col7
                    'bed_no' => $bedNo,
                    'biz_type' => 'checkin',
                    'status' => AccommodationStatus::LIVING,
                    'stay_status' => 'pending_checkin',
                    'is_procedure_done' => false,
                    'check_in_at' => null,
                    'student_category' => trim((string) ($row['D'] ?? '')) ?: null,  // col3
                    'student_status' => trim((string) ($row['E'] ?? '')) ?: null,    // col4
                    'grade' => trim((string) ($row['F'] ?? '')) ?: null,             // col5
                    'leave_year' => is_numeric($row['G'] ?? null) ? (int) $row['G'] : null, // col6
                    'contact' => trim((string) ($row['J'] ?? '')) ?: null,           // col9
                    'college' => trim((string) ($row['K'] ?? '')) ?: null,           // col10
                    'major' => trim((string) ($row['L'] ?? '')) ?: null,             // col11
                    'schooling' => trim((string) ($row['M'] ?? '')) ?: null,         // col12
                    'class_name' => trim((string) ($row['N'] ?? '')) ?: null,        // col13
                    'bed_standard' => is_numeric($row['U'] ?? null) ? $row['U'] : null, // col20
                    'funding_source' => trim((string) ($row['V'] ?? '')) ?: null,    // col21
                    'room_type' => trim((string) ($row['W'] ?? '')) ?: null,         // col22
                    'created_by_name' => $operatorName,   // 强制当前登录人（不再取 Excel col23）
                    'remark' => trim((string) ($row['Z'] ?? '')) ?: null,            // col25
                    // 2026-12-05 新增可选列（AA-AH）：老底稿无这些列时读不到 → 留空
                    'foreigner_registration' => $this->enumFromExcel($row['AA'] ?? null, ['已登记' => 'registered', '未登记' => 'unregistered']),
                    'mattress' => $this->enumFromExcel($row['AB'] ?? null, ['已发' => 'issued', '未发' => 'unissued']),
                    'bedding' => $this->enumFromExcel($row['AC'] ?? null, ['已购' => 'purchased', '未购' => 'unpurchased']),
                    'access_control' => $this->enumFromExcel($row['AD'] ?? null, ['已授权' => 'authorized', '未授权' => 'unauthorized']),
                    'safety_duty_status' => $this->enumFromExcel($row['AE'] ?? null, ['已签' => 'signed', '未签' => 'unsigned']),
                    'furniture_confirm' => $this->enumFromExcel($row['AF'] ?? null, ['已签' => 'signed', '未签' => 'unsigned']),
                    'agreement_status' => $this->enumFromExcel($row['AG'] ?? null, ['已签' => 'signed', '未签' => 'unsigned']),
                    'created_at' => $inputAt ?? now(),
                    'updated_at' => $inputAt ?? now(),
                ], (int) $line, $errors)));

                // 同步建一条「预安排入住」待办理申请单，绑定该占位记录；办理时不重复占床。
                $requestOrder = AccommodationRequest::create([
                    'type' => 'checkin',
                    'accommodation_id' => $accommodation->id,
                    'student_no' => $studentNo,
                    'name' => $name,
                    'gender' => $genderVal,
                    'room_id' => $room->id,
                    'room_no' => $room->room_no,
                    'bed_no' => $bedNo,
                    'status' => 'pending',
                    'created_by' => $request->user()?->id,
                    'created_by_name' => $operatorName,
                ]);
                $this->writeFlow($accommodation, 'checkin', now()->toDateTimeString(), [
                    'room_no' => $room->room_no,
                    'bed_no' => $bedNo,
                    '_stage' => 'pre',
                    '_request_id' => $requestOrder->id,
                ], $operatorName);
            });
            $imported++;
        }

        $msg = "已导入 {$imported} 条（已生成待办理住宿申请，请在「住宿办理」中办理入住）";
        if ($skipped) {
            $msg .= "，跳过重复 {$skipped} 条";
        }

        return $this->ok(['imported' => $imported, 'skipped' => $skipped, 'errors' => $errors], $msg);
    }

    /** 住宿导入日期归一化 */
    private function normalizeAccomDateTime(mixed $value): ?string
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

    private function rules(): array
    {
        return [
            'room_id' => ['required', 'exists:rooms,id'],
            'student_no' => ['required', 'string', 'max:50'],
            'name' => ['required', 'string', 'max:50'],
            'passport_no' => ['nullable', 'string', 'max:50'],
            'nationality' => ['nullable', 'string', 'max:50'],
            'gender' => ['required', 'in:male,female'],
            'biz_type' => ['required', 'in:checkin,checkout,transfer'],
            'source_id' => ['nullable', 'exists:accommodations,id'],
            'original_room_no' => ['nullable', 'string', 'max:50'],
            'check_in_at' => ['nullable', 'date'],
            'check_out_at' => ['nullable', 'date'],
            'stay_status' => ['nullable', 'in:pending_checkin,normal,pending_checkout,moved_out'],
            'agreement_status' => ['nullable', 'in:signed,unsigned'],
            'safety_duty_status' => ['nullable', 'in:signed,unsigned'],
            'furniture_confirm' => ['nullable', 'in:signed,unsigned'],
            'foreigner_registration' => ['nullable', 'in:registered,unregistered'],
            'mattress' => ['nullable', 'in:issued,unissued'],
            'bedding' => ['nullable', 'in:purchased,unpurchased'],
            'access_control' => ['nullable', 'in:authorized,unauthorized'],
            'has_checkout_order' => ['nullable', 'boolean'],
            'card_returned' => ['nullable', 'boolean'],
            'card_transferred' => ['nullable', 'boolean'],
            'is_belongings_cleared' => ['nullable', 'boolean'],
            'furniture_state' => ['nullable', 'in:complete,missing,damaged'],
            'access_action' => ['nullable', 'in:cancel,keep'],
            'has_transfer_application' => ['nullable', 'boolean'],
            'is_procedure_done' => ['nullable', 'boolean'],
            'remark' => ['nullable', 'string', 'max:500'],
            // xlsx 档案字段（安排入住表单全字段）
            'student_category' => ['nullable', 'string', 'max:50'],
            'student_status' => ['nullable', 'string', 'max:50'],
            'grade' => ['nullable', 'string', 'max:50'],
            'leave_year' => ['nullable', 'integer'],
            'contact' => ['nullable', 'string', 'max:100'],
            'college' => ['nullable', 'string', 'max:100'],
            'major' => ['nullable', 'string', 'max:100'],
            'schooling' => ['nullable', 'string', 'max:50'],
            'class_name' => ['nullable', 'string', 'max:100'],
            'bed_standard' => ['nullable', 'numeric', 'min:0'],
            'funding_source' => ['nullable', 'string', 'max:50'],
            'room_type' => ['nullable', 'string', 'max:50'],
            'bed_no' => ['nullable', 'integer', 'min:0'],
        ];
    }

    private function messages(): array
    {
        return [
            'room_id.required' => '请选择房间号',
            'student_no.required' => '请填写学号',
            'name.required' => '请填写姓名',
            'gender.required' => '请选择性别',
            'gender.in' => '性别无效',
            'biz_type.required' => '请选择业务类型',
        ];
    }

    /** 各业务类型的时间必填校验 */
    /**
     * 校验目标房间是否还有空床位，满员则抛 422（字段级错误，前端表单可定位到房间号）
     *
     * @param int|null $excludeId 排除的住宿记录（编辑自身时传入，避免把自己算进占用数）
     */
    public function assertRoomNotFull(Room $room, ?int $excludeId = null): void
    {
        $beds = (int) $room->beds;

        if ($beds <= 0) {
            throw ValidationException::withMessages([
                'room_id' => "房间 {$room->room_no} 未设置床位数，无法办理入住",
            ]);
        }

        $living = $room->accommodations()
            ->when($excludeId, fn ($q) => $q->whereKeyNot($excludeId))
            ->effectiveLiving()
            ->count();

        if ($living >= $beds) {
            throw ValidationException::withMessages([
                'room_id' => "房间 {$room->room_no} 床位已满（{$living}/{$beds} 人），无法办理入住",
            ]);
        }
    }

    private function validateBizRequired(Request $request, string $biz): void
    {
        $rules = match ($biz) {
            'checkin' => ['check_in_at' => ['nullable', 'date']], // 入住时间默认留空，允许不填
            'transfer' => ['check_in_at' => ['required', 'date']],
            default => ['check_out_at' => ['required', 'date']],
        };
        $messages = [
            'check_in_at.required' => $biz === 'transfer' ? '请选择调宿时间' : '请选择入住时间',
            'check_out_at.required' => '请选择退宿时间',
        ];
        $request->validate($rules, $messages);
    }

    /** 按业务类型取应写入的字段（避免入住写入退宿专属字段） */
    public function bizFields(array $data, string $biz): array
    {
        $fields = [
            'check_in_at' => $data['check_in_at'] ?? null,
            'check_out_at' => $data['check_out_at'] ?? null,
            'original_room_no' => $data['original_room_no'] ?? null,
            'remark' => $data['remark'] ?? null,
            'is_procedure_done' => (bool) ($data['is_procedure_done'] ?? false),
            // 协议签署三项改为通用字段：复选框在三个 tab 都能勾选，故所有业务类型均写入
            'agreement_status' => $data['agreement_status'] ?? null,
            'safety_duty_status' => $data['safety_duty_status'] ?? null,
            'furniture_confirm' => $data['furniture_confirm'] ?? null,
            'access_control' => $data['access_control'] ?? null,
            // 调宿/退宿办理字段通用：这些值只会由调宿/退宿操作产生（对应记录 biz_type
            // 必为 transfer/checkout，前端编辑时原样带回），checkin 记录恒为 null 不受影响
            'has_checkout_order' => $data['has_checkout_order'] ?? null,
            'card_returned' => $data['card_returned'] ?? null,
            'card_transferred' => $data['card_transferred'] ?? null,
            'is_belongings_cleared' => $data['is_belongings_cleared'] ?? null,
            'furniture_state' => $data['furniture_state'] ?? null,
            'access_action' => $data['access_action'] ?? null,
            'has_transfer_application' => $data['has_transfer_application'] ?? null,
        ];

        if ($biz === 'checkin') {
            $fields += [
                'foreigner_registration' => $data['foreigner_registration'] ?? null,
                'mattress' => $data['mattress'] ?? null,
                'bedding' => $data['bedding'] ?? null,
            ];
        }

        return $fields;
    }

    /** xlsx 档案字段：安排入住表单全字段落库（传入即写，未传不覆盖旧值由调用方用 += 保证） */
    public function archiveFields(array $data): array
    {
        $keys = [
            'student_category', 'student_status', 'grade', 'leave_year', 'contact',
            'college', 'major', 'schooling', 'class_name', 'bed_standard',
            'funding_source', 'room_type', 'bed_no', 'stay_status',
        ];
        $fields = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $data)) {
                $fields[$key] = $data[$key];
            }
        }

        return $fields;
    }

    /**
     * 代码层容错：只保留 accommodations 表实际存在的列。
     * 兼容尚未执行新字段迁移（stay_status / xlsx 档案字段）的库，避免 INSERT 时报 Unknown column 500。
     * 字段缺失时该值静默跳过，表结构补齐后自动生效。
     */
    public function existingColumnsOnly(array $payload): array
    {
        try {
            $columns = Schema::getColumnListing('accommodations');
        } catch (\Throwable $e) {
            return $payload;
        }
        return $columns ? array_intersect_key($payload, array_flip($columns)) : $payload;
    }

    /** 1 → A，27 → AA（PhpSpreadsheet 列号转字母；与考勤导出一致） */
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

    private function enumLabel(?string $value, array $map): ?string
    {
        return $value ? ($map[$value] ?? $value) : null;
    }

    /** Excel 枚举列 → 系统值；单元格为空或值不识别（含老底稿无该列）返回 null */
    private function enumFromExcel(mixed $cell, array $map): ?string
    {
        $v = trim((string) ($cell ?? ''));

        return $v === '' ? null : ($map[$v] ?? null);
    }

    /**
     * 导入超长值防护：字符串值长度超过数据库列上限（varchar N 字符）时置 null 并收集警告，
     * 避免 MySQL 严格模式下 `Data too long` 让整批导入 500（如底稿枚举说明「学制（6/5/3/1）」）。
     */
    private function clampOverlongValues(array $payload, int $line, array &$errors): array
    {
        $limits = $this->accommodationStringLengths();
        if (!$limits) {
            return $payload;
        }

        foreach ($limits as $col => $max) {
            if (!isset($payload[$col]) || !is_string($payload[$col]) || $payload[$col] === '') {
                continue;
            }
            if (mb_strlen($payload[$col]) > $max) {
                $label = self::STRING_COL_LABELS[$col] ?? $col;
                $errors[] = "第{$line}行：「{$label}」值超长（上限 {$max} 字符）已留空：" . mb_substr($payload[$col], 0, 20);
                $payload[$col] = null;
            }
        }

        return $payload;
    }

    /** accommodations 表 varchar 列上限：优先 information_schema，取不到（SQLite 测试库）用底稿口径兜底；进程内缓存 */
    private function accommodationStringLengths(): array
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }

        try {
            $rows = DB::select(
                'SELECT column_name, character_maximum_length AS max_len FROM information_schema.columns'
                ." WHERE table_schema = DATABASE() AND table_name = 'accommodations' AND character_maximum_length IS NOT NULL"
            );
            if ($rows) {
                $map = [];
                foreach ($rows as $r) {
                    $map[$r->column_name] = (int) $r->max_len;
                }
                $cached = $map;

                return $cached;
            }
        } catch (\Throwable $e) {
            // 落到兜底
        }

        // SQLite（测试库）无 information_schema：按 MySQL 迁移定义兜底，与生产 varchar 一致
        $cached = self::FALLBACK_STRING_LENGTHS;

        return $cached;
    }

    /** 超长提示用的列中文名（仅常见列，其余显示列名） */
    private const STRING_COL_LABELS = [
        'student_no' => '学号', 'name' => '姓名', 'passport_no' => '护照号', 'nationality' => '国籍',
        'contact' => '联系方式', 'college' => '学院', 'major' => '专业', 'schooling' => '学制',
        'class_name' => '班级', 'student_category' => '学生类别', 'student_status' => '学生状态',
        'grade' => '年级', 'funding_source' => '经费来源', 'room_type' => '房间类型',
        'remark' => '备注', 'created_by_name' => '操作人', 'original_room_no' => '原房间号',
    ];

    /** 与 create_accommodations 迁移的 varchar 定义保持一致（information_schema 不可用时的兜底） */
    private const FALLBACK_STRING_LENGTHS = [
        'student_no' => 50, 'name' => 50, 'passport_no' => 50, 'nationality' => 50, 'contact' => 50,
        'college' => 100, 'major' => 100, 'schooling' => 10, 'class_name' => 50,
        'student_category' => 50, 'student_status' => 50, 'grade' => 20, 'funding_source' => 50,
        'room_type' => 50, 'remark' => 500, 'created_by_name' => 50, 'original_room_no' => 50,
    ];


    private function genderLabel(?string $v): ?string
    {
        return match ($v) {
            'male' => '男',
            'female' => '女',
            default => null,
        };
    }

    public function toRow(Accommodation $a): array
    {
        // 住宿状态派生统一走模型方法（与房间床位窗 beds() 同口径）
        $stayInfo = $a->stayStatusInfo();
        $stayStatus = $stayInfo['status'];
        $stayStatusLabel = $stayInfo['label'];

        return [
            'id' => $a->id,
            'stay_status' => $stayStatus,
            'stay_status_label' => $stayStatusLabel,
            'room_id' => $a->room_id,
            'room_no' => $a->room?->room_no,
            'student_no' => $a->student_no,
            'name' => $a->name,
            'passport_no' => $a->passport_no,
            'nationality' => $a->nationality,
            'gender' => $a->gender,
            'gender_label' => $this->genderLabel($a->gender),
            'biz_type' => $a->biz_type->value,
            'biz_type_label' => $a->biz_type->label(),
            'biz_type_tag' => $a->biz_type->tagType(),
            'status' => $a->status->value,
            'status_label' => $a->status->label(),
            'check_in_at' => $a->check_in_at?->format('Y-m-d'),
            'check_out_at' => $a->check_out_at?->format('Y-m-d'),
            'original_room_no' => $a->original_room_no,
            'agreement_status' => $a->agreement_status,
            'agreement_label' => $this->enumLabel($a->agreement_status, ['signed' => '已签', 'unsigned' => '未签']),
            'safety_duty_status' => $a->safety_duty_status,
            'safety_duty_label' => $this->enumLabel($a->safety_duty_status, ['signed' => '已签', 'unsigned' => '未签']),
            'furniture_confirm' => $a->furniture_confirm,
            'furniture_confirm_label' => $this->enumLabel($a->furniture_confirm, ['signed' => '已签', 'unsigned' => '未签']),
            'foreigner_registration' => $a->foreigner_registration,
            'foreigner_label' => $this->enumLabel($a->foreigner_registration, ['registered' => '已登记', 'unregistered' => '未登记']),
            'mattress' => $a->mattress,
            'mattress_label' => $this->enumLabel($a->mattress, ['issued' => '已发', 'unissued' => '未发']),
            'bedding' => $a->bedding,
            'bedding_label' => $this->enumLabel($a->bedding, ['purchased' => '已购', 'unpurchased' => '未购']),
            'access_control' => $a->access_control,
            'access_control_label' => $this->enumLabel($a->access_control, ['authorized' => '已授权', 'unauthorized' => '未授权']),
            'has_checkout_order' => $a->has_checkout_order,
            'has_checkout_order_label' => is_null($a->has_checkout_order) ? null : ($a->has_checkout_order ? '有' : '无'),
            'card_returned' => $a->card_returned,
            'card_returned_label' => is_null($a->card_returned) ? null : ($a->card_returned ? '已退' : '未退'),
            'is_belongings_cleared' => $a->is_belongings_cleared,
            'is_belongings_cleared_label' => is_null($a->is_belongings_cleared) ? null : ($a->is_belongings_cleared ? '是' : '否'),
            'furniture_state' => $a->furniture_state,
            'furniture_state_label' => match ($a->furniture_state) {
                'complete' => '齐全完好',
                'missing' => '家具缺失',
                'damaged' => '家具破损',
                default => null,
            },
            'access_action' => $a->access_action,
            // 门禁系统退宿态文案：已取消/未取消（与正常态 已授权/未授权 区分）
            'access_action_label' => match ($a->access_action) {
                'cancel' => '已取消',
                'keep' => '未取消',
                default => null,
            },
            'has_transfer_application' => $a->has_transfer_application,
            'has_transfer_label' => is_null($a->has_transfer_application) ? null : ($a->has_transfer_application ? '有' : '无'),
            'card_transferred' => $a->card_transferred,
            'card_transferred_label' => is_null($a->card_transferred) ? null : ($a->card_transferred ? '已调' : '未调'),
            // 是否办过调宿（退宿后 biz_type 变 checkout，仍需据此展示调宿信息分组）
            'has_transfer_history' => $a->has_transfer_history,
            'is_procedure_done' => (bool) $a->is_procedure_done,
            'is_procedure_done_label' => $a->is_procedure_done ? '是' : '否',
            'is_handed_over' => (bool) $a->is_handed_over,
            'can_hand_over' => $a->canHandOver(),
            'remark' => $a->remark,
            // 住宿 xlsx 档案字段（2026-12-04 迁移）
            'student_category' => $a->student_category,
            'student_status' => $a->student_status,
            'grade' => $a->grade,
            'leave_year' => $a->leave_year,
            'contact' => $a->contact,
            'college' => $a->college,
            'major' => $a->major,
            'schooling' => $a->schooling,
            'class_name' => $a->class_name,
            'bed_standard' => $a->room?->lodging_standard ?? $a->bed_standard,
            'funding_source' => $a->funding_source,
            // 房间类型=房间的宿舍类型名称（实时关联房源，落库快照仅兜底）
            'room_type' => $a->room?->dorm_type ?? $a->room_type,
            'created_by_name' => $a->created_by_name,
            'bed_no' => $a->bed_no,
            'created_at' => $a->created_at?->format('Y-m-d H:i'),
            'updated_at' => $a->updated_at?->format('Y-m-d H:i'),
        ];
    }
}
