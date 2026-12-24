<?php

namespace Tests\Feature;

use App\Enums\AccommodationStatus;
use App\Models\Accommodation;
use App\Models\Notice;
use App\Models\NoticeRead;
use App\Models\PersonalMemo;
use App\Models\PersonalSummary;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\Shift;
use App\Models\User;
use App\Models\VisitorRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/**
 * 开放功能的「严格断言」补盲测试：每个接口都真实调用并断言响应/落库/二进制内容，
 * 不使用 assertTrue(true) 之类的占位断言。
 */
class OpenFunctionGapCoverageTest extends TestCase
{
    use RefreshDatabase;

    /** 用 PhpSpreadsheet 造一个真实 xlsx（第一维为行，每个元素为单元格值数组） */
    private function xlsx(array $rows, string $name = 'import.xlsx'): UploadedFile
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        foreach ($rows as $r => $row) {
            foreach ($row as $c => $v) {
                $sheet->setCellValue(Coordinate::stringFromColumnIndex($c + 1).($r + 1), $v);
            }
        }
        $path = tempnam(sys_get_temp_dir(), 'gap-xlsx').'.xlsx';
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

    /** 把下载到的二进制还原为 Spreadsheet，断言单元格内容 */
    private function spreadsheetFromBytes(string $bytes): Spreadsheet
    {
        $tmp = tempnam(sys_get_temp_dir(), 'gap-dl').'.xlsx';
        file_put_contents($tmp, $bytes);

        return IOFactory::load($tmp);
    }

    /** 严格断言一个 xlsx 下载响应：状态、MIME、下载头、真实 ZIP 二进制 */
    private function assertXlsxDownload($response, string $filenameFragment): string
    {
        $response->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $disposition = (string) $response->baseResponse->headers->get('Content-Disposition');
        $this->assertStringContainsString('attachment', $disposition, '必须是下载响应');
        $this->assertStringContainsString($filenameFragment, rawurldecode($disposition), '下载文件名应包含指定片段');

        $bytes = $this->responseBytes($response);
        $this->assertStringStartsWith("PK\x03\x04", $bytes, '响应体必须是真实 xlsx（ZIP）二进制');
        $this->assertGreaterThan(500, strlen($bytes), 'xlsx 内容不应为空壳');

        return $bytes;
    }

    // 1. 人员来访：新增 + 搜索 + 删除
    public function test_visitor_record_store_search_and_delete(): void
    {
        $user = $this->grantMenus(User::factory()->supervisor()->create(), 'visitor');

        $created = $this->actingAs($user)->postJson('/api/visitor-records', [
            'visit_date' => '2026-12-09',
            'visit_time' => '09:00',
            'visitor_name' => '张三',
            'id_card_photo' => 'test_photo_placeholder.jpg',
            'id_number' => '110101199001011234',
            'phone' => '13800000001',
            'purpose' => '业务洽谈',
            'leave_time' => '10:30',
            'remark' => '前台登记',
        ])->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('message', '已新增')
            ->assertJsonPath('data.visitor_name', '张三')
            ->assertJsonPath('data.phone', '13800000001');
        $id = $created->json('data.id');
        $this->assertNotEmpty($id);
        $this->assertDatabaseHas('visitor_records', [
            'id' => $id,
            'visitor_name' => '张三',
            'purpose' => '业务洽谈',
            'created_by' => $user->id,
        ]);

        $this->actingAs($user)->postJson('/api/visitor-records', [
            'visit_date' => '2026-12-08',
            'visit_time' => '10:00',
            'visitor_name' => '李四',
            'id_card_photo' => 'test_photo_placeholder.jpg',
            'id_number' => '110101199202022345',
        ])->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.visitor_name', '李四');

        // 日期 + 姓名组合搜索
        $this->actingAs($user)->getJson('/api/visitor-records?date=2026-12-09&visitor_name=张')
            ->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.list.0.id', $id)
            ->assertJsonPath('data.list.0.visitor_name', '张三');
        // 另一条日期可搜到李四
        $this->actingAs($user)->getJson('/api/visitor-records?date=2026-12-08')
            ->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.list.0.visitor_name', '李四');
        // 不存在的关键词返回空
        $this->actingAs($user)->getJson('/api/visitor-records?visitor_name=查无此人')
            ->assertOk()->assertJsonPath('data.total', 0)->assertJsonPath('data.list', []);

        // 必填校验：缺字段必须 422
        $this->actingAs($user)->postJson('/api/visitor-records', [])
            ->assertStatus(422)->assertJsonPath('code', 2001)
            ->assertJsonStructure(['data' => ['errors' => ['visit_date', 'visit_time', 'visitor_name', 'id_number']]]);
        // 证件号码必填：其它字段齐全但缺证件号码，仍须 422
        $this->actingAs($user)->postJson('/api/visitor-records', [
            'visit_date' => '2026-12-10', 'visit_time' => '11:00', 'visitor_name' => '王五',
        ])->assertStatus(422)->assertJsonPath('code', 2001)
            ->assertJsonStructure(['data' => ['errors' => ['id_number']]]);

        // 删除后软删，且搜索不再出现
        $this->actingAs($user)->deleteJson("/api/visitor-records/{$id}")
            ->assertOk()->assertJsonPath('code', 0)->assertJsonPath('message', '已删除');
        $this->assertSoftDeleted('visitor_records', ['id' => $id]);
        $this->actingAs($user)->getJson('/api/visitor-records?visitor_name=张三')
            ->assertOk()->assertJsonPath('data.total', 0);

        $this->assertSame(2, VisitorRecord::withTrashed()->count());
    }

    // 2. 工作日志下拉选项
    public function test_work_record_options_lists_all_types_and_requires_menu(): void
    {
        $user = $this->grantMenus(User::factory()->create(), 'work-record');

        $res = $this->actingAs($user)->getJson('/api/work-records/options')
            ->assertOk()->assertJsonPath('code', 0)->assertJsonCount(6, 'data.types');
        $this->assertSame([
            ['value' => 'inspection', 'label' => '上级视察'],
            ['value' => 'emergency', 'label' => '应急处置'],
            ['value' => 'facility', 'label' => '设施保障'],
            ['value' => 'public_health', 'label' => '公共卫生'],
            ['value' => 'lost_found', 'label' => '失物招领'],
            ['value' => 'other', 'label' => '其他'],
        ], $res->json('data.types'));

        // 无菜单权限不可访问
        $this->actingAs($this->staffUser())->getJson('/api/work-records/options')->assertStatus(403);
    }

    // 3. 房源模板 / 导出：真实二进制 + 下载响应 + 单元格内容
    public function test_room_template_and_export_are_real_xlsx_downloads(): void
    {
        $admin = $this->adminUser();

        // 模板
        $tplBytes = $this->assertXlsxDownload(
            $this->actingAs($admin)->get('/api/rooms/template'),
            '房源导入模板'
        );
        $tplSheet = $this->spreadsheetFromBytes($tplBytes)->getSheet(0);
        $this->assertSame('房源导入', $tplSheet->getTitle());
        $this->assertSame('房间号', $tplSheet->getCell('A1')->getValue());
        $this->assertSame('是否加长床位', $tplSheet->getCell('H1')->getValue());
        $this->assertSame('修改时间', $tplSheet->getCell('J1')->getValue());

        // 造一条房间后导出
        Room::create([
            'room_code' => 'T301', 'room_no' => 'T301', 'type' => 'dorm', 'beds' => 4,
            'floor' => 3, 'gender' => '男', 'dorm_type' => '学生宿舍',
            'lodging_standard' => 1200, 'area' => 20, 'extended_bed' => true,
            'updated_by_name' => $admin->username,
        ]);
        $expBytes = $this->assertXlsxDownload(
            $this->actingAs($admin)->get('/api/rooms/export?room_no=T301'),
            '房源信息导出'
        );
        $sheet = $this->spreadsheetFromBytes($expBytes)->getActiveSheet();
        $this->assertSame('序号', $sheet->getCell('A1')->getValue());
        $this->assertSame('房间号', $sheet->getCell('B1')->getValue());
        $this->assertSame(1, (int) $sheet->getCell('A2')->getValue());
        $this->assertSame('T301', (string) $sheet->getCell('B2')->getValue());
        $this->assertSame(4, (int) $sheet->getCell('D2')->getValue());
        $this->assertSame('是', $sheet->getCell('I2')->getValue());

        // 筛选不匹配的房间时只有表头
        $emptyBytes = $this->responseBytes($this->actingAs($admin)->get('/api/rooms/export?room_no=不存在'));
        $emptySheet = $this->spreadsheetFromBytes($emptyBytes)->getActiveSheet();
        $this->assertSame('序号', $emptySheet->getCell('A1')->getValue());
        $this->assertNull($emptySheet->getCell('A2')->getValue());
    }

    // 4. 房源导入：严格断言导入/跳过计数与落库字段
    public function test_room_import_strictly_counts_created_and_skipped(): void
    {
        $admin = $this->adminUser();
        $rows = [
            ['房间号', '房间性别', '床位数', '住宿标准', '宿舍类型名称', '楼层', '房间面积(平米)', '是否加长床位', '修改人', '修改时间'],
            ['701', '男', 4, 1200, '学生宿舍', 7, 20, '否', '', ''],
            ['702', '女', 6, 1500, '留学生2人间', 7, 25, '是', '', ''],
            ['701', '男', 4, 1200, '学生宿舍', 7, 20, '否', '', ''], // 同层同号 → 跳过
        ];

        $res = $this->actingAs($admin)->post('/api/rooms/import', ['file' => $this->xlsx($rows)])
            ->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.imported', 2)
            ->assertJsonPath('data.skipped', 1)
            ->assertJsonPath('data.errors', []);
        $this->assertSame('已导入 2 条，跳过重复 1 条', $res->json('message'));

        $this->assertDatabaseHas('rooms', [
            'room_no' => '701', 'beds' => 4, 'floor' => 7,
            'extended_bed' => 0, 'updated_by_name' => $admin->username,
        ]);
        $this->assertDatabaseHas('rooms', [
            'room_no' => '702', 'beds' => 6, 'floor' => 7, 'extended_bed' => 1,
        ]);
        $this->assertSame(2, Room::whereIn('room_no', ['701', '702'])->count(), '重复行不应落库');

        // 非 xlsx 文件必须 422
        $this->actingAs($admin)->post('/api/rooms/import', [
            'file' => UploadedFile::fake()->create('not-excel.txt', 1, 'text/plain'),
        ])->assertStatus(422)->assertJsonPath('code', 2001)
            ->assertJsonStructure(['data' => ['errors' => ['file']]]);
    }

    // 5. 住宿：导出 / 模板 / 房间在住详情 / 历史 / 删除
    public function test_accommodation_export_template_detail_history_and_delete(): void
    {
        $admin = $this->adminUser();
        $room = Room::create([
            'room_code' => 'R501', 'room_no' => '501', 'type' => 'dorm', 'beds' => 4,
            'floor' => 5, 'gender' => '男', 'dorm_type' => '学生宿舍',
        ]);
        $living = Accommodation::create([
            'room_id' => $room->id, 'student_no' => 'S501', 'name' => '在住张三',
            'gender' => 'male', 'biz_type' => 'checkin', 'status' => AccommodationStatus::LIVING,
            'check_in_at' => '2026-09-01', 'bed_no' => 1,
        ]);
        Accommodation::create([
            'room_id' => $room->id, 'student_no' => 'S502', 'name' => '离住李四',
            'gender' => 'female', 'biz_type' => 'checkout', 'status' => AccommodationStatus::MOVED_OUT,
            'check_in_at' => '2026-01-01', 'check_out_at' => '2026-08-01', 'bed_no' => 2,
        ]);

        // 导出：真实二进制 + 只含非搬离人员
        $bytes = $this->assertXlsxDownload(
            $this->actingAs($admin)->get('/api/accommodations/export?room_no=501'),
            '住宿办理导出'
        );
        $sheet = $this->spreadsheetFromBytes($bytes)->getActiveSheet();
        $this->assertSame('序号', $sheet->getCell('A1')->getValue());
        $this->assertSame('业务类型', $sheet->getCell('B1')->getValue());
        $this->assertSame('姓名', $sheet->getCell('D1')->getValue());
        $this->assertSame(1, (int) $sheet->getCell('A2')->getValue());
        $this->assertSame('在住张三', $sheet->getCell('D2')->getValue());
        $this->assertSame('501', (string) $sheet->getCell('H2')->getValue());
        $this->assertNull($sheet->getCell('D3')->getValue(), 'moved_out 历史不应进导出');

        // 模板：34 列表头
        $tplBytes = $this->assertXlsxDownload(
            $this->actingAs($admin)->get('/api/accommodations/template'),
            '住宿导入模板'
        );
        $tplSheet = $this->spreadsheetFromBytes($tplBytes)->getSheet(0);
        $this->assertSame('住宿导入', $tplSheet->getTitle());
        $this->assertSame('学号', $tplSheet->getCell('A1')->getValue());
        $this->assertSame('手续办理是否完成', $tplSheet->getCell('AH1')->getValue());

        // 房间在住详情
        $this->actingAs($admin)->getJson("/api/accommodations/rooms/{$room->id}/detail")
            ->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.room.room_no', '501')
            ->assertJsonPath('data.room.living_count', 1)
            ->assertJsonCount(1, 'data.list')
            ->assertJsonPath('data.list.0.name', '在住张三')
            ->assertJsonPath('data.list.0.student_no', 'S501');

        // 房间历史（moved_out）
        $this->actingAs($admin)->getJson("/api/accommodations/rooms/{$room->id}/history")
            ->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.room.room_no', '501')
            ->assertJsonCount(1, 'data.list')
            ->assertJsonPath('data.list.0.name', '离住李四')
            ->assertJsonPath('data.list.0.student_no', 'S502');

        // 删除在住记录：软删，且详情中不再出现在住列表
        $this->actingAs($admin)->deleteJson("/api/accommodations/{$living->id}")
            ->assertOk()->assertJsonPath('code', 0)->assertJsonPath('message', '已删除');
        $this->assertSoftDeleted('accommodations', ['id' => $living->id]);
        $this->actingAs($admin)->getJson("/api/accommodations/rooms/{$room->id}/detail")
            ->assertOk()->assertJsonPath('data.room.living_count', 0)->assertJsonCount(0, 'data.list');
    }

    // 6. 排班：模板下载 + Excel 导入（新建/覆盖/错误行）
    public function test_schedule_template_and_import_strictly_reported(): void
    {
        $admin = $this->adminUser();
        $staff = User::factory()->create(['username' => '排班员工甲']);
        $dayShift = Shift::factory()->create(['name' => '白班']);

        // 模板
        $tplBytes = $this->assertXlsxDownload(
            $this->actingAs($admin)->get('/api/schedules/template'),
            '排班导入模板'
        );
        $ss = $this->spreadsheetFromBytes($tplBytes);
        $this->assertTrue($ss->sheetNameExists('排班导入'));
        $this->assertTrue($ss->sheetNameExists('导入说明'));
        $importSheet = $ss->getSheetByName('排班导入');
        $this->assertSame('人员名称', $importSheet->getCell('A1')->getValue());
        $this->assertSame('日期', $importSheet->getCell('B1')->getValue());
        $this->assertSame('班次名称', $importSheet->getCell('C1')->getValue());

        // 导入：2 成功 + 2 错误
        $rows = [
            ['人员名称', '日期', '班次名称'],
            ['排班员工甲', '2026-09-01', '白班'],
            ['排班员工甲', '2026-09-02', '白班'],
            ['不存在的人', '2026-09-03', '白班'],
            ['排班员工甲', '2026-09-04', '不存在的班次'],
        ];
        $res = $this->actingAs($admin)->post('/api/schedules/import', ['file' => $this->xlsx($rows)])
            ->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.created', 2)
            ->assertJsonPath('data.updated', 0)
            ->assertJsonPath('data.failed', 2)
            ->assertJsonCount(2, 'data.errors');
        $this->assertStringContainsString('人员「不存在的人」不存在', $res->json('data.errors.0'));
        $this->assertStringContainsString('班次「不存在的班次」不存在', $res->json('data.errors.1'));

        $created = Schedule::where('user_id', $staff->id)->whereDate('date', '2026-09-01')->firstOrFail();
        $this->assertSame($dayShift->id, $created->shift_id);
        $this->assertSame('normal', $created->status->value);
        $this->assertSame(2, Schedule::where('user_id', $staff->id)->count());

        // 再次导入同人同日：必须覆盖原班次，不得新增重复排班（兼容 SQLite datetime 存储）。
        $nightShift = Shift::factory()->create(['name' => '晚班']);
        $re = $this->actingAs($admin)->post('/api/schedules/import', ['file' => $this->xlsx([
            ['人员名称', '日期', '班次名称'],
            ['排班员工甲', '2026-09-01', '晚班'],
        ])])->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.created', 0)
            ->assertJsonPath('data.updated', 1);
        $this->assertSame(2, Schedule::where('user_id', $staff->id)->count(), '覆盖后不得新增重复排班');
        $latest = Schedule::where('user_id', $staff->id)->whereDate('date', '2026-09-01')->firstOrFail();
        $this->assertSame($nightShift->id, $latest->shift_id);

        // 非 xlsx 文件必须 422
        $this->actingAs($admin)->post('/api/schedules/import', [
            'file' => UploadedFile::fake()->create('bad.txt', 1, 'text/plain'),
        ])->assertStatus(422)->assertJsonPath('code', 2001)
            ->assertJsonStructure(['data' => ['errors' => ['file']]]);

        // 工作人员只读：即便有排班菜单也不能导入
        $plainStaff = $this->grantMenus(User::factory()->create(), 'schedule');
        $this->actingAs($plainStaff)->post('/api/schedules/import', ['file' => $this->xlsx($rows)])
            ->assertOk()->assertJsonPath('code', 1002);
    }

    // 7. 个人中心：备忘新增 + 总结列表（本人隔离）
    public function test_memo_store_and_summary_list_are_private(): void
    {
        $me = $this->staffUser();
        $other = $this->staffUser();

        $res = $this->actingAs($me)->postJson('/api/me/memos', [
            'title' => '待办提醒', 'content' => '记得交表', 'is_pinned' => true,
        ])->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.title', '待办提醒')
            ->assertJsonPath('data.is_pinned', true)
            ->assertJsonPath('data.user_id', $me->id);
        $memoId = $res->json('data.id');
        $this->assertNotEmpty($memoId);
        $this->assertDatabaseHas('personal_memos', [
            'id' => $memoId, 'user_id' => $me->id, 'title' => '待办提醒', 'is_pinned' => 1,
        ]);

        PersonalMemo::create(['user_id' => $me->id, 'title' => '普通备忘', 'content' => '内容']);
        PersonalMemo::create(['user_id' => $other->id, 'title' => '别人的备忘', 'content' => '秘密']);
        $list = $this->actingAs($me)->getJson('/api/me/memos')->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.list.0.title', '待办提醒')
            ->assertJsonCount(2, 'data.list');
        $this->assertFalse(collect($list->json('data.list'))->contains('title', '别人的备忘'));

        $summary = PersonalSummary::create([
            'user_id' => $me->id, 'title' => '个人月报', 'period_type' => 'month',
            'period_start' => '2026-12-01', 'period_end' => '2026-12-31',
        ]);
        PersonalSummary::create([
            'user_id' => $other->id, 'title' => '别人的总结', 'period_type' => 'custom',
            'period_start' => '2026-12-01', 'period_end' => '2026-12-02',
        ]);
        $this->actingAs($me)->getJson('/api/me/summaries')->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.list.0.id', $summary->id)
            ->assertJsonPath('data.list.0.title', '个人月报')
            ->assertJsonPath('data.list.0.period_type', 'month');

        $this->actingAs($me)->postJson('/api/me/memos', ['title' => '', 'content' => ''])
            ->assertStatus(422)->assertJsonPath('code', 2001)
            ->assertJsonStructure(['data' => ['errors' => ['title', 'content']]]);
    }

    // 8. 公告：单条已读 / 全部已读 / 编辑 / 撤回 / 删除
    public function test_notice_read_read_all_update_withdraw_and_delete(): void
    {
        $manager = $this->grantMenus(User::factory()->create(), 'notice');
        $reader = $this->grantMenus(User::factory()->create(), 'notice');

        $n1 = $this->actingAs($manager)->postJson('/api/notices', [
            'title' => '公告一', 'content' => '内容一',
        ])->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.status', 'draft')->json('data.id');
        $n2 = $this->actingAs($manager)->postJson('/api/notices', [
            'title' => '公告二', 'content' => '内容二', 'is_pinned' => true,
        ])->assertOk()->assertJsonPath('code', 0)->json('data.id');
        $this->actingAs($manager)->postJson("/api/notices/{$n1}/publish")->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($manager)->postJson("/api/notices/{$n2}/publish")->assertOk()->assertJsonPath('code', 0);
        $this->assertSame(0, NoticeRead::where('user_id', $reader->id)->count());

        // 单条已读
        $this->actingAs($reader)->postJson("/api/notices/{$n1}/read")
            ->assertOk()->assertJsonPath('code', 0)->assertJsonPath('message', '已标记为已读');
        $this->assertDatabaseHas('notice_reads', ['notice_id' => $n1, 'user_id' => $reader->id]);
        $this->assertSame(1, NoticeRead::where('user_id', $reader->id)->count());
        $this->actingAs($reader)->getJson('/api/notices?is_read=true')
            ->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.list.0.id', $n1);
        $this->actingAs($reader)->getJson('/api/notices?is_read=false')
            ->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.list.0.id', $n2);

        // 全部已读：只新增 1 条（n2）
        $this->actingAs($reader)->postJson('/api/notices/read-all')
            ->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('message', '已全部标记为已读');
        $this->assertSame(2, NoticeRead::where('user_id', $reader->id)->count());
        $this->actingAs($reader)->getJson('/api/notices?is_read=true')
            ->assertOk()->assertJsonPath('data.total', 2);

        // 编辑
        $this->actingAs($manager)->putJson("/api/notices/{$n1}", [
            'title' => '公告一改', 'content' => '新内容', 'is_pinned' => true,
        ])->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.title', '公告一改')
            ->assertJsonPath('data.is_pinned', true);
        $this->assertDatabaseHas('notices', ['id' => $n1, 'title' => '公告一改', 'is_pinned' => 1]);

        // 撤回：保留 published_at；管理者列表仍可见（标为未发布状态），按发布状态筛选只剩 n2
        $this->actingAs($manager)->postJson("/api/notices/{$n1}/withdraw")
            ->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.status', 'withdrawn')
            ->assertJsonPath('message', '已撤回');
        $this->assertDatabaseHas('notices', ['id' => $n1, 'status' => 'withdrawn']);
        $this->assertNotNull(Notice::find($n1)->published_at);
        $this->actingAs($manager)->getJson('/api/notices')
            ->assertOk()->assertJsonPath('data.total', 2);
        $this->actingAs($manager)->getJson('/api/notices?status=published')
            ->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.list.0.id', $n2);
        $this->actingAs($manager)->getJson('/api/notices?status=unpublished')
            ->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.list.0.id', $n1);
        $this->actingAs($manager)->postJson("/api/notices/{$n1}/withdraw")
            ->assertOk()->assertJsonPath('code', 3001)->assertJsonPath('message', '公告未发布，无法撤回');

        // 删除：连已读回执一起清除
        $this->actingAs($manager)->deleteJson("/api/notices/{$n1}")
            ->assertOk()->assertJsonPath('code', 0)->assertJsonPath('message', '已删除');
        $this->assertDatabaseMissing('notices', ['id' => $n1]);
        $this->assertDatabaseMissing('notice_reads', ['notice_id' => $n1]);
        $this->assertSame(1, Notice::count());
    }

    public function test_resource_patch_aliases_are_callable(): void
    {
        $admin = $this->adminUser();
        $shift = Shift::factory()->create(['name' => '补丁班次']);
        $this->actingAs($admin)->patchJson("/api/shifts/{$shift->id}", [
            'name' => '补丁班次改', 'check_in_time' => '08:00:00', 'check_out_time' => '17:00:00',
        ])->assertOk()->assertJsonPath('data.name', '补丁班次改');

        $staff = User::factory()->create(['username' => '补丁用户', 'employee_no' => 'PATCH001']);
        $this->actingAs($admin)->patchJson("/api/users/{$staff->id}", [
            'username' => '补丁用户改', 'employee_no' => 'PATCH001', 'identity' => 'staff', 'menu_keys' => ['dashboard'],
        ])->assertOk()->assertJsonPath('data.username', '补丁用户改');
    }

    // 9. 请假：图片上传 + 图片读取
    public function test_leave_upload_and_image_roundtrip(): void
    {
        Storage::fake('local');
        $user = $this->grantMenus(User::factory()->create(), 'leave');

        $res = $this->actingAs($user)->postJson('/api/leaves/upload', [
            'file' => UploadedFile::fake()->image('leave-proof.png', 10, 10),
        ])->assertOk()->assertJsonPath('code', 0)->assertJsonPath('message', '上传成功');
        $name = $res->json('data.name');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_\-]{10,80}\.(jpg|jpeg|png)$/', $name);
        $this->assertSame('/api/leaves/image?name='.$name, $res->json('data.url'));
        Storage::disk('local')->assertExists('leave/'.$name);
        $this->assertStringStartsWith("\x89PNG", (string) Storage::disk('local')->get('leave/'.$name));

        $imgRes = $this->actingAs($user)->get('/api/leaves/image?name='.$name)
            ->assertOk()->assertHeader('content-type', 'image/png');
        $this->assertStringContainsString(
            'max-age=86400',
            (string) $imgRes->baseResponse->headers->get('Cache-Control'),
            '图片响应应带缓存头'
        );

        // 非法文件名 / 不存在文件都要 404
        $this->actingAs($user)->get('/api/leaves/image?name=../bad.png')->assertNotFound();
        $this->actingAs($user)->get('/api/leaves/image?name=nonexistentimage123.png')->assertNotFound();

        // 非图片必须 422；无菜单权限必须 403
        $this->actingAs($user)->postJson('/api/leaves/upload', [
            'file' => UploadedFile::fake()->create('bad.txt', 1, 'text/plain'),
        ])->assertStatus(422)->assertJsonPath('code', 2001)
            ->assertJsonStructure(['data' => ['errors' => ['file']]]);
        $this->actingAs($this->staffUser())->postJson('/api/leaves/upload', [
            'file' => UploadedFile::fake()->image('x.png', 2, 2),
        ])->assertStatus(403);
    }
}
