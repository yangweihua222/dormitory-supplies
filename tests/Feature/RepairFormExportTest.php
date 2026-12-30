<?php

namespace Tests\Feature;

use App\Models\Repair;
use App\Models\User;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 报修表单 PDF 导出的数据源接口：只返回甲方登记表 7 列、并遵循搜索条件。 */
class RepairFormExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_list_and_xlsx_export_include_creator(): void
    {
        $creator = User::factory()->create(['username' => '填报人张三']);
        Repair::create([
            'report_date' => '2026-12-30', 'location' => 'A栋301室', 'category' => 'water',
            'sub_category' => '水管', 'reporter_id' => $creator->id,
        ]);

        $this->assertDatabaseHas('repairs', ['reporter_id' => $creator->id]);
        $listResponse = $this->actingAs($this->adminUser())->getJson('/api/repairs');
        $listResponse->assertOk();
        $this->assertSame('填报人张三', $listResponse->json('data.list.0.reporter'));

        $response = $this->actingAs($this->adminUser())->get('/api/repairs/export');
        $response->assertOk();
        $base = $response->baseResponse ?? $response;
        $tmp = tempnam(sys_get_temp_dir(), 'repair-export-xlsx').'.xlsx';
        file_put_contents($tmp, (string) $base->getContent());
        $rows = IOFactory::load($tmp)->getActiveSheet()->toArray();
        $headers = $rows[0];
        $this->assertContains('填报人', $headers);
        $this->assertSame('填报人张三', $rows[1][array_search('填报人', $headers, true)]);
    }

    public function test_export_rows_returns_exactly_seven_columns(): void
    {
        $admin = $this->adminUser();
        Repair::create([
            'report_date' => '2026-08-26', 'location' => 'A栋301室', 'category' => 'water',
            'sub_category' => '水管', 'description' => '马桶堵塞，无法冲水', 'appoint_period' => 'am',
            'is_agree_proxy' => true, 'contact' => '13800000001', 'is_reported_platform' => false,
        ]);

        $res = $this->actingAs($admin)->getJson('/api/repairs/export-rows');
        $res->assertOk()->assertJsonPath('code', 0);
        $row = $res->json('data.0');

        $this->assertSame([
            'report_date', 'location', 'category', 'sub_category', 'description', 'agree', 'contact',
        ], array_keys($row));
        $this->assertSame('2026-08-26', $row['report_date']);
        $this->assertSame('A栋301室', $row['location']);
        $this->assertSame('水管', $row['sub_category']);
        $this->assertSame('是', $row['agree']);
        $this->assertSame('13800000001', $row['contact']);
    }

    public function test_export_rows_honors_search_filter(): void
    {
        $admin = $this->adminUser();
        $base = [
            'category' => 'water', 'sub_category' => '水管', 'description' => 'x',
            'appoint_period' => 'am', 'is_agree_proxy' => false, 'contact' => '13800000000',
            'is_reported_platform' => false,
        ];
        Repair::create($base + ['report_date' => '2026-08-26', 'location' => '命中地点']);
        Repair::create($base + ['report_date' => '2026-08-27', 'location' => '其他地点']);

        $res = $this->actingAs($admin)->getJson('/api/repairs/export-rows?location='.urlencode('命中'));
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertCount(1, $res->json('data'));
        $this->assertSame('命中地点', $res->json('data.0.location'));
    }

    public function test_agree_no_maps_correctly(): void
    {
        $admin = $this->adminUser();
        Repair::create([
            'report_date' => '2026-08-25', 'location' => 'D栋106室', 'category' => 'wood',
            'sub_category' => '衣柜', 'description' => '合页脱落', 'appoint_period' => 'am',
            'is_agree_proxy' => false, 'contact' => '13800000004', 'is_reported_platform' => false,
        ]);

        $res = $this->actingAs($admin)->getJson('/api/repairs/export-rows');
        $this->assertSame('否', $res->json('data.0.agree'));
    }
}
