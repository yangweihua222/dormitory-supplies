<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/**
 * 全部 xlsx 导出的「首列序号」统一口径回归。
 *
 * 背景：后端 ExportsExcel trait 与手写控制器原本都不插序号，前端只做 Blob 下载，
 * 且既有导出测试只校验 content-type，导致「导出无序号」一直漏检。
 * 统一口径：首列表头「序号」、序号列宽 8、数据行连续编号、合计/总计行留空不占号。
 */
class ExportIndexColumnTest extends TestCase
{
    use RefreshDatabase;

    /** 17 个直接生成 xlsx 文件的导出接口（考勤交叉矩阵、/repairs/export-rows 纯数据 JSON 不适用） */
    private const XLSX_EXPORTS = [
        '/api/schedules/export',
        '/api/visitor-records/export',
        '/api/work-records/export',
        '/api/leaves/export',
        '/api/rooms/export',
        '/api/accommodations/export',
        '/api/repairs/export',
        '/api/safety-checks/export',
        '/api/fire-volunteers/export',
        '/api/fire-trainings/export',
        '/api/assessments/export',
        '/api/assessment-appeals/export',
    ];

    public function test_every_xlsx_export_has_index_header_as_first_column(): void
    {
        $admin = $this->adminUser();

        foreach (self::XLSX_EXPORTS as $uri) {
            $res = $this->actingAs($admin)->get($uri);
            $res->assertOk();
            $this->assertStringStartsWith("PK\x03\x04", $this->bytes($res), "{$uri} 必须返回真实 xlsx");

            $sheet = $this->sheet($this->bytes($res));
            $this->assertSame('序号', $sheet->getCell('A1')->getValue(), "{$uri} 首列表头必须是「序号」");
            $this->assertEquals(8, $sheet->getColumnDimension('A')->getWidth(), "{$uri} 序号列宽应为 8");
            // 原第 2 列起才是业务列，确保数据没有被整体错位到 A 列
            $this->assertNotSame('序号', $sheet->getCell('B1')->getValue());
        }
    }

    public function test_schedule_export_does_not_include_status_column(): void
    {
        $sheet = $this->sheet($this->bytes($this->actingAs($this->adminUser())->get('/api/schedules/export')));

        $this->assertSame('序号', $sheet->getCell('A1')->getValue());
        $this->assertSame('下班时间', $sheet->getCell('F1')->getValue());
        $this->assertNotSame('状态', $sheet->getCell('G1')->getValue());
    }

    /** 有数据时序号连续递增，业务数据整体右移一列（用房源导出验证手写控制器） */
    public function test_handwritten_export_numbers_rows_continuously(): void
    {
        $admin = $this->adminUser();
        foreach (['I201', 'I202', 'I203'] as $i => $no) {
            \App\Models\Room::create([
                'room_code' => $no, 'room_no' => $no, 'type' => 'dorm',
                'beds' => 4, 'floor' => 2,
            ]);
        }

        $sheet = $this->sheet($this->bytes($this->actingAs($admin)->get('/api/rooms/export')));
        $this->assertSame('序号', $sheet->getCell('A1')->getValue());
        $this->assertSame('房间号', $sheet->getCell('B1')->getValue());
        foreach ([1, 2, 3] as $i => $seq) {
            $row = $i + 2;
            $this->assertSame($seq, (int) $sheet->getCell("A{$row}")->getValue());
            $this->assertNotEmpty((string) $sheet->getCell("B{$row}")->getValue(), '业务列应落在 B 起');
        }
    }

    private function bytes($response): string
    {
        $base = $response->baseResponse ?? $response;
        if ($base instanceof StreamedResponse) {
            ob_start();
            $base->sendContent();

            return (string) ob_get_clean();
        }

        return (string) $base->getContent();
    }

    private function sheet(string $bytes): Worksheet
    {
        $tmp = tempnam(sys_get_temp_dir(), 'idx-xlsx').'.xlsx';
        file_put_contents($tmp, $bytes);

        return IOFactory::load($tmp)->getActiveSheet();
    }
}
