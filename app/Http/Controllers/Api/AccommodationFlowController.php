<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccommodationFlow;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * 住宿流水只读查询（房源管理「调宿历史」入口）。
 * 数据源为 accommodation_flows 中 action=transfer 的流水记录，
 * 由入住/调宿/退宿办理及到期定时任务统一写入，无需另建历史表。
 */
class AccommodationFlowController extends Controller
{
    use ApiResponse;

    /** GET /api/accommodation-flows/transfers 调宿历史（分页 + 筛选） */
    public function transfers(Request $request)
    {
        $query = $this->transferQuery($request);
        $withBedNo = Schema::hasColumn('accommodation_flows', 'bed_no');
        $paginator = $query->orderByDesc('id')
            ->paginate((int) $request->input('pageSize', 10));
        $paginator->setCollection($paginator->getCollection()
            ->map(fn (AccommodationFlow $f) => $this->toRow($f, $withBedNo)));

        return $this->page($paginator);
    }

    /** GET /api/accommodation-flows/transfers/export 调宿历史导出 */
    public function transfersExport(Request $request)
    {
        $withBedNo = Schema::hasColumn('accommodation_flows', 'bed_no');
        $rows = $this->transferQuery($request)->orderByDesc('id')->get();

        $headers = ['序号', '学号', '姓名', '原房间号', '新房间号'];
        if ($withBedNo) {
            $headers[] = '床位号';
        }
        $headers = array_merge($headers, ['调宿时间', '操作人', '调整申请', '物品清理', '家具状态', '备注']);

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('调宿历史');
        foreach ($headers as $i => $h) {
            $sheet->setCellValue(Coordinate::stringFromColumnIndex($i + 1).'1', $h);
        }
        $lastCol = Coordinate::stringFromColumnIndex(count($headers));
        $sheet->getStyle("A1:{$lastCol}1")->getFont()->setBold(true);
        $sheet->getStyle("A1:{$lastCol}1")->getFill()->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setARGB('FFD9E1F2');

        $yesNo = fn ($v) => $v === null ? null : ($v ? '是' : '否');
        $furniture = fn ($v) => match ($v) {
            'complete' => '完好', 'missing' => '缺失', 'damaged' => '损坏', default => null,
        };
        foreach ($rows as $r => $f) {
            $values = [$r + 1, $f->student_no, $f->name, $f->from_room_no, $f->room_no];
            if ($withBedNo) {
                $values[] = $f->bed_no;
            }
            $values = array_merge($values, [
                $this->formatActionAt($f->action_at),
                $f->operator,
                $yesNo($f->has_transfer_application),
                $yesNo($f->is_belongings_cleared),
                $furniture($f->furniture_state),
                $f->remark,
            ]);
            foreach ($values as $c => $v) {
                $coord = Coordinate::stringFromColumnIndex($c + 1).($r + 2);
                // 学号按文本写入，避免长数字显示成科学计数法
                if ($c === 1) {
                    $sheet->setCellValueExplicit($coord, $v === null ? null : (string) $v, DataType::TYPE_STRING);
                } else {
                    $sheet->setCellValue($coord, $v);
                }
            }
        }
        foreach (range(1, count($headers)) as $c) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($c))->setWidth($c === count($headers) ? 30 : 16);
        }
        $sheet->getStyle('B')->getNumberFormat()->setFormatCode('@');

        $filename = '调宿历史_'.now()->format('Ymd_His').'.xlsx';
        ob_start();
        (new Xlsx($spreadsheet))->save('php://output');
        $content = ob_get_clean();

        return response($content, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename*=UTF-8''".rawurlencode($filename),
        ]);
    }

    /** 公共筛选：仅 transfer 流水，支持关键字/房间号/日期区间 */
    private function transferQuery(Request $request)
    {
        $query = AccommodationFlow::query()->where('action', 'transfer');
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

    private function toRow(AccommodationFlow $f, bool $withBedNo): array
    {
        $row = [
            'id' => $f->id,
            'student_no' => $f->student_no,
            'name' => $f->name,
            'from_room_no' => $f->from_room_no,
            'room_no' => $f->room_no,
            'action_at' => $this->formatActionAt($f->action_at),
            'operator' => $f->operator,
            'has_transfer_application' => $f->has_transfer_application,
            'is_belongings_cleared' => $f->is_belongings_cleared,
            'furniture_state' => $f->furniture_state,
            'remark' => $f->remark,
            'created_at' => $f->created_at?->format('Y-m-d H:i'),
        ];
        if ($withBedNo) {
            $row['bed_no'] = $f->bed_no;
        }

        return $row;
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
