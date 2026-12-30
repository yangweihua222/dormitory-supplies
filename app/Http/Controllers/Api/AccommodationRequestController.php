<?php

namespace App\Http\Controllers\Api;

use App\Enums\AccommodationStatus;
use App\Enums\TodoStatus;
use App\Enums\TodoType;
use App\Http\Controllers\Controller;
use App\Models\Accommodation;
use App\Models\AccommodationRequest;
use App\Models\Room;
use App\Models\Todo;
use App\Models\TodoAssignee;
use App\Support\ApiResponse;
use App\Support\WorkloadRecorder;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * 住宿两段式：预操作单（房源管理创建，住宿办理执行）。
 * - index：管理员/主管列全部（含 processed 已办理）；工作人员/内保只列 pending，
 *   办理成功后置 processed 即从工作人员列表消失
 * - store：房源管理三个精简弹窗提交，只写申请单；其中「预安排入住」同时落一条
 *   「待入住」住宿记录占床位（供房源管理显示人数/详情/编辑/调宿/退宿/删除），
 *   不写 todos / 工作量，但写预安排流水
 * - process：住宿办理点「办理」，入住补全该待入住记录为「已入住」，调宿/退宿复用
 *   AccommodationController 真办理逻辑，并关闭申请单
 * - search：按姓名/学号搜索在住学生，供住宿办理顶部弹「学生信息卡片」
 * - export/template/import：申请单口径的导入导出
 */
class AccommodationRequestController extends Controller
{
    use ApiResponse;

    private const TYPE_MAP = [
        '预安排入住' => 'checkin', '预入住' => 'checkin', 'checkin' => 'checkin', '入住' => 'checkin',
        '预调宿' => 'transfer', 'transfer' => 'transfer', '调宿' => 'transfer',
        '预退宿' => 'checkout', 'checkout' => 'checkout', '退宿' => 'checkout',
    ];

    /** GET /api/accommodation-requests 预操作单列表（管理员/主管看全部含已办理；工作人员/内保只看待办理） */
    public function index(Request $request): JsonResponse
    {
        $type = $request->input('type');
        $keyword = trim((string) $request->input('keyword', ''));
        $status = $request->input('status');
        $canSeeAll = (bool) $request->user()?->canSeeFullHistory();

        $query = AccommodationRequest::with(['room', 'fromRoom', 'processor']);
        if ($canSeeAll) {
            if (in_array($status, ['pending', 'processed'], true)) {
                $query->where('status', $status);
            }
        } else {
            $query->where('status', 'pending');
        }
        if ($type && array_key_exists($type, AccommodationRequest::TYPE_LABELS)) {
            $query->where('type', $type);
        }
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->where('name', 'like', "%{$keyword}%")
                    ->orWhere('student_no', 'like', "%{$keyword}%");
            });
        }

        $paginator = $query->orderByDesc('id')
            ->paginate((int) $request->input('pageSize', 10));
        $paginator->setCollection($paginator->getCollection()->map(fn ($r) => $this->toRow($r)));

        return $this->page($paginator);
    }

    /** POST /api/accommodation-requests 创建预操作单（只建单，不占床位、不记工作量、不进待办） */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:checkin,transfer,checkout'],
            'student_no' => ['required', 'string', 'max:50'],
            'name' => ['required', 'string', 'max:50'],
            'gender' => ['nullable', 'in:male,female'],
            'room_id' => ['nullable', 'exists:rooms,id'],
            'bed_no' => ['nullable', 'integer', 'min:1', 'max:255'],
            'accommodation_id' => ['nullable', 'exists:accommodations,id'],
        ], [
            'type.required' => '请选择预操作类型',
            'student_no.required' => '请填写学号',
            'name.required' => '请填写姓名',
        ]);

        try {
            $req = $this->createRequest($data, $request->user());
        } catch (ValidationException $e) {
            throw $e;
        } catch (\InvalidArgumentException $e) {
            return $this->fail(2001, $e->getMessage());
        }

        return $this->ok($this->toRow($req->load(['room', 'fromRoom', 'processor'])), '预操作单已创建');
    }

    /**
     * POST /api/accommodation-requests/{accommodation_request}/process 办理预操作单。
     * 直接复用 AccommodationController 的 store/transfer/checkout，保证校验、床位、
     * 流水、个人中心「住宿办理」工作量口径与原有真办理完全一致。
     */
    public function process(Request $request, AccommodationRequest $accommodation_request): JsonResponse
    {
        if ($accommodation_request->status !== 'pending') {
            return $this->fail(2001, '该预操作单已办理，无需重复办理');
        }

        $type = $accommodation_request->type;
        $controller = app(AccommodationController::class);

        try {
            $payload = DB::transaction(function () use ($request, $accommodation_request, $type, $controller) {
                if ($type === 'checkin') {
                    // 房源管理「预安排入住」已生成待入住记录并占床位；办理入住只补全该记录为「已入住」，
                    // 不再新建第二条（避免重复占床、人数翻倍）。
                    $accommodation = $this->resolveAccommodation($accommodation_request);
                    if (! $accommodation) {
                        throw new \InvalidArgumentException('未找到该预安排入住记录，无法办理');
                    }
                    $data = $request->all();
                    // 手续未完成：仅保存本次填写的信息，保留待入住与待办理状态；
                    // 不写正式办理流水、不记工作量、不关闭申请单，只给创建人发补办待办。
                    if ($request->has('is_procedure_done') && ! $request->boolean('is_procedure_done')) {
                        $payload = $controller->bizFields($data, 'checkin') + $controller->archiveFields($data);
                        $payload['room_id'] = $data['room_id'] ?? $accommodation->room_id;
                        $payload['bed_no'] = $data['bed_no'] ?? $accommodation->bed_no;
                        $payload['student_no'] = $data['student_no'] ?? $accommodation->student_no;
                        $payload['name'] = $data['name'] ?? $accommodation->name;
                        $payload['gender'] = $data['gender'] ?? $accommodation->gender;
                        $payload['biz_type'] = 'checkin';
                        $payload['status'] = AccommodationStatus::LIVING;
                        $payload['stay_status'] = 'pending_checkin';
                        $payload['is_procedure_done'] = false;
                        $payload['check_in_at'] = $data['check_in_at'] ?? null;
                        $payload['check_out_at'] = null;
                        $accommodation->fill($controller->existingColumnsOnly($payload))->save();
                        $this->syncCheckinProcedureTodo($accommodation_request, $accommodation, $request->user()?->id);

                        return [
                            'data' => $controller->toRow($accommodation->refresh()),
                            'message' => '信息已保存，手续未完成，已通知申请单创建人补办',
                        ];
                    }

                    $payload = $controller->bizFields($data, 'checkin') + $controller->archiveFields($data);
                    $payload['room_id'] = $data['room_id'] ?? $accommodation->room_id;
                    $payload['bed_no'] = $data['bed_no'] ?? $accommodation->bed_no;
                    $payload['student_no'] = $data['student_no'] ?? $accommodation->student_no;
                    $payload['name'] = $data['name'] ?? $accommodation->name;
                    $payload['gender'] = $data['gender'] ?? $accommodation->gender;
                    $payload['biz_type'] = 'checkin';
                    $payload['status'] = AccommodationStatus::LIVING;
                    $payload['stay_status'] = 'normal';
                    $payload['is_procedure_done'] = true;
                    $payload['check_in_at'] = $request->input('check_in_at') ?: now()->toDateString();
                    $payload['check_out_at'] = null;
                    $payload['created_by_name'] = $request->user()?->username;
                    $accommodation->fill($controller->existingColumnsOnly($payload))->save();
                    $accommodation->refresh();
                    $controller->writeFlow($accommodation, 'checkin', $accommodation->check_in_at?->toDateString(), array_merge($data, [
                        '_request_id' => $accommodation_request->id,
                    ]));
                    WorkloadRecorder::accommodation($accommodation, 'arrange_checkin', $request->user());
                    $response = $this->ok($controller->toRow($accommodation), '办理完成');
                } else {
                    $accommodation = $this->resolveAccommodation($accommodation_request);
                    if (! $accommodation) {
                        throw new \InvalidArgumentException('未找到该学生的在住记录，无法办理');
                    }
                    $request->merge(['_request_id' => $accommodation_request->id]);
                    $response = $type === 'transfer'
                        ? $controller->transfer($request, $accommodation)
                        : $controller->checkout($request, $accommodation);
                }

                $body = $response->getData(true);
                if (($body['code'] ?? 0) !== 0) {
                    throw new \RuntimeException($body['message'] ?? '办理失败');
                }

                if ($type === 'checkin') {
                    $this->completeCheckinProcedureTodo($accommodation_request);
                }
                $accommodation_request->update([
                    'status' => 'processed',
                    'processed_at' => now(),
                    'processed_by' => $request->user()?->id,
                ]);

                return $body;
            });
        } catch (\InvalidArgumentException $e) {
            return $this->fail(2001, $e->getMessage());
        } catch (\RuntimeException $e) {
            return $this->fail(2001, $e->getMessage());
        }

        return $this->ok($payload['data'] ?? null, $payload['message'] ?? '办理完成');
    }

    /**
     * 待办点击完成 = 手续已补办完成。
     * 复用正式办理接口，保证住宿状态、办理流水、工作量和申请单状态继续走同一流程。
     */
    public function completeCheckinFromTodo(int $accommodationId, ?int $operatorId): void
    {
        $accommodation = Accommodation::findOrFail($accommodationId);
        if ($accommodation->is_procedure_done) {
            return;
        }
        $requestRow = AccommodationRequest::where('accommodation_id', $accommodationId)
            ->where('type', 'checkin')->where('status', 'pending')->latest('id')->firstOrFail();
        $operator = $operatorId ? \App\Models\User::find($operatorId) : null;
        $request = Request::create('/api/accommodation-requests/'.$requestRow->id.'/process', 'POST', [
            'room_id' => $accommodation->room_id,
            'student_no' => $accommodation->student_no,
            'name' => $accommodation->name,
            'gender' => $accommodation->gender,
            'bed_no' => $accommodation->bed_no,
            'is_procedure_done' => true,
        ] + $accommodation->getAttributes());
        foreach (['check_in_at', 'check_out_at'] as $key) {
            if ($accommodation->{$key} instanceof \DateTimeInterface) {
                $request->request->set($key, $accommodation->{$key}->format('Y-m-d'));
            }
        }
        $request->setUserResolver(fn () => $operator);
        $response = $this->process($request, $requestRow);
        $body = $response->getData(true);
        if (($body['code'] ?? null) !== 0) {
            throw new \RuntimeException($body['message'] ?? '补办入住失败');
        }
    }

    /** 同一入住申请只保留一条未完成的补办手续待办，重复选「否」不重复发送。 */
    private function syncCheckinProcedureTodo(AccommodationRequest $requestRow, Accommodation $accommodation, ?int $operatorId): void
    {
        $query = Todo::where('type', TodoType::HANDOVER)
            ->where('source_type', Accommodation::class)
            ->where('source_id', $accommodation->id)
            ->where('title', 'like', '入住手续待补办：%')
            ->where('status', TodoStatus::PENDING);
        if ($query->exists()) {
            return;
        }

        $ownerId = $requestRow->created_by ?: $operatorId;
        $todo = Todo::create([
            'type' => TodoType::HANDOVER,
            'title' => '入住手续待补办：'.$accommodation->name,
            'content' => sprintf('%s（学号 %s）已保存入住信息，手续尚未办理完成，请补办入住手续。', $accommodation->name, $accommodation->student_no),
            'status' => TodoStatus::PENDING,
            'source_type' => Accommodation::class,
            'source_id' => $accommodation->id,
            'created_by' => $operatorId,
        ]);
        if ($ownerId) {
            TodoAssignee::create(['todo_id' => $todo->id, 'user_id' => $ownerId]);
        }
    }

    /** 正式完成入住后关闭该记录的补办手续待办。 */
    private function completeCheckinProcedureTodo(AccommodationRequest $requestRow): void
    {
        $accommodation = $this->resolveAccommodation($requestRow);
        if (! $accommodation) {
            return;
        }
        $todos = Todo::where('type', TodoType::HANDOVER)
            ->where('source_type', Accommodation::class)
            ->where('source_id', $accommodation->id)
            ->where('title', 'like', '入住手续待补办：%')
            ->where('status', TodoStatus::PENDING)->get();
        foreach ($todos as $todo) {
            $todo->update(['status' => TodoStatus::COMPLETED]);
            $todo->assignees()->update(['completed_at' => now()]);
        }
    }

    /** GET /api/accommodation-requests/search 搜索在住学生（住宿办理顶部搜索 → 弹住宿详情卡片） */
    public function search(Request $request): JsonResponse
    {
        $keyword = trim((string) $request->input('keyword', ''));
        if ($keyword === '') {
            return $this->ok(['list' => []]);
        }

        $list = Accommodation::with('room')
            ->where('status', '!=', AccommodationStatus::MOVED_OUT)
            ->where(function ($q) {
                $q->whereNull('check_out_at')->orWhere('check_out_at', '>', Carbon::today());
            })
            ->where(function ($q) use ($keyword) {
                $q->where('name', 'like', "%{$keyword}%")
                    ->orWhere('student_no', 'like', "%{$keyword}%");
            })
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(fn ($a) => [
                'id' => $a->id,
                'name' => $a->name,
                'student_no' => $a->student_no,
                'gender' => $a->gender,
                'room_id' => $a->room_id,
                'room_no' => $a->room?->room_no,
                'bed_no' => $a->bed_no,
                'college' => $a->college,
                'major' => $a->major,
                'stay_status_label' => $a->stayStatusInfo()['label'],
            ])
            ->all();

        return $this->ok(['list' => $list]);
    }

    /** GET /api/accommodation-requests/export 导出申请单（可见范围同列表） */
    public function export(Request $request)
    {
        $canSeeAll = (bool) $request->user()?->canSeeFullHistory();
        $query = AccommodationRequest::with(['room', 'fromRoom', 'processor']);
        if (! $canSeeAll) {
            $query->where('status', 'pending');
        }
        $rows = $query->orderBy('id')
            ->get();

        $headers = ['序号', '申请类型', '学号', '姓名', '性别', '原房间号', '目标房间号', '床位号', '创建人', '创建时间'];
        if ($canSeeAll) {
            $headers = array_merge($headers, ['办理状态', '办理人', '办理时间']);
        }
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        foreach ($headers as $i => $h) {
            $sheet->setCellValue(Coordinate::stringFromColumnIndex($i + 1).'1', $h);
        }
        $lastCol = Coordinate::stringFromColumnIndex(count($headers));
        $sheet->getStyle("A1:{$lastCol}1")->getFont()->setBold(true);
        $sheet->getStyle("A1:{$lastCol}1")->getFill()->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setARGB('FFD9E1F2');

        foreach ($rows as $r => $row) {
            $values = [
                $r + 1,
                $row->typeLabel(),
                $row->student_no,
                $row->name,
                $row->gender === 'male' ? '男' : ($row->gender === 'female' ? '女' : null),
                $row->from_room_no ?? ($row->type === 'checkout' ? $row->room_no : null),
                in_array($row->type, ['checkin', 'transfer'], true) ? ($row->room?->room_no ?? $row->room_no) : null,
                $row->bed_no,
                $row->created_by_name,
                $row->created_at?->format('Y-m-d H:i'),
            ];
            if ($canSeeAll) {
                $values[] = $row->status === 'processed' ? '已办理' : '待办理';
                $values[] = $row->processor?->username;
                $values[] = $row->processed_at?->format('Y-m-d H:i');
            }
            foreach ($values as $c => $v) {
                $coord = Coordinate::stringFromColumnIndex($c + 1).($r + 2);
                // 学号为长数字须按文本写入，避免 Excel 显示成科学计数法
                if ($c === 2) {
                    $sheet->setCellValueExplicit($coord, $v === null ? null : (string) $v, DataType::TYPE_STRING);
                } else {
                    $sheet->setCellValue($coord, $v);
                }
            }
        }
        foreach (range(1, count($headers)) as $c) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($c))->setWidth($c === 1 ? 8 : 16);
        }
        // 学号列(第3列C)设为文本格式
        $sheet->getStyle('C')->getNumberFormat()->setFormatCode('@');

        $filename = '住宿申请导出_'.now()->format('Ymd_His').'.xlsx';
        ob_start();
        (new Xlsx($spreadsheet))->save('php://output');
        $content = ob_get_clean();

        return response($content, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename*=UTF-8''".rawurlencode($filename),
        ]);
    }

    /** GET /api/accommodation-requests/template 申请单导入模板 */
    /** GET /api/accommodation-requests/template 预安排入住导入模板（精简 5 列） */
    public function importTemplate()
    {
        $headers = ['学号', '姓名', '性别', '房间号', '床位号'];
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('预安排入住导入');
        foreach ($headers as $i => $h) {
            $sheet->setCellValue(Coordinate::stringFromColumnIndex($i + 1).'1', $h);
        }
        $lastCol = Coordinate::stringFromColumnIndex(count($headers));
        $sheet->getStyle("A1:{$lastCol}1")->getFont()->setBold(true);
        $sheet->getStyle("A1:{$lastCol}1")->getFill()->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setARGB('FFD9E1F2');
        foreach (range(1, count($headers)) as $c) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($c))->setWidth(18);
        }
        // 学号强制文本格式，避免长数字被 Excel 显示成科学计数法
        $sheet->getStyle('A')->getNumberFormat()->setFormatCode('@');

        $notes = $spreadsheet->createSheet();
        $notes->setTitle('导入说明');
        $lines = [
            '预安排入住 Excel 导入说明',
            '',
            '1. 表头（第 1 行）为字段名，请按列顺序填写，不要改列名。',
            '2. 必填：学号、姓名、性别（男/女）、房间号；床位号选填（正整数）。',
            '3. 房间号须先在「房源管理」中存在，且房间未住满、指定床位未被占用。',
            '4. 导入后生成「待入住」占位记录（占床位）及「预安排入住」待办理申请单，',
            '   请在「住宿办理」中逐条办理入住后才转为已入住；预安排写历史流水，不写工作量/待办。',
            '5. 按学号判重：已有待办理预安排入住申请单的学生会跳过，避免重复导入。',
            '6. 兼容旧版 34 列住宿模板与 7 列申请单模板，系统按表头列名自动识别。',
        ];
        foreach ($lines as $i => $line) {
            $notes->setCellValue('A'.($i + 1), $line);
        }
        $notes->getStyle('A1')->getFont()->setBold(true);
        $notes->getColumnDimension('A')->setWidth(100);

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, '预安排入住导入模板.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /** POST /api/accommodation-requests/import 导入预安排入住待办理申请单 */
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
        } catch (\Throwable) {
            return $this->fail(5002, '文件无法解析，请按模板列顺序填写后再上传');
        }

        $rows = $spreadsheet->getSheet(0)->toArray(null, true, true, true);
        // 按表头列名定位（兼容精简 5 列 / 旧 7 列申请单 / 旧 34 列住宿模板）
        $headerLine = null;
        $colMap = [];
        foreach ($rows as $line => $row) {
            $norm = [];
            foreach ($row as $col => $val) {
                $norm[trim((string) $val)] = $col;
            }
            if (isset($norm['学号'])) {
                $headerLine = $line;
                $colMap = $norm;

                break;
            }
        }
        if ($headerLine === null) {
            return $this->fail(5002, '未找到表头「学号」，请使用导入模板');
        }
        $pick = function (string ...$names) use ($colMap) {
            foreach ($names as $n) {
                if (isset($colMap[$n])) {
                    return $colMap[$n];
                }
            }

            return null;
        };
        $cStudentNo = $pick('学号');
        $cName = $pick('姓名');
        $cGender = $pick('性别');
        $cRoom = $pick('房间号', '目标房间号');
        $cBed = $pick('床位号');
        $cType = $pick('申请类型');
        $cFromRoom = $pick('原房间号');

        $roomMap = Room::query()->get()->keyBy(fn ($r) => (string) $r->room_no);
        $imported = 0;
        $skipped = 0;
        $errors = [];

        foreach ($rows as $line => $row) {
            if ($line <= $headerLine) {
                continue;
            }
            $g = fn ($col) => $col === null ? '' : trim((string) ($row[$col] ?? ''));
            $studentNo = $g($cStudentNo);
            $name = $g($cName);
            if ($studentNo === '' && $name === '') {
                continue;
            }
            if ($studentNo === '' || $name === '') {
                $errors[] = "第{$line}行：学号/姓名不完整";
                $skipped++;

                continue;
            }

            $typeInput = $cType ? $g($cType) : '';
            $type = ($typeInput !== '' && isset(self::TYPE_MAP[$typeInput])) ? self::TYPE_MAP[$typeInput] : 'checkin';
            $gender = match ($g($cGender)) { '男' => 'male', '女' => 'female', default => null };
            $targetRoomNo = $g($cRoom) ?: null;
            $fromRoomNo = $g($cFromRoom) ?: null;
            $bedRaw = $cBed ? ($row[$cBed] ?? null) : null;
            $bedNo = is_numeric($bedRaw) ? (int) $bedRaw : null;

            $targetRoom = $targetRoomNo ? $roomMap->get($targetRoomNo) : null;
            $fromRoom = $fromRoomNo ? $roomMap->get($fromRoomNo) : null;

            // 判重：同一学号已有待办理的预安排入住申请单则跳过，避免重复占床
            if ($type === 'checkin' && AccommodationRequest::where('type', 'checkin')
                ->where('student_no', $studentNo)->where('status', 'pending')->exists()) {
                $skipped++;

                continue;
            }

            try {
                $this->createRequest([
                    'type' => $type,
                    'student_no' => $studentNo,
                    'name' => $name,
                    'gender' => $gender,
                    'room_id' => in_array($type, ['checkin', 'transfer'], true) ? ($targetRoom?->id) : ($fromRoom?->id),
                    'bed_no' => $bedNo,
                    'from_room_no' => $fromRoomNo,
                ], $request->user());
                $imported++;
            } catch (\Throwable $e) {
                $errors[] = "第{$line}行：".$e->getMessage();
                $skipped++;
            }
        }

        $msg = "已导入 {$imported} 条预安排入住申请";
        if ($skipped) {
            $msg .= "，跳过 {$skipped} 条";
        }

        return $this->ok(['imported' => $imported, 'skipped' => $skipped, 'errors' => $errors], $msg);
    }

    /** GET /api/accommodation-requests/checkout-template 批量退宿导入模板（只填学号） */
    public function checkoutTemplate()
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('批量退宿导入');
        $sheet->setCellValue('A1', '学号');
        $sheet->getStyle('A1')->getFont()->setBold(true);
        $sheet->getStyle('A1')->getFill()->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setARGB('FFD9E1F2');
        $sheet->getColumnDimension('A')->setWidth(24);
        $sheet->getStyle('A')->getNumberFormat()->setFormatCode('@');

        $notes = $spreadsheet->createSheet();
        $notes->setTitle('导入说明');
        $lines = [
            '批量退宿 Excel 导入说明',
            '',
            '1. 只需在第 1 行表头「学号」下方逐行填写学号，不要增加或修改列名。',
            '2. 系统按学号自动匹配在住学生（姓名、房间由在住记录带出），',
            '   生成「预退宿」待办理申请单，与房源管理点击「退宿」完全同一流程。',
            '3. 请在「住宿办理」中逐条办理退宿，办理时填写退宿时间并写流水/工作量、释放床位。',
            '4. 按学号判重：已有待办理预退宿申请单、或找不到在住记录的行会跳过并列出原因。',
        ];
        foreach ($lines as $i => $line) {
            $notes->setCellValue('A'.($i + 1), $line);
        }
        $notes->getStyle('A1')->getFont()->setBold(true);
        $notes->getColumnDimension('A')->setWidth(100);

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, '批量退宿导入模板.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /** POST /api/accommodation-requests/import-checkout/preview 批量退宿匹配预览（只匹配不写库） */
    public function previewCheckout(Request $request): JsonResponse
    {
        $matched = $this->matchCheckoutRows($request);
        if (isset($matched['error'])) {
            return $this->fail($matched['error']['code'], $matched['error']['message']);
        }

        $rows = array_map(fn (array $r) => [
            'line' => $r['line'],
            'student_no' => $r['student_no'],
            'name' => $r['name'],
            'room_no' => $r['room_no'],
            'status' => $r['status'],
            'reason' => $r['reason'],
        ], $matched['rows']);

        return $this->ok([
            'rows' => $rows,
            'matched' => $matched['matched'],
            'skipped' => $matched['skipped'],
        ], "匹配完成：可导入 {$matched['matched']} 条，跳过 {$matched['skipped']} 条");
    }

    /** POST /api/accommodation-requests/import-checkout 批量退宿（导入学号 → 建预退宿申请单） */
    public function importCheckout(Request $request): JsonResponse
    {
        $matched = $this->matchCheckoutRows($request);
        if (isset($matched['error'])) {
            return $this->fail($matched['error']['code'], $matched['error']['message']);
        }

        $imported = 0;
        $skipped = 0;
        $errors = [];
        foreach ($matched['rows'] as $r) {
            if ($r['status'] !== 'matched') {
                $skipped++;
                $errors[] = $r['reason'];

                continue;
            }
            try {
                $this->createRequest([
                    'type' => 'checkout',
                    'student_no' => $r['student_no'],
                    'name' => $r['accommodation']->name,
                    'gender' => $r['accommodation']->gender,
                    'accommodation_id' => $r['accommodation']->id,
                ], $request->user());
                $imported++;
            } catch (\Throwable $e) {
                $errors[] = "第{$r['line']}行：学号 {$r['student_no']} ".$e->getMessage();
                $skipped++;
            }
        }

        $msg = "已导入 {$imported} 条预退宿申请";
        if ($skipped) {
            $msg .= "，跳过 {$skipped} 条";
        }

        return $this->ok(['imported' => $imported, 'skipped' => $skipped, 'errors' => $errors], $msg);
    }

    /**
     * 批量退宿公共解析 + 匹配（preview 与 import 共用，保证口径一致）。
     * 返回 ['rows' => [...], 'matched' => int, 'skipped' => int] 或 ['error' => ['code','message']]。
     */
    private function matchCheckoutRows(Request $request): array
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls'],
        ], [
            'file.required' => '请选择要导入的 Excel 文件',
            'file.mimes' => '仅支持 .xlsx / .xls 格式文件',
        ]);

        try {
            $spreadsheet = IOFactory::load($request->file('file')->getRealPath());
        } catch (\Throwable) {
            return ['error' => ['code' => 5002, 'message' => '文件无法解析，请使用批量退宿导入模板']];
        }

        $rows = $spreadsheet->getSheet(0)->toArray(null, true, true, true);
        $headerLine = null;
        $colStudentNo = null;
        foreach ($rows as $line => $row) {
            foreach ($row as $col => $val) {
                if (trim((string) $val) === '学号') {
                    $headerLine = $line;
                    $colStudentNo = $col;

                    break 2;
                }
            }
        }
        if ($headerLine === null) {
            return ['error' => ['code' => 5002, 'message' => '未找到表头「学号」，请使用批量退宿导入模板']];
        }

        $normalizeStudentNo = function ($raw): string {
            if ($raw === null) {
                return '';
            }
            if (is_float($raw) || is_int($raw)) {
                return number_format((float) $raw, 0, '', '');
            }
            $s = trim((string) $raw);
            // Excel 把长数字学号存成数值时可能读成科学计数法字符串，还原为完整整数
            if (preg_match('/^\d+(?:\.0+)?[eE]\+?\d+$/', $s)) {
                return number_format((float) $s, 0, '', '');
            }

            return $s;
        };

        $result = [];
        $matched = 0;
        $skipped = 0;
        foreach ($rows as $line => $row) {
            if ($line <= $headerLine) {
                continue;
            }
            $studentNo = $normalizeStudentNo($row[$colStudentNo] ?? null);
            if ($studentNo === '') {
                continue;
            }

            // 判重：该学号已有待办理预退宿申请单则跳过
            if (AccommodationRequest::where('type', 'checkout')
                ->where('student_no', $studentNo)->where('status', 'pending')->exists()) {
                $skipped++;
                $result[] = [
                    'line' => $line, 'student_no' => $studentNo, 'name' => null, 'room_no' => null,
                    'status' => 'skipped', 'reason' => "第{$line}行：学号 {$studentNo} 已有待办理预退宿申请，跳过",
                    'accommodation' => null,
                ];

                continue;
            }

            $accommodation = $this->findLivingAccommodation($studentNo);
            if (! $accommodation) {
                $skipped++;
                $result[] = [
                    'line' => $line, 'student_no' => $studentNo, 'name' => null, 'room_no' => null,
                    'status' => 'skipped', 'reason' => "第{$line}行：学号 {$studentNo} 未找到该学生的在住记录",
                    'accommodation' => null,
                ];

                continue;
            }

            $matched++;
            $result[] = [
                'line' => $line, 'student_no' => $studentNo,
                'name' => $accommodation->name, 'room_no' => $accommodation->room?->room_no,
                'status' => 'matched', 'reason' => null, 'accommodation' => $accommodation,
            ];
        }

        return ['rows' => $result, 'matched' => $matched, 'skipped' => $skipped];
    }

    /** 创建一条预操作单（store 与 import 共用） */
    private function createRequest(array $data, ?\App\Models\User $user): AccommodationRequest
    {
        return DB::transaction(function () use ($data, $user) {
            $type = $data['type'];
            if (! array_key_exists($type, AccommodationRequest::TYPE_LABELS)) {
                throw new \InvalidArgumentException('预操作类型无效');
            }
            if ($type === 'checkin' && empty($data['gender'])) {
                throw new \InvalidArgumentException('请选择性别');
            }

            $accommodation = null;
            $fromRoomId = null;
            $fromRoomNo = $data['from_room_no'] ?? null;
            $roomId = $data['room_id'] ?? null;
            $roomNo = null;
            $room = null;

            if (in_array($type, ['transfer', 'checkout'], true)) {
                $accommodation = $this->findLivingAccommodation(
                    $data['student_no'],
                    $data['accommodation_id'] ?? null,
                    $fromRoomNo
                );
                if (! $accommodation) {
                    throw new \InvalidArgumentException('未找到该学生的在住记录，无法创建预操作单');
                }
                $fromRoomId = $accommodation->room_id;
                $fromRoomNo = $accommodation->room?->room_no;
                if ($type === 'checkout') {
                    $roomId = $accommodation->room_id;
                    $roomNo = $fromRoomNo;
                }
            }

            if (in_array($type, ['checkin', 'transfer'], true)) {
                if (! $roomId) {
                    throw new \InvalidArgumentException('请选择目标房间');
                }
                $room = Room::find($roomId);
                if (! $room) {
                    throw new \InvalidArgumentException('目标房间不存在');
                }
                $roomNo = $room->room_no;
            }

            // 预安排入住：房源管理阶段即落一条「待入住」住宿记录占床位，
            // 使房源网格/床位窗显示人数、支持详情/编辑/调宿/退宿/删除；不写待办、工作量，写预安排流水。
            if ($type === 'checkin') {
                $bedNo = $data['bed_no'] ?? null;
                $this->assertRoomHasSpace($room, $bedNo);

                $controller = app(AccommodationController::class);
                $accommodation = Accommodation::create($controller->existingColumnsOnly([
                    'room_id' => $room->id,
                    'student_no' => $data['student_no'],
                    'name' => $data['name'],
                    'gender' => $data['gender'],
                    'bed_no' => $bedNo,
                    'biz_type' => 'checkin',
                    'status' => AccommodationStatus::LIVING,
                    'stay_status' => 'pending_checkin',
                    'is_procedure_done' => false,
                    'check_in_at' => null,
                    'check_out_at' => null,
                    'created_by_name' => $user?->username,
                ]));
            }

            $request = AccommodationRequest::create([
                'type' => $type,
                'accommodation_id' => $accommodation?->id,
                'student_no' => $data['student_no'],
                'name' => $data['name'],
                'gender' => $data['gender'] ?? $accommodation?->gender,
                'from_room_id' => $fromRoomId,
                'from_room_no' => $fromRoomNo,
                'room_id' => $roomId,
                'room_no' => $roomNo,
                'bed_no' => $data['bed_no'] ?? null,
                'status' => 'pending',
                'created_by' => $user?->id,
                'created_by_name' => $user?->username,
            ]);

            // 预安排本身也是住宿历史的一环；正式办理时通过 request_id 关联本条流水。
            $flowAccommodation = $accommodation ?: new Accommodation([
                'student_no' => $request->student_no,
                'name' => $request->name,
                'room_id' => $request->room_id,
                'bed_no' => $request->bed_no,
            ]);
            app(AccommodationController::class)->writeFlow($flowAccommodation, $type, now()->toDateTimeString(), [
                'room_no' => $request->room_no,
                'from_room_no' => $request->from_room_no,
                'bed_no' => $request->bed_no,
                '_stage' => 'pre',
                '_request_id' => $request->id,
            ], $user?->username);

            return $request;
        });
    }

    /** 预安排入住床位校验：房间未住满 + 指定床位未被占用 */
    private function assertRoomHasSpace(Room $room, ?int $bedNo): void
    {
        $beds = (int) $room->beds;
        if ($beds <= 0) {
            throw new \InvalidArgumentException("房间 {$room->room_no} 未设置床位数，无法安排入住");
        }
        $living = $room->accommodations()->effectiveLiving();
        if ($living->count() >= $beds) {
            throw new \InvalidArgumentException("房间 {$room->room_no} 床位已满，无法安排入住");
        }
        if ($bedNo !== null && (clone $living)->where('bed_no', $bedNo)->exists()) {
            throw new \InvalidArgumentException("房间 {$room->room_no} 床位 {$bedNo} 已被占用");
        }
    }

    /** 按 accommodation_id 或 学号(+原房间) 定位在住记录 */
    private function findLivingAccommodation(string $studentNo, ?int $accommodationId = null, ?string $roomNo = null): ?Accommodation
    {
        $query = Accommodation::with('room')
            ->where('student_no', $studentNo)
            ->where('status', '!=', AccommodationStatus::MOVED_OUT)
            ->where(function ($q) {
                $q->whereNull('check_out_at')->orWhere('check_out_at', '>', Carbon::today());
            });
        if ($accommodationId) {
            $query->where('id', $accommodationId);
        }
        if ($roomNo) {
            $query->whereHas('room', fn ($q) => $q->where('room_no', $roomNo));
        }

        return $query->orderByDesc('id')->first();
    }

    /** 办理时定位在住记录（以建单时绑定的 accommodation_id 为准，兜底按学号查） */
    private function resolveAccommodation(AccommodationRequest $req): ?Accommodation
    {
        if ($req->accommodation_id) {
            $a = Accommodation::find($req->accommodation_id);
            if ($a) {
                return $a;
            }
        }

        return $this->findLivingAccommodation($req->student_no, null, $req->from_room_no);
    }

    private function toRow(AccommodationRequest $r): array
    {
        return [
            'id' => $r->id,
            'type' => $r->type,
            'type_label' => $r->typeLabel(),
            'accommodation_id' => $r->accommodation_id,
            'student_no' => $r->student_no,
            'name' => $r->name,
            'gender' => $r->gender,
            'gender_label' => $r->gender === 'male' ? '男' : ($r->gender === 'female' ? '女' : null),
            'from_room_id' => $r->from_room_id,
            'from_room_no' => $r->from_room_no ?? ($r->type === 'checkout' ? ($r->room?->room_no ?? $r->room_no) : null),
            'room_id' => $r->room_id,
            'room_no' => in_array($r->type, ['checkin', 'transfer'], true) ? ($r->room?->room_no ?? $r->room_no) : null,
            'bed_no' => $r->bed_no,
            'status' => $r->status,
            'status_label' => $r->status === 'processed' ? '已办理' : '待办理',
            'processed_at' => $r->processed_at?->format('Y-m-d H:i'),
            'processed_by_name' => $r->processor?->username,
            'created_by_name' => $r->created_by_name,
            'created_at' => $r->created_at?->format('Y-m-d H:i'),
        ];
    }
}
