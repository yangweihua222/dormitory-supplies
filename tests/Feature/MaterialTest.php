<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Menu;
use App\Models\ScrapApplication;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/** 物资管理：一张资产表按状态流转（库存/在用/报废）+ 报废审批单联动 + 聚合统计 + 权限 */
class MaterialTest extends TestCase
{
    use RefreshDatabase;

    private function adminWithMenu(): User
    {
        $admin = $this->adminUser();
        $menu = Menu::updateOrCreate(['key' => 'material'], ['label' => '物资管理', 'sort' => 28]);
        $admin->menus()->syncWithoutDetaching([$menu->id]);

        return $admin->refresh();
    }

    public function test_store_creates_stock_asset(): void
    {
        $admin = $this->adminWithMenu();

        $res = $this->actingAs($admin)->postJson('/api/assets', [
            'asset_name' => '单人铁床', 'asset_no' => 'JJ001', 'spec_model' => '2000*900',
            'unit_price' => '800.50', 'purchase_date' => '2018',
        ]);
        $res->assertOk()->assertJsonPath('code', 0);
        $data = $res->json('data');

        $this->assertSame('stock', $data['status']);
        $this->assertSame('库存', $data['status_label']);
        $this->assertDatabaseHas('assets', ['asset_name' => '单人铁床', 'status' => 'stock', 'asset_no' => 'JJ001']);
    }

    public function test_asset_name_is_required(): void
    {
        $admin = $this->adminWithMenu();
        $res = $this->actingAs($admin)->postJson('/api/assets', ['asset_no' => 'X1']);
        $res->assertStatus(422)->assertJsonPath('code', 2001);
        $this->assertDatabaseMissing('assets', ['asset_no' => 'X1']);
    }

    public function test_index_filters_by_status(): void
    {
        $admin = $this->adminWithMenu();
        Asset::create(['asset_name' => '椅子', 'status' => 'stock']);
        Asset::create(['asset_name' => '桌子', 'status' => 'in_use', 'location' => '702']);

        $res = $this->actingAs($admin)->getJson('/api/assets?status=in_use');
        $res->assertOk()->assertJsonPath('code', 0);
        $list = $res->json('data.list');
        $this->assertCount(1, $list);
        $this->assertSame('桌子', $list[0]['asset_name']);
    }

    public function test_index_without_status_returns_all_statuses(): void
    {
        $admin = $this->adminWithMenu();
        Asset::create(['asset_name' => '椅子', 'status' => 'stock']);
        Asset::create(['asset_name' => '桌子', 'status' => 'in_use', 'location' => '702']);
        Asset::create(['asset_name' => '柜子', 'status' => 'scrapped']);

        $res = $this->actingAs($admin)->getJson('/api/assets');
        $res->assertOk()->assertJsonPath('code', 0);
        $list = $res->json('data.list');
        $this->assertCount(3, $list);
        $labels = collect($list)->pluck('status_label')->all();
        $this->assertContains('库存', $labels);
        $this->assertContains('在用', $labels);
        $this->assertContains('报废', $labels);

        $filtered = $this->actingAs($admin)->getJson('/api/assets?status=scrapped');
        $this->assertCount(1, $filtered->json('data.list'));
    }

    public function test_use_and_return_toggle_status(): void
    {
        $admin = $this->adminWithMenu();
        $asset = Asset::create(['asset_name' => '衣柜', 'status' => 'stock']);

        $res = $this->actingAs($admin)->postJson("/api/assets/{$asset->id}/use", [
            'location' => '705', 'manager' => '徐长东', 'use_status' => '在用',
        ]);
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('in_use', $asset->refresh()->status->value);
        $this->assertSame('705', $asset->location);

        $ret = $this->actingAs($admin)->postJson("/api/assets/{$asset->id}/return");
        $ret->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('stock', $asset->refresh()->status->value);
        $this->assertNull($asset->location);
        $this->assertNull($asset->manager);
    }

    public function test_use_requires_stock_and_return_requires_in_use(): void
    {
        $admin = $this->adminWithMenu();
        $inUse = Asset::create(['asset_name' => '椅子', 'status' => 'in_use', 'location' => '702']);

        $res = $this->actingAs($admin)->postJson("/api/assets/{$inUse->id}/use", ['location' => '703']);
        $res->assertOk()->assertJsonPath('code', 2003);

        $stock = Asset::create(['asset_name' => '桌子', 'status' => 'stock']);
        $res2 = $this->actingAs($admin)->postJson("/api/assets/{$stock->id}/return");
        $res2->assertOk()->assertJsonPath('code', 2003);
    }

    public function test_summary_groups_by_asset_name(): void
    {
        $admin = $this->adminWithMenu();
        Asset::create(['asset_name' => '上下铁床', 'status' => 'stock']);
        Asset::create(['asset_name' => '上下铁床', 'status' => 'stock']);
        Asset::create(['asset_name' => '椅子', 'status' => 'stock']);
        Asset::create(['asset_name' => '椅子', 'status' => 'in_use', 'location' => '702']);

        $res = $this->actingAs($admin)->getJson('/api/assets/summary?status=stock');
        $res->assertOk()->assertJsonPath('code', 0);
        $rows = collect($res->json('data'))->keyBy('asset_name');
        $this->assertSame(2, $rows['上下铁床']['qty']);
        $this->assertSame(1, $rows['椅子']['qty']);
    }

    public function test_scrap_application_syncs_asset_to_scrapped(): void
    {
        $admin = $this->adminWithMenu();
        $asset = Asset::create(['asset_name' => '吸尘器', 'status' => 'in_use', 'location' => '702', 'unit_price' => 4500]);

        $res = $this->actingAs($admin)->postJson('/api/scrap-applications', [
            'form_unit' => '国际学院', 'applicant' => '刘天骄', 'phone' => '83911755', 'apply_date' => '2026-11-18',
            'items' => [[
                'asset_id' => $asset->id, 'asset_no' => '12009062', 'device_name' => '吸尘器',
                'spec_model' => '1300W', 'unit_price' => 4500, 'purchase_date' => '2012.6.25',
                'scrap_reason' => 'useless', 'location' => '702',
            ]],
        ]);
        $res->assertOk()->assertJsonPath('code', 0);
        $data = $res->json('data');

        $this->assertSame(1, $data['total_count']);
        $this->assertSame('4500.00', $data['total_price']);
        $this->assertSame('scrapped', $asset->refresh()->status->value);
        $this->assertSame('useless', $asset->refresh()->scrap_reason->value);
        $this->assertDatabaseHas('scrap_applications', ['applicant' => '刘天骄', 'form_unit' => '国际学院']);
    }

    public function test_scrap_application_can_scrap_stock_asset(): void
    {
        $admin = $this->adminWithMenu();
        $asset = Asset::create(['asset_name' => '椅子', 'status' => 'stock', 'asset_no' => 'JJ100']);

        $res = $this->actingAs($admin)->postJson('/api/scrap-applications', [
            'applicant' => '王五',
            'items' => [[
                'asset_id' => $asset->id, 'asset_no' => 'JJ100', 'device_name' => '椅子',
                'scrap_reason' => 'obsolete',
            ]],
        ]);
        $res->assertOk()->assertJsonPath('code', 0);

        $asset->refresh();
        $this->assertSame('scrapped', $asset->status->value);
        $this->assertSame('obsolete', $asset->scrap_reason->value);
    }

    public function test_scrap_application_crud(): void
    {
        $admin = $this->adminWithMenu();
        $res = $this->actingAs($admin)->postJson('/api/scrap-applications', [
            'applicant' => '张三', 'items' => [['device_name' => '沙发', 'unit_price' => 1000, 'scrap_reason' => 'unsafe']],
        ]);
        $res->assertOk()->assertJsonPath('code', 0);
        $id = $res->json('data.id');

        $show = $this->actingAs($admin)->getJson("/api/scrap-applications/{$id}");
        $show->assertOk()->assertJsonPath('data.items.0.device_name', '沙发');

        $edit = $this->actingAs($admin)->putJson("/api/scrap-applications/{$id}", [
            'applicant' => '李四', 'items' => [['device_name' => '班台', 'unit_price' => 1900, 'scrap_reason' => 'over_age']],
        ]);
        $edit->assertOk()->assertJsonPath('code', 0);
        $this->assertDatabaseHas('scrap_applications', ['id' => $id, 'applicant' => '李四', 'total_count' => 1]);

        $del = $this->actingAs($admin)->deleteJson("/api/scrap-applications/{$id}");
        $del->assertOk()->assertJsonPath('code', 0);
        $this->assertSoftDeleted('scrap_applications', ['id' => $id]);
    }

    public function test_options_and_export(): void
    {
        $admin = $this->adminWithMenu();
        $opt = $this->actingAs($admin)->getJson('/api/assets/options');
        $opt->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('库存', $opt->json('data.statuses.0.label'));
        $this->assertSame('单人铁床', $opt->json('data.furnitureTypes.0.label'));

        Asset::create(['asset_name' => '椅子', 'status' => 'in_use', 'location' => '702', 'manager' => '徐长东']);
        $exp = $this->actingAs($admin)->get('/api/assets/export?status=in_use');
        $exp->assertOk();
        $this->assertStringContainsString('spreadsheetml', $exp->headers->get('Content-Type'));
    }

    public function test_export_without_status_uses_unified_columns(): void
    {
        $admin = $this->adminWithMenu();
        Asset::create(['asset_name' => '椅子', 'status' => 'stock']);
        Asset::create(['asset_name' => '桌子', 'status' => 'in_use', 'location' => '702']);
        Asset::create(['asset_name' => '柜子', 'status' => 'scrapped', 'scrap_reason' => 'over_age']);

        $res = $this->actingAs($admin)->get('/api/assets/export');
        $res->assertOk();
        $tmp = tempnam(sys_get_temp_dir(), 'mat-exp').'.xlsx';
        file_put_contents($tmp, $this->responseBytes($res));
        $ss = IOFactory::load($tmp);
        @unlink($tmp);

        $sheet = $ss->getActiveSheet();
        $this->assertSame('序号', $sheet->getCell('A1')->getValue());
        $this->assertSame('资产编号', $sheet->getCell('B1')->getValue());
        $this->assertSame('报废原因', $sheet->getCell('G1')->getValue());
        $this->assertSame('备注', $sheet->getCell('H1')->getValue());
        $this->assertSame(4, $sheet->getHighestRow());
    }

    public function test_export_with_empty_status_returns_valid_xlsx(): void
    {
        $admin = $this->adminWithMenu();
        Asset::create(['asset_name' => '椅子', 'status' => 'stock']);
        Asset::create(['asset_name' => '桌子', 'status' => 'in_use', 'location' => '702']);
        Asset::create(['asset_name' => '柜子', 'status' => 'scrapped', 'scrap_reason' => 'over_age']);

        // 全部资产视图导出会带 ?status=（空串），被 ConvertEmptyStringsToNull 转成 null，
        // 此前 exportHeaders(string) 直接 TypeError 500，需与不带参数导出行为一致。
        $res = $this->actingAs($admin)->get('/api/assets/export?status=');
        $res->assertOk();
        $this->assertStringContainsString('spreadsheetml', $res->headers->get('Content-Type'));
        $bytes = $this->responseBytes($res);
        $this->assertSame('PK', substr($bytes, 0, 2));
        $tmp = tempnam(sys_get_temp_dir(), 'mat-exp').'.xlsx';
        file_put_contents($tmp, $bytes);
        $ss = IOFactory::load($tmp);
        @unlink($tmp);
        $sheet = $ss->getActiveSheet();
        $this->assertSame('资产编号', $sheet->getCell('B1')->getValue());
        $this->assertSame(4, $sheet->getHighestRow());
    }

    public function test_staff_without_menu_is_forbidden(): void
    {
        $staff = $this->staffUser();
        $this->actingAs($staff)->getJson('/api/assets')->assertStatus(403);
        $this->actingAs($staff)->getJson('/api/scrap-applications')->assertStatus(403);
    }

    /** 造一个 xlsx UploadedFile：第一维为行，每个元素为单元格值数组 */
    private function xlsx(array $rows, string $name = 'import.xlsx'): UploadedFile
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        foreach ($rows as $r => $row) {
            foreach ($row as $c => $v) {
                $sheet->setCellValue(Coordinate::stringFromColumnIndex($c + 1).($r + 1), $v);
            }
        }
        $path = tempnam(sys_get_temp_dir(), 'mat-xlsx').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return new UploadedFile($path, $name, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    /** 取响应（普通 Response 或 StreamedResponse）的原始二进制内容 */
    private function responseBytes($response): string
    {
        $base = $response->baseResponse ?? $response;
        if ($base instanceof StreamedResponse) {
            ob_start();
            $base->sendContent();

            return (string) ob_get_clean();
        }

        return (string) $base->getContent();
    }

    public function test_template_download_headers(): void
    {
        $admin = $this->adminWithMenu();
        $res = $this->actingAs($admin)->get('/api/assets/template');
        $res->assertOk()->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $tmp = tempnam(sys_get_temp_dir(), 'mat-tpl').'.xlsx';
        file_put_contents($tmp, $this->responseBytes($res));
        $ss = IOFactory::load($tmp);
        @unlink($tmp);

        $sheet = $ss->getSheetByName('资产导入');
        $this->assertNotNull($sheet);
        $this->assertSame('资产编号', $sheet->getCell('A1')->getValue());
        $this->assertSame('资产名称', $sheet->getCell('B1')->getValue());
        $this->assertSame('备注', $sheet->getCell('F1')->getValue());
        $this->assertNotNull($ss->getSheetByName('导入说明'));
    }

    public function test_import_creates_stock_assets_and_reports_errors(): void
    {
        $admin = $this->adminWithMenu();
        $file = $this->xlsx([
            ['资产编号', '资产名称', '规格型号', '单价', '购置年限', '备注'],
            ['JJ001', '单人铁床', '2000*900', 800.5, '2018', '完好'],
            ['', '上下铁床', '', '', '2017', ''],
            ['JJ003', '', '', '', '', '缺名称'],
        ]);
        $res = $this->actingAs($admin)->post('/api/assets/import', ['file' => $file]);
        $res->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.imported', 2);
        $this->assertCount(1, $res->json('data.errors'));
        $this->assertDatabaseHas('assets', [
            'asset_no' => 'JJ001', 'asset_name' => '单人铁床', 'status' => 'stock', 'spec_model' => '2000*900',
        ]);
        $this->assertDatabaseHas('assets', ['asset_name' => '上下铁床', 'status' => 'stock', 'asset_no' => null]);
        $this->assertSame(2, Asset::count());

        $this->actingAs($admin)->post('/api/assets/import', [
            'file' => UploadedFile::fake()->create('not-excel.txt', 1, 'text/plain'),
        ])->assertStatus(422)->assertJsonPath('code', 2001);
    }
}
