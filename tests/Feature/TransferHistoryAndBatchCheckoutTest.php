<?php

namespace Tests\Feature;

use App\Models\Accommodation;
use App\Models\AccommodationFlow;
use App\Models\AccommodationRequest;
use App\Models\Room;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/**
 * 房源管理：调宿历史（住宿流水 transfer 只读） + 批量退宿（导入学号建预退宿申请单）。
 */
class TransferHistoryAndBatchCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private function room(string $no, int $beds = 4): Room
    {
        return Room::create([
            'room_code' => $no, 'room_no' => $no, 'type' => 'dorm', 'beds' => $beds,
            'floor' => 3, 'gender' => '男', 'dorm_type' => '学生宿舍',
        ]);
    }

    private function living(Room $room, string $studentNo, string $name): Accommodation
    {
        return Accommodation::create([
            'room_id' => $room->id, 'student_no' => $studentNo, 'name' => $name,
            'gender' => 'male', 'biz_type' => 'checkin', 'status' => 'living',
            'is_procedure_done' => true, 'check_in_at' => '2026-09-01', 'bed_no' => 1,
        ]);
    }

    private function xlsx(array $rows): UploadedFile
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        foreach ($rows as $r => $row) {
            foreach ($row as $c => $v) {
                $sheet->setCellValue(Coordinate::stringFromColumnIndex($c + 1).($r + 1), $v);
            }
        }
        $path = tempnam(sys_get_temp_dir(), 'xlsx').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return new UploadedFile($path, 'import.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    public function test_transfer_history_lists_only_transfer_flows_with_filter_and_export(): void
    {
        $admin = $this->adminUser();
        $room = $this->room('301');
        $a = $this->living($room, 'S1', '张三');

        foreach ([
            ['action' => 'checkin', 'room_no' => '301', 'from_room_no' => null, 'operator' => '系统管理员'],
            ['action' => 'transfer', 'room_no' => '302', 'from_room_no' => '301', 'operator' => '许婷婷'],
            ['action' => 'checkout', 'room_no' => '302', 'from_room_no' => null, 'operator' => '系统管理员'],
        ] as $item) {
            AccommodationFlow::create([
                'accommodation_id' => $a->id, 'student_no' => 'S1', 'name' => '张三',
                'action' => $item['action'], 'action_label' => '测试',
                'room_id' => $room->id, 'room_no' => $item['room_no'],
                'from_room_no' => $item['from_room_no'], 'action_at' => '2026-12-10 00:00:00',
                'operator' => $item['operator'],
            ]);
        }

        $res = $this->actingAs($admin)->get('/api/accommodation-flows/transfers');
        $res->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.list.0.from_room_no', '301')
            ->assertJsonPath('data.list.0.room_no', '302')
            ->assertJsonPath('data.list.0.action_at', '2026-12-10')
            ->assertJsonPath('data.list.0.operator', '许婷婷');

        $this->actingAs($admin)->get('/api/accommodation-flows/transfers?keyword=许婷婷')
            ->assertOk()->assertJsonPath('data.total', 1);
        $this->actingAs($admin)->get('/api/accommodation-flows/transfers?room_no=302')
            ->assertOk()->assertJsonPath('data.total', 1);
        $this->actingAs($admin)->get('/api/accommodation-flows/transfers?keyword=不存在')
            ->assertOk()->assertJsonPath('data.total', 0);

        $export = $this->actingAs($admin)->get('/api/accommodation-flows/transfers/export');
        $export->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringContainsString('调宿历史', urldecode($export->headers->get('Content-Disposition')));

        // 无「房源管理」权限不可访问
        $this->actingAs($this->staffUser())->get('/api/accommodation-flows/transfers')->assertStatus(403);
    }

    public function test_batch_checkout_template_has_only_student_no_column(): void
    {
        $admin = $this->adminUser();
        $res = $this->actingAs($admin)->get('/api/accommodation-requests/checkout-template');
        $res->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'tpl').'.xlsx';
        ob_start();
        $res->sendContent();
        file_put_contents($path, ob_get_clean());
        $spreadsheet = IOFactory::load($path);
        $sheet = $spreadsheet->getSheet(0);
        $this->assertSame('学号', $sheet->getCell('A1')->getValue());
        $this->assertSame('批量退宿导入', $sheet->getTitle());
        $this->assertSame(2, $spreadsheet->getSheetCount());
        @unlink($path);
    }

    public function test_batch_checkout_import_creates_checkout_requests_dedupes_and_can_process(): void
    {
        $admin = $this->adminUser();
        $room = $this->room('301');
        $a1 = $this->living($room, '112025010001', '长号学生');
        $a2 = $this->living($room, 'S2', '李四');

        $rows = [
            ['学号'],
            [112025010001],                 // 数值型长学号，须还原完整字符串
            ['S2'],
            ['NOT_EXIST'],                  // 不在住 → 跳过但继续导入后续行
        ];
        $res = $this->actingAs($admin)->post('/api/accommodation-requests/import-checkout', ['file' => $this->xlsx($rows)]);
        $res->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.imported', 2)
            ->assertJsonPath('data.skipped', 1);
        $this->assertStringContainsString('未找到该学生的在住记录', implode(' ', $res->json('data.errors')));

        $this->assertDatabaseHas('accommodation_requests', [
            'type' => 'checkout', 'student_no' => '112025010001', 'name' => '长号学生',
            'accommodation_id' => $a1->id, 'from_room_no' => '301', 'room_no' => '301', 'status' => 'pending',
        ]);
        $this->assertDatabaseHas('accommodation_requests', [
            'type' => 'checkout', 'student_no' => 'S2', 'name' => '李四',
            'accommodation_id' => $a2->id, 'status' => 'pending',
        ]);

        // 重复导入按 pending 预退宿申请单判重跳过
        $again = $this->actingAs($admin)->post('/api/accommodation-requests/import-checkout', [
            'file' => $this->xlsx([['学号'], ['112025010001'], ['S2']]),
        ]);
        $again->assertOk()->assertJsonPath('data.imported', 0)->assertJsonPath('data.skipped', 2);

        // 与点击退宿同一办理链路：办理申请单走真退宿（流水 + 工作量 + 办结标记）
        $req = AccommodationRequest::where('student_no', '112025010001')->where('type', 'checkout')->firstOrFail();
        $this->actingAs($admin)->postJson("/api/accommodation-requests/{$req->id}/process", [
            'biz_type' => 'checkout', 'check_out_at' => '2026-12-25',
        ])->assertOk()->assertJsonPath('code', 0);

        $this->assertDatabaseHas('accommodation_requests', ['id' => $req->id, 'status' => 'processed']);
        $this->assertSame('2026-12-25', $a1->fresh()->check_out_at?->toDateString());
        $this->assertNotNull($a1->fresh()->checkout_finalized_at);
        $this->assertDatabaseHas('accommodation_flows', [
            'accommodation_id' => $a1->id, 'action' => 'checkout', 'student_no' => '112025010001',
        ]);
    }

    public function test_preview_checkout_matches_without_writing_and_confirm_imports(): void
    {
        $admin = $this->adminUser();
        $room = $this->room('301');
        $a1 = $this->living($room, 'S10', '王五');

        $file = $this->xlsx([['学号'], ['S10'], ['MISSING']]);
        $preview = $this->actingAs($admin)->post('/api/accommodation-requests/import-checkout/preview', ['file' => $file]);
        $preview->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.matched', 1)
            ->assertJsonPath('data.skipped', 1)
            ->assertJsonPath('data.rows.0.student_no', 'S10')
            ->assertJsonPath('data.rows.0.name', '王五')
            ->assertJsonPath('data.rows.0.room_no', '301')
            ->assertJsonPath('data.rows.0.status', 'matched')
            ->assertJsonPath('data.rows.1.status', 'skipped');

        // 预览只匹配不写库
        $this->assertDatabaseCount('accommodation_requests', 0);

        $confirm = $this->actingAs($admin)->post('/api/accommodation-requests/import-checkout', ['file' => $file]);
        $confirm->assertOk()->assertJsonPath('data.imported', 1)->assertJsonPath('data.skipped', 1);
        $this->assertDatabaseHas('accommodation_requests', [
            'type' => 'checkout', 'student_no' => 'S10', 'accommodation_id' => $a1->id, 'status' => 'pending',
        ]);
    }

    public function test_malformed_file_returns_error(): void
    {
        $admin = $this->adminUser();
        $res = $this->actingAs($admin)->post('/api/accommodation-requests/import-checkout', [
            'file' => $this->xlsx([['错误表头'], ['S1']]),
        ]);
        $res->assertOk()->assertJsonPath('code', 5002);
    }
}
