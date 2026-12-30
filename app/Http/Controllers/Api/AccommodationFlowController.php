<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccommodationFlow;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * 住宿历史只读查询：覆盖预安排入住/调宿/退宿与正式办理入住/调宿/退宿。
 * 按学生分组展示完整时间线，导出保留逐条流水。
 */
class AccommodationFlowController extends Controller
{
    use ApiResponse;

    private const ACTION_LABELS = ['checkin' => '入住', 'transfer' => '调宿', 'checkout' => '退宿'];

    /** GET /api/accommodation-flows 住宿历史（按学生分组分页） */
    public function index(Request $request)
    {
        $pageSize = max(1, min(100, (int) $request->input('pageSize', 10)));
        $studentQuery = $this->filteredQuery($request)
            ->select('student_no')->selectRaw('MAX(id) as latest_id')
            ->groupBy('student_no')->orderByDesc('latest_id');
        $paginator = $studentQuery->paginate($pageSize);

        $studentNumbers = $paginator->getCollection()->pluck('student_no');
        $events = $this->filteredQuery($request)
            ->whereIn('student_no', $studentNumbers)
            ->orderBy('id')->get()
            ->groupBy('student_no');

        $groups = $paginator->getCollection()->map(function ($student) use ($events) {
            $rows = $events->get($student->student_no, collect());
            $latest = $rows->last();

            return [
                'student_no' => $student->student_no,
                'name' => $latest?->name,
                'latest_at' => $latest ? $this->formatActionAt($latest->action_at) : null,
                'events' => $rows->map(fn (AccommodationFlow $flow) => $this->toRow($flow))->values()->all(),
            ];
        })->values();
        $paginator->setCollection($groups);

        return $this->page($paginator);
    }

    /** 兼容旧前端：保留平铺结构，仅查询正式办理调宿。 */
    public function transfers(Request $request)
    {
        $request->merge(['action' => 'transfer', 'stage' => 'complete']);
        $paginator = $this->filteredQuery($request)->orderByDesc('id')
            ->paginate((int) $request->input('pageSize', 10));
        $paginator->setCollection($paginator->getCollection()
            ->map(fn (AccommodationFlow $flow) => $this->toRow($flow)));

        return $this->page($paginator);
    }

    /** GET /api/accommodation-flows/export 导出住宿历史 */
    public function export(Request $request)
    {
        $rows = $this->filteredQuery($request)->orderBy('student_no')->orderBy('id')->get();
        $headers = ['序号', '学号', '姓名', '业务环节', '原房间号', '目标房间号', '床位号', '办理时间', '操作人', '关联申请', '关联预安排', '物品清理', '家具状态', '调整申请', '退宿转单', '备注'];

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle($request->input('_legacy_transfer') ? '调宿历史' : '住宿历史');
        foreach ($headers as $i => $header) {
            $sheet->setCellValue(Coordinate::stringFromColumnIndex($i + 1).'1', $header);
        }
        $lastCol = Coordinate::stringFromColumnIndex(count($headers));
        $sheet->getStyle("A1:{$lastCol}1")->getFont()->setBold(true);
        $sheet->getStyle("A1:{$lastCol}1")->getFill()->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setARGB('FFD9E1F2');

        $yesNo = fn ($v) => $v === null ? null : ($v ? '是' : '否');
        $furniture = fn ($v) => match ($v) {
            'complete' => '完好', 'missing' => '缺失', 'damaged' => '损坏', default => null,
        };
        foreach ($rows as $r => $flow) {
            $values = [
                $r + 1, $flow->student_no, $flow->name, $this->stageLabel($flow),
                $flow->from_room_no, $flow->room_no, $flow->bed_no,
                $this->formatActionAt($flow->action_at), $flow->operator,
                $flow->request_id, $flow->source_flow_id,
                $yesNo($flow->is_belongings_cleared), $furniture($flow->furniture_state),
                $yesNo($flow->has_transfer_application), $yesNo($flow->has_checkout_order), $flow->remark,
            ];
            foreach ($values as $c => $value) {
                $coord = Coordinate::stringFromColumnIndex($c + 1).($r + 2);
                if (in_array($c, [1, 9, 10], true)) {
                    $sheet->setCellValueExplicit($coord, $value === null ? null : (string) $value, DataType::TYPE_STRING);
                } else {
                    $sheet->setCellValue($coord, $value);
                }
            }
        }
        foreach (range(1, count($headers)) as $c) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($c))->setWidth($c === count($headers) ? 30 : 16);
        }
        $sheet->getStyle('B')->getNumberFormat()->setFormatCode('@');

        $filename = ($request->input('_legacy_transfer') ? '调宿历史_' : '住宿历史_').now()->format('Ymd_His').'.xlsx';
        ob_start();
        (new Xlsx($spreadsheet))->save('php://output');
        $content = ob_get_clean();

        return response($content, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename*=UTF-8''".rawurlencode($filename),
        ]);
    }

    /** 兼容旧前端：仅导出正式办理调宿。 */
    public function transfersExport(Request $request)
    {
        $request->merge(['action' => 'transfer', 'stage' => 'complete', '_legacy_transfer' => 1]);

        return $this->export($request);
    }

    /** 六环节共用筛选：业务动作 / 阶段 / 学号姓名 / 房间 / 操作人 / 日期。 */
    private function filteredQuery(Request $request)
    {
        $query = AccommodationFlow::query();
        if ($action = $request->input('action')) {
            $query->where('action', $action);
        }
        if ($stage = $request->input('stage')) {
            $query->where('stage', $stage);
        }
        $keyword = trim((string) $request->input('keyword', ''));
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->where('student_no', 'like', "%{$keyword}%")
                    ->orWhere('name', 'like', "%{$keyword}%")
                    ->orWhere('from_room_no', 'like', "%{$keyword}%")
                    ->orWhere('room_no', 'like', "%{$keyword}%")
                    ->orWhere('operator', 'like', "%{$keyword}%");
            });
        }
        $roomNo = trim((string) $request->input('room_no', ''));
        if ($roomNo !== '') {
            $query->where(function ($q) use ($roomNo) {
                $q->where('from_room_no', $roomNo)->orWhere('room_no', $roomNo);
            });
        }
        if ($from = $request->input('date_from')) {
            $query->whereDate('action_at', '>=', $from);
        }
        if ($to = $request->input('date_to')) {
            $query->whereDate('action_at', '<=', $to);
        }

        return $query;
    }

    private function toRow(AccommodationFlow $flow): array
    {
        return [
            'id' => $flow->id,
            'accommodation_id' => $flow->accommodation_id,
            'student_no' => $flow->student_no,
            'name' => $flow->name,
            'action' => $flow->action,
            'stage' => $flow->stage ?: 'complete',
            'action_label' => $this->stageLabel($flow),
            'request_id' => $flow->request_id,
            'source_flow_id' => $flow->source_flow_id,
            'from_room_no' => $flow->from_room_no,
            'room_no' => $flow->room_no,
            'bed_no' => $flow->bed_no,
            'action_at' => $this->formatActionAt($flow->action_at),
            'operator' => $flow->operator,
            'has_transfer_application' => $flow->has_transfer_application,
            'is_belongings_cleared' => $flow->is_belongings_cleared,
            'furniture_state' => $flow->furniture_state,
            'has_checkout_order' => $flow->has_checkout_order,
            'remark' => $flow->remark,
        ];
    }

    private function stageLabel(AccommodationFlow $flow): string
    {
        $action = self::ACTION_LABELS[$flow->action] ?? $flow->action;
        if (($flow->stage ?: 'complete') === 'pre') {
            return $flow->action === 'checkin' ? '预安排入住' : '预'.$action;
        }

        return '办理'.$action;
    }

    private function formatActionAt($actionAt): ?string
    {
        if (! $actionAt) {
            return null;
        }

        return $actionAt->format('H:i:s') === '00:00:00'
            ? $actionAt->format('Y-m-d')
            : $actionAt->format('Y-m-d H:i');
    }
}
