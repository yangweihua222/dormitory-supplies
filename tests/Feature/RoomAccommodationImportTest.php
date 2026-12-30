<?php

namespace Tests\Feature;

use App\Models\Accommodation;
use App\Models\Room;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/**
 * 房源/住宿导入导出 + 住宿按人列表 + 单人详情 + 调宿/退宿。
 */
class RoomAccommodationImportTest extends TestCase
{
    use RefreshDatabase;

    private function room(string $no, int $beds = 4): Room
    {
        return Room::create([
            'room_code' => $no, 'room_no' => $no, 'type' => 'dorm', 'beds' => $beds,
            'floor' => 3, 'gender' => '男', 'dorm_type' => '学生宿舍',
        ]);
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
        $path = tempnam(sys_get_temp_dir(), 'xlsx').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return new UploadedFile($path, $name, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    public function test_room_import_creates_rooms_and_skips_duplicates(): void
    {
        $admin = $this->adminUser();
        $rows = [
            ['房间号', '房间性别', '床位数', '住宿标准', '宿舍类型名称', '楼层', '房间面积(平米)', '是否加长床位', '修改人', '修改时间'],
            ['501', '男', 4, 1200, '学生宿舍', 5, 20, '否', '张杨', '2026-08-12 13:10:05'],
            ['502', '女', 6, 7500, '留学生2人间', 5, 30, '是', '刘天骄', ''],
            ['501', '男', 4, 1200, '学生宿舍', 5, 20, '否', '张杨', ''], // 重复
        ];

        $res = $this->actingAs($admin)->post('/api/rooms/import', ['file' => $this->xlsx($rows)]);
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertSame(2, $res->json('data.imported'));
        $this->assertSame(1, $res->json('data.skipped'));
        $this->assertDatabaseHas('rooms', ['room_no' => '501', 'beds' => 4, 'extended_bed' => 0, 'updated_by_name' => $admin->username]);
        $this->assertDatabaseHas('rooms', ['room_no' => '502', 'beds' => 6, 'extended_bed' => 1]);
    }

    public function test_room_import_skips_soft_deleted_and_allows_other_floor(): void
    {
        $admin = $this->adminUser();
        // 同层同号 601 已软删除 → 应可重新导入
        $deleted = Room::create(['room_code' => '601', 'room_no' => '601', 'type' => 'dorm', 'beds' => 4, 'floor' => 6]);
        $deleted->delete();
        // 同层同号 602 在住 → 跳过
        Room::create(['room_code' => '602', 'room_no' => '602', 'type' => 'dorm', 'beds' => 4, 'floor' => 6]);

        $rows = [
            ['房间号', '房间性别', '床位数', '住宿标准', '宿舍类型名称', '楼层', '房间面积(平米)', '是否加长床位', '修改人', '修改时间'],
            ['601', '男', 4, 1200, '学生宿舍', 6, 20, '否', '', ''], // 软删后重建 → 导入
            ['602', '男', 4, 1200, '学生宿舍', 6, 20, '否', '', ''], // 同层重复 → 跳过
            ['602', '男', 4, 1200, '学生宿舍', 7, 20, '否', '', ''], // 不同层同号 → 导入
        ];
        $res = $this->actingAs($admin)->post('/api/rooms/import', ['file' => $this->xlsx($rows)]);
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertSame(2, $res->json('data.imported'));
        $this->assertSame(1, $res->json('data.skipped'));
        $this->assertDatabaseHas('rooms', ['room_no' => '601', 'floor' => 6, 'deleted_at' => null]);
        $this->assertDatabaseHas('rooms', ['room_no' => '602', 'floor' => 7]);
    }

    public function test_accommodation_import_defaults_procedure_done_false_and_maps_fields(): void
    {
        $admin = $this->adminUser();
        $room = $this->room('302');
        // 原始底稿：第1行枚举说明、第2行表头、第3行起数据
        $rows = [
            ['学号', '姓名', '性别', ...array_fill(0, 23, '')], // 枚举说明行（首列为"学号"会被当表头！改为说明文字）
        ];
        $rows[0] = ['说明', '本科、硕士、博士', ...array_fill(0, 23, '')];
        $rows[1] = ['学号', '姓名', '性别', '学生类别', '学生状态', '年级', '离校年度', '国籍', '护照号',
            '联系方式', '学院', '专业', '学制', '班级', '楼层', '房间编码', '房间号', '床位号',
            '入/退时间', '住宿状态', '床位标准', '经费来源', '房间类型', '操作人', '录入日期', '备注'];
        $rows[2] = ['112026040030', '朱慈航', '男', '博士', '', '2026', '2029', '', '', '',
            '基础医学院', '生物化学与分子生物学', '', '', '3', 'bhil0302', '302', '1',
            '2026-08-12 13:10:05', '正常', '1200', '', '', '刘天骄', '2026-08-12 13:10:05', '硕转博'];

        $res = $this->actingAs($admin)->post('/api/accommodations/import', ['file' => $this->xlsx($rows)]);
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertSame(1, $res->json('data.imported'));
        $this->assertDatabaseHas('accommodations', [
            'room_id' => $room->id,
            'student_no' => '112026040030',
            'name' => '朱慈航',
            'gender' => 'male',
            'bed_no' => 1,
            'student_category' => '博士',
            'college' => '基础医学院',
            'major' => '生物化学与分子生物学',
            'leave_year' => 2029,
            'is_procedure_done' => 0,
            'created_by_name' => $admin->username, // 操作人=导入人，忽略 Excel 的「刘天骄」
        ]);
        // 老 26 列底稿不含新增可选列 → 新字段留空
        $old = Accommodation::where('student_no', '112026040030')->first();
        $this->assertNull($old->mattress);
        $this->assertNull($old->foreigner_registration);
        $this->assertNull($old->access_control);
        $this->assertNull($old->agreement_status);
    }

    public function test_accommodation_import_maps_new_optional_columns(): void
    {
        $admin = $this->adminUser();
        $room = $this->room('701');
        // 新版 34 列底稿：末尾 8 列可选字段
        $rows = [
            ['学号', '姓名', '性别', '学生类别', '学生状态', '年级', '离校年度', '国籍', '护照号',
                '联系方式', '学院', '专业', '学制', '班级', '楼层', '房间编码', '房间号', '床位号',
                '入/退时间', '住宿状态', '床位标准', '经费来源', '房间类型', '操作人', '录入日期', '备注',
                '外国人住宿登记', '床垫', '床品', '门禁系统', '安全员责任书', '家具确认单', '住宿协议', '手续办理是否完成'],
            ['112027040001', '测试导入', '女', '', '', '', '', '', '',
                '', '', '', '', '', '', '', '701', '2',
                '', '正常', '', '', '', '', '', '',
                '已登记', '已发', '已购', '已授权', '已签', '未签', '已签', '是'],
        ];

        $res = $this->actingAs($admin)->post('/api/accommodations/import', ['file' => $this->xlsx($rows)]);
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertSame(1, $res->json('data.imported'));
        $this->assertDatabaseHas('accommodations', [
            'student_no' => '112027040001',
            'foreigner_registration' => 'registered',
            'mattress' => 'issued',
            'bedding' => 'purchased',
            'access_control' => 'authorized',
            'safety_duty_status' => 'signed',
            'furniture_confirm' => 'unsigned',
            'agreement_status' => 'signed',
            // 学生导入=预安排入住：导入阶段强制待入住，手续办理是否完成/入退时间在办理入住时才生效
            'is_procedure_done' => 0,
            'stay_status' => 'pending_checkin',
            'check_in_at' => null,
        ]);
        // 同步生成一条待办理住宿申请单
        $this->assertDatabaseHas('accommodation_requests', [
            'student_no' => '112027040001', 'type' => 'checkin', 'status' => 'pending',
            'room_id' => $room->id, 'bed_no' => 2,
        ]);
    }

    public function test_accommodation_import_overlong_value_is_nulled_with_warning(): void
    {
        $admin = $this->adminUser();
        $this->room('801');
        // 学制列填了底稿枚举说明「学制（6/5/3/1）」(11字符) > varchar(10) 上限
        // → 不再 500(Data too long)，该字段置空并在 errors 提示，整行照常导入
        $rows = [
            ['学号', '姓名', '性别', '学生类别', '学生状态', '年级', '离校年度', '国籍', '护照号',
                '联系方式', '学院', '专业', '学制', '班级', '楼层', '房间编码', '房间号', '床位号',
                '入/退时间', '住宿状态', '床位标准', '经费来源', '房间类型', '操作人', '录入日期', '备注'],
            ['112026091451', '超长学制', '男', '', '', '2026', '2029', '', '',
                '', '附属北京友谊医院(第二临床医学院)', '皮肤病与性病学', '学制（6/5/3/1）', '', '', '', '801', '1',
                '', '正常', '', '', '', '', '', ''],
        ];

        $res = $this->actingAs($admin)->post('/api/accommodations/import', ['file' => $this->xlsx($rows)]);
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertSame(1, $res->json('data.imported'));
        $errors = $res->json('data.errors');
        $this->assertNotEmpty($errors);
        $this->assertStringContainsString('学制', $errors[0]);
        $this->assertDatabaseHas('accommodations', [
            'student_no' => '112026091451',
            'schooling' => null,
        ]);
    }

    public function test_people_list_filters_by_procedure_tab_and_keyword(): void
    {
        $admin = $this->adminUser();
        $room = $this->room('401');
        Accommodation::create(['room_id' => $room->id, 'student_no' => 'S1', 'name' => '张三', 'gender' => 'male', 'biz_type' => 'checkin', 'status' => 'living', 'is_procedure_done' => false]);
        Accommodation::create(['room_id' => $room->id, 'student_no' => 'S2', 'name' => '李四', 'gender' => 'female', 'biz_type' => 'checkin', 'status' => 'living', 'is_procedure_done' => true]);

        $todo = $this->actingAs($admin)->getJson('/api/accommodations/people?tab=todo');
        $todo->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('张三', $todo->json('data.list.0.name'));
        $this->assertCount(1, $todo->json('data.list'));

        $done = $this->actingAs($admin)->getJson('/api/accommodations/people?tab=done');
        $this->assertSame('李四', $done->json('data.list.0.name'));

        $kw = $this->actingAs($admin)->getJson('/api/accommodations/people?tab=todo&keyword=张三');
        $this->assertCount(1, $kw->json('data.list'));
        $kw2 = $this->actingAs($admin)->getJson('/api/accommodations/people?tab=todo&keyword=S2');
        $this->assertCount(0, $kw2->json('data.list')); // S2 是 done
    }

    public function test_detail_room_type_and_standard_come_from_room(): void
    {
        $admin = $this->adminUser();
        // 房间设置宿舍类型名称与住宿标准；住宿记录落库快照留空 → 应实时关联房间值
        $room = Room::create([
            'room_code' => 'RRT1', 'room_no' => 'RRT1', 'type' => 'dorm', 'beds' => 4,
            'floor' => 5, 'gender' => '男', 'dorm_type' => '留学生二人间', 'lodging_standard' => 1500,
        ]);
        $a = Accommodation::create([
            'room_id' => $room->id, 'student_no' => 'RT1', 'name' => '关联测试', 'gender' => 'male',
            'biz_type' => 'checkin', 'status' => 'living', 'bed_no' => 1,
        ]);

        $detail = $this->actingAs($admin)->getJson("/api/accommodations/{$a->id}");
        $detail->assertOk();
        $this->assertSame('留学生二人间', $detail->json('data.room_type'));
        $this->assertSame('1500.00', (string) $detail->json('data.bed_standard'));

        // 列表同口径
        $list = $this->actingAs($admin)->getJson('/api/accommodations/people');
        $list->assertOk();
        $this->assertSame('留学生二人间', $list->json('data.list.0.room_type'));
    }

    public function test_show_detail_and_checkout_and_transfer(): void
    {
        $admin = $this->adminUser();
        $r1 = $this->room('501', 4);
        $r2 = $this->room('502', 4);
        $a = Accommodation::create([
            'room_id' => $r1->id, 'student_no' => 'S9', 'name' => '王五', 'gender' => 'male',
            'biz_type' => 'checkin', 'status' => 'living', 'student_category' => '硕士', 'bed_no' => 2,
        ]);

        // 详情含档案字段
        $detail = $this->actingAs($admin)->getJson("/api/accommodations/{$a->id}");
        $detail->assertOk()->assertJsonPath('data.student_category', '硕士');

        // 调宿：原地更新同一条记录（不再产生第二条），换到新房间/床位，来源房间留痕进流水表
        $tr = $this->actingAs($admin)->postJson("/api/accommodations/{$a->id}/transfer", [
            'room_id' => $r2->id, 'check_in_at' => '2026-09-01', 'bed_no' => 3,
        ]);
        $tr->assertOk()->assertJsonPath('code', 0);
        $this->assertSame($a->id, $tr->json('data.id')); // 同一条记录，id 不变
        $this->assertSame(1, Accommodation::where('student_no', 'S9')->count(), '调宿不应产生第二条记录');
        $this->assertDatabaseHas('accommodations', ['id' => $a->id, 'room_id' => $r2->id, 'status' => 'living', 'bed_no' => 3, 'check_out_at' => null]);

        // 退宿：对新的在住记录退宿
        $newId = $tr->json('data.id');
        $co = $this->actingAs($admin)->postJson("/api/accommodations/{$newId}/checkout", [
            'check_out_at' => '2026-10-01', 'access_action' => 'cancel',
        ]);
        $co->assertOk()->assertJsonPath('code', 0);
        // 新口径：退宿提交后底层 status 仍 living（查询时按退宿时间判定搬离），派生状态=已退宿（日期已过）
        $this->assertDatabaseHas('accommodations', ['id' => $newId, 'status' => 'living', 'access_action' => 'cancel']);
        $co->assertJsonPath('data.stay_status', 'moved_out');
        $co->assertJsonPath('data.stay_status_label', '已退宿');
        // 调宿+退宿各写一条流水
        $this->assertDatabaseHas('accommodation_flows', ['student_no' => 'S9', 'action' => 'transfer']);
        $this->assertDatabaseHas('accommodation_flows', ['student_no' => 'S9', 'action' => 'checkout']);
    }

    public function test_people_all_order_unfinished_first_and_stay_status(): void
    {
        $admin = $this->adminUser();
        $room = $this->room('601');
        // 已完成一条（入住时间更早），未完成一条（入住时间更晚）：不传 tab 时未完成应排在前面
        Accommodation::create(['room_id' => $room->id, 'student_no' => 'D1', 'name' => '已办', 'gender' => 'male', 'biz_type' => 'checkin', 'status' => 'living', 'is_procedure_done' => true, 'check_in_at' => '2026-01-01']);
        Accommodation::create(['room_id' => $room->id, 'student_no' => 'U1', 'name' => '未办', 'gender' => 'male', 'biz_type' => 'checkin', 'status' => 'living', 'is_procedure_done' => false, 'check_in_at' => '2026-06-01']);

        $all = $this->actingAs($admin)->getJson('/api/accommodations/people');
        $all->assertOk()->assertJsonPath('code', 0);
        $this->assertCount(2, $all->json('data.list'));
        $this->assertSame('未办', $all->json('data.list.0.name')); // 未完成优先
        $this->assertSame('待入住', $all->json('data.list.0.stay_status_label'));
        $this->assertSame('已入住', $all->json('data.list.1.stay_status_label'));
    }

    public function test_people_filters_by_all_four_derived_stay_statuses(): void
    {
        Carbon::setTestNow('2026-12-09 12:00:00');
        $admin = $this->adminUser();
        $room = $this->room('801', 8);
        $base = ['room_id' => $room->id, 'gender' => 'male', 'biz_type' => 'checkin', 'status' => 'living'];
        Accommodation::create($base + ['student_no' => 'P', 'name' => '待入住', 'is_procedure_done' => false]);
        Accommodation::create($base + ['student_no' => 'N1', 'name' => '已入住', 'is_procedure_done' => true, 'check_in_at' => '2026-12-01']);
        Accommodation::create($base + ['student_no' => 'N2', 'name' => '手选已入住', 'is_procedure_done' => false, 'stay_status' => 'normal']);
        Accommodation::create($base + ['student_no' => 'C', 'name' => '待退宿', 'check_out_at' => '2026-12-15', 'stay_status' => 'pending_checkout']);
        Accommodation::create($base + ['student_no' => 'C2', 'name' => '手选待退宿', 'stay_status' => 'pending_checkout']);
        Accommodation::create($base + ['student_no' => 'O', 'name' => '已退宿', 'check_out_at' => '2026-12-08']);

        $cases = [
            'pending_checkin' => ['待入住'],
            'normal' => ['已入住', '手选已入住'],
            'pending_checkout' => ['待退宿', '手选待退宿'],
            'moved_out' => ['已退宿'],
        ];
        foreach ($cases as $status => $names) {
            $res = $this->actingAs($admin)->getJson('/api/accommodations/people?stay_status='.$status.'&pageSize=20');
            $res->assertOk()->assertJsonPath('code', 0);
            $this->assertSame(count($names), $res->json('data.total'), $status.': '.json_encode($res->json('data.list'), JSON_UNESCAPED_UNICODE));
            $this->assertEqualsCanonicalizing($names, array_column($res->json('data.list'), 'name'));
            foreach ($res->json('data.list') as $row) {
                $this->assertSame($status, $row['stay_status']);
            }
        }

        $all = $this->actingAs($admin)->getJson('/api/accommodations/people?pageSize=20');
        $all->assertOk()->assertJsonPath('data.total', 6);
        $page = $this->actingAs($admin)->getJson('/api/accommodations/people?stay_status=normal&pageSize=1&page=2');
        $page->assertOk()->assertJsonPath('data.total', 2)->assertJsonCount(1, 'data.list');
        $keyword = $this->actingAs($admin)->getJson('/api/accommodations/people?stay_status=normal&keyword=N2');
        $keyword->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.list.0.name', '手选已入住');
        $empty = $this->actingAs($admin)->getJson('/api/accommodations/people?stay_status=moved_out&keyword=N1');
        $empty->assertOk()->assertJsonPath('data.total', 0)->assertJsonPath('data.list', []);
        Carbon::setTestNow();
    }

    public function test_completed_procedure_overrides_pending_checkin_to_normal(): void
    {
        $admin = $this->adminUser();
        $room = $this->room('901');
        // 张洋场景：录入时手选「待入住」，但手续已完成且有入住时间 → 应派生为「正常」
        Accommodation::create([
            'room_id' => $room->id, 'student_no' => 'ZY1', 'name' => '张洋',
            'gender' => 'male', 'biz_type' => 'checkin', 'status' => 'living',
            'stay_status' => 'pending_checkin', 'is_procedure_done' => true,
            'check_in_at' => '2026-07-20',
        ]);

        $res = $this->actingAs($admin)->getJson('/api/accommodations/people');
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('normal', $res->json('data.list.0.stay_status'));
        $this->assertSame('已入住', $res->json('data.list.0.stay_status_label'));

        // 房间床位窗同口径
        $beds = $this->actingAs($admin)->getJson("/api/rooms/{$room->id}/beds");
        $beds->assertOk();
        $this->assertSame('已入住', $beds->json('data.bed_list.0.student.stay_status_label'));
    }

    public function test_store_persists_full_archive_fields(): void
    {
        $admin = $this->adminUser();
        $room = $this->room('701');
        $res = $this->actingAs($admin)->postJson('/api/accommodations', [
            'room_id' => $room->id, 'student_no' => 'A1', 'name' => '全字段', 'gender' => 'female',
            'biz_type' => 'checkin', 'check_in_at' => '2026-09-01',
            'student_category' => '本科', 'student_status' => '在读', 'grade' => '2026',
            'leave_year' => 2030, 'nationality' => '中国', 'passport_no' => 'P123',
            'contact' => '13800000000', 'college' => '国际学院', 'major' => '临床医学',
            'class_name' => '1班', 'bed_standard' => 1200, 'funding_source' => '自费',
            'room_type' => '三人间', 'bed_no' => 3, 'remark' => '测试备注',
        ]);
        $res->assertOk()->assertJsonPath('code', 0);
        $id = $res->json('data.id');
        $this->assertDatabaseHas('accommodations', [
            'id' => $id, 'student_status' => '在读', 'nationality' => '中国',
            'passport_no' => 'P123', 'class_name' => '1班', 'bed_no' => 3, 'room_type' => '三人间',
        ]);
        $this->assertSame('待入住', $res->json('data.stay_status_label')); // 默认待入住
    }

    public function test_stay_status_is_selectable_and_persisted(): void
    {
        $admin = $this->adminUser();
        $room = $this->room('801');
        // 安排入住时手动选择「正常」应落库并按所选展示
        $res = $this->actingAs($admin)->postJson('/api/accommodations', [
            'room_id' => $room->id, 'student_no' => 'S1', 'name' => '手选状态', 'gender' => 'male',
            'biz_type' => 'checkin', 'check_in_at' => '2026-09-01', 'stay_status' => 'normal',
        ]);
        $res->assertOk()->assertJsonPath('code', 0);
        $id = $res->json('data.id');
        $this->assertDatabaseHas('accommodations', ['id' => $id, 'stay_status' => 'normal']);
        $this->assertSame('已入住', $res->json('data.stay_status_label'));

        // 编辑改为「待退宿」应覆盖
        $up = $this->actingAs($admin)->putJson("/api/accommodations/{$id}", [
            'room_id' => $room->id, 'student_no' => 'S1', 'name' => '手选状态', 'gender' => 'male',
            'biz_type' => 'checkin', 'check_in_at' => '2026-09-01', 'stay_status' => 'pending_checkout',
        ]);
        $up->assertOk()->assertJsonPath('code', 0);
        $this->assertDatabaseHas('accommodations', ['id' => $id, 'stay_status' => 'pending_checkout']);
        $this->assertSame('待退宿', $up->json('data.stay_status_label'));
    }

    public function test_transfer_persists_simple_fields_and_writes_flow(): void
    {
        $admin = $this->adminUser();
        $r1 = $this->room('901');
        $r2 = $this->room('902');
        $src = Accommodation::create([
            'room_id' => $r1->id, 'student_no' => 'T1', 'name' => '调宿测试', 'gender' => 'male',
            'biz_type' => 'checkin', 'status' => 'living', 'check_in_at' => '2026-01-01',
        ]);

        $res = $this->actingAs($admin)->postJson("/api/accommodations/{$src->id}/transfer", [
            'room_id' => $r2->id, 'check_in_at' => '2026-09-10', 'bed_no' => 5,
            'has_transfer_application' => true, 'is_belongings_cleared' => false,
            'furniture_state' => 'missing', 'remark' => '调宿备注',
        ]);
        $res->assertOk()->assertJsonPath('code', 0);
        $newId = $res->json('data.id');
        $this->assertSame($src->id, $newId); // 原地更新：id 不变

        // 精简字段真正落库（床位号为新指定值，不沿用原值）
        $this->assertDatabaseHas('accommodations', [
            'id' => $newId, 'room_id' => $r2->id, 'status' => 'living', 'has_transfer_application' => 1, 'bed_no' => 5,
            'is_belongings_cleared' => 0, 'furniture_state' => 'missing', 'remark' => '调宿备注',
        ]);
        // 调宿流水：目标房间 902、原房间 901、床位号 5
        $this->assertDatabaseHas('accommodation_flows', [
            'accommodation_id' => $newId, 'student_no' => 'T1', 'action' => 'transfer',
            'room_no' => '902', 'from_room_no' => '901', 'bed_no' => 5, 'furniture_state' => 'missing',
        ]);
    }

    public function test_checkout_two_stage_pending_then_due_releases_bed(): void
    {
        $admin = $this->adminUser();
        $room = $this->room('903', 2);
        $a = Accommodation::create([
            'room_id' => $room->id, 'student_no' => 'C1', 'name' => '退宿测试', 'gender' => 'male',
            'biz_type' => 'checkin', 'status' => 'living', 'check_in_at' => '2026-01-01',
        ]);

        // 第一段：退宿时间=未来 → 待退宿，底层仍 living 且仍占床位
        $future = Carbon::today()->addDays(3)->toDateString();
        $co = $this->actingAs($admin)->postJson("/api/accommodations/{$a->id}/checkout", [
            'check_out_at' => $future, 'has_checkout_order' => true,
            'is_belongings_cleared' => false, 'furniture_state' => 'damaged',
        ]);
        $co->assertOk()->assertJsonPath('code', 0);
        $co->assertJsonPath('data.stay_status', 'pending_checkout');
        $co->assertJsonPath('data.stay_status_label', '待退宿');
        $this->assertDatabaseHas('accommodations', ['id' => $a->id, 'status' => 'living', 'furniture_state' => 'damaged']);
        $this->assertSame(1, $room->fresh()->livingCount()); // 待退宿仍占床
        $this->assertDatabaseHas('accommodation_flows', [
            'accommodation_id' => $a->id, 'action' => 'checkout',
            'has_checkout_order' => 1, 'furniture_state' => 'damaged',
        ]);

        // 第二段：退宿时间改到今天(到期) → 派生已退宿，释放床位（底层 status 仍 living）
        $this->actingAs($admin)->postJson("/api/accommodations/{$a->id}/checkout", [
            'check_out_at' => Carbon::today()->toDateString(),
        ])->assertOk()->assertJsonPath('data.stay_status', 'moved_out');
        $this->assertSame(0, $room->fresh()->livingCount()); // 到期释放床位
        $this->assertDatabaseHas('accommodations', ['id' => $a->id, 'status' => 'living']); // 底层数据未改
    }

    public function test_checkin_writes_flow(): void
    {
        $admin = $this->adminUser();
        $room = $this->room('904');
        $res = $this->actingAs($admin)->postJson('/api/accommodations', [
            'room_id' => $room->id, 'student_no' => 'I1', 'name' => '入住流水', 'gender' => 'female',
            'biz_type' => 'checkin', 'check_in_at' => '2026-09-01',
        ]);
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertDatabaseHas('accommodation_flows', [
            'accommodation_id' => $res->json('data.id'), 'student_no' => 'I1',
            'action' => 'checkin', 'stage' => 'complete', 'action_label' => '办理入住', 'operator' => $admin->username,
        ]);
    }

    public function test_transfer_and_checkout_succeed_even_if_flow_table_missing(): void
    {
        $admin = $this->adminUser();
        $r1 = $this->room('911');
        $r2 = $this->room('912');
        $a = Accommodation::create([
            'room_id' => $r1->id, 'student_no' => 'M1', 'name' => '无流水表', 'gender' => 'male',
            'biz_type' => 'checkin', 'status' => 'living', 'check_in_at' => '2026-01-01',
        ]);

        // 模拟线上未执行建表 SQL：流水表不存在
        Schema::dropIfExists('accommodation_flows');
        $this->assertFalse(Schema::hasTable('accommodation_flows'));

        // 调宿仍成功（流水写不进去只记日志，不阻断主业务）
        $tr = $this->actingAs($admin)->postJson("/api/accommodations/{$a->id}/transfer", [
            'room_id' => $r2->id, 'check_in_at' => Carbon::today()->toDateString(), 'bed_no' => 4,
        ]);
        $tr->assertOk()->assertJsonPath('code', 0);
        $this->assertDatabaseHas('accommodations', ['id' => $tr->json('data.id'), 'room_id' => $r2->id]);

        // 退宿仍成功（用调宿生成的新在住记录）
        $newId = $tr->json('data.id');
        $co = $this->actingAs($admin)->postJson("/api/accommodations/{$newId}/checkout", [
            'check_out_at' => Carbon::today()->addDays(2)->toDateString(),
        ]);
        $co->assertOk()->assertJsonPath('code', 0);
        $this->assertDatabaseHas('accommodations', ['id' => $newId, 'status' => 'living']);
        $this->assertNotNull(Accommodation::find($newId)->check_out_at); // 退宿时间已写入（底层 status 仍 living = 待退宿占床）
    }
}
