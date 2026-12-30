<?php

namespace Tests\Feature;

use App\Enums\Identity;
use App\Models\Accommodation;
use App\Models\AccommodationEvent;
use App\Models\AccommodationFlow;
use App\Models\AccommodationRequest;
use App\Models\Room;
use App\Models\Todo;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/**
 * 住宿两段式：房源管理建预操作单 → 住宿办理真办理。
 */
class AccommodationRequestFlowTest extends TestCase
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

        return new UploadedFile($path, 'requests.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    public function test_pre_checkin_creates_pending_checkin_record_without_workload(): void
    {
        $admin = $this->adminUser();
        $room = $this->room('302', 4);

        $res = $this->actingAs($admin)->postJson('/api/accommodation-requests', [
            'type' => 'checkin', 'student_no' => 'S100', 'name' => '预入住学生',
            'gender' => 'female', 'room_id' => $room->id, 'bed_no' => 2,
        ]);
        $res->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.type', 'checkin')
            ->assertJsonPath('data.type_label', '预安排入住')->assertJsonPath('data.room_no', '302');

        // 预安排入住落一条「待入住」记录占床位；不写工作量/待办，但写预安排流水
        $this->assertDatabaseCount('accommodations', 1);
        $this->assertDatabaseHas('accommodations', [
            'student_no' => 'S100', 'room_id' => $room->id, 'bed_no' => 2,
            'stay_status' => 'pending_checkin', 'is_procedure_done' => 0,
        ]);
        $this->assertDatabaseCount('accommodation_events', 0);
        $this->assertDatabaseCount('todos', 0);
        $this->assertDatabaseCount('accommodation_flows', 1);
        $this->assertDatabaseHas('accommodation_flows', ['student_no' => 'S100', 'action' => 'checkin', 'stage' => 'pre', 'action_label' => '预安排入住']);
        $this->assertSame(1, $room->fresh()->livingCount());

        // 申请单绑定该待入住记录
        $this->assertSame(
            Accommodation::where('student_no', 'S100')->firstOrFail()->id,
            AccommodationRequest::firstOrFail()->accommodation_id
        );

        // 住宿办理列表可见一条 pending
        $list = $this->actingAs($admin)->getJson('/api/accommodation-requests');
        $list->assertOk()->assertJsonPath('data.total', 1);
    }

    public function test_pre_transfer_and_checkout_do_not_modify_living_record(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->adminUser();
        $r1 = $this->room('401');
        $r2 = $this->room('402');
        $a = $this->living($r1, 'S200', '预调宿学生');

        $tr = $this->actingAs($admin)->postJson('/api/accommodation-requests', [
            'type' => 'transfer', 'student_no' => 'S200', 'name' => '预调宿学生',
            'room_id' => $r2->id, 'bed_no' => 3,
        ]);
        $tr->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.from_room_no', '401')
            ->assertJsonPath('data.room_no', '402')
            ->assertJsonPath('data.accommodation_id', $a->id);

        $co = $this->actingAs($admin)->postJson('/api/accommodation-requests', [
            'type' => 'checkout', 'student_no' => 'S200', 'name' => '预调宿学生',
        ]);
        $co->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.from_room_no', '401')
            ->assertJsonPath('data.room_id', $r1->id);

        // 原在住记录完全未变，无退宿时间、无工作量、无待办；仅新增两条预安排流水
        $fresh = $a->fresh();
        $this->assertSame($r1->id, $fresh->room_id);
        $this->assertNull($fresh->check_out_at);
        $this->assertSame('checkin', $fresh->biz_type->value);
        $this->assertDatabaseCount('accommodation_events', 0);
        $this->assertDatabaseCount('todos', 0);
        $this->assertDatabaseCount('accommodation_flows', 2);
        $this->assertDatabaseHas('accommodation_flows', ['student_no' => 'S200', 'action' => 'transfer', 'stage' => 'pre', 'from_room_no' => '401', 'room_no' => '402']);
        $this->assertDatabaseHas('accommodation_flows', ['student_no' => 'S200', 'action' => 'checkout', 'stage' => 'pre', 'room_no' => '401']);
        $this->assertSame(2, AccommodationRequest::where('status', 'pending')->count());
        Carbon::setTestNow();
    }

    public function test_process_executes_real_checkin_checkout_transfer_and_clears_list(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->adminUser();
        $r1 = $this->room('501');
        $r2 = $this->room('502');
        $a = $this->living($r1, 'S300', '办理学生');

        // 1) 预调宿 → 办理时真正换房
        $trReq = $this->actingAs($admin)->postJson('/api/accommodation-requests', [
            'type' => 'transfer', 'student_no' => 'S300', 'name' => '办理学生',
            'room_id' => $r2->id, 'bed_no' => 3,
        ])->json('data.id');

        $process = $this->actingAs($admin)->postJson("/api/accommodation-requests/{$trReq}/process", [
            'biz_type' => 'transfer', 'room_id' => $r2->id, 'bed_no' => 3,
            'check_in_at' => '2026-12-25', 'student_no' => 'S300', 'name' => '办理学生', 'gender' => 'male',
            'has_transfer_application' => true,
        ]);
        $process->assertOk()->assertJsonPath('code', 0);
        $this->assertDatabaseHas('accommodations', ['id' => $a->id, 'room_id' => $r2->id, 'bed_no' => 3, 'biz_type' => 'transfer']);
        $this->assertDatabaseHas('accommodation_requests', ['id' => $trReq, 'status' => 'processed']);
        $this->assertDatabaseHas('accommodation_events', ['accommodation_id' => $a->id, 'action' => 'transfer', 'operator_id' => $admin->id]);
        $this->assertDatabaseHas('accommodation_flows', ['student_no' => 'S300', 'action' => 'transfer', 'from_room_no' => '501', 'room_no' => '502']);

        // 办理后：管理员仍可见已办理，工作人员列表不再出现
        $this->actingAs($admin)->getJson('/api/accommodation-requests')
            ->assertJsonPath('data.total', 1)->assertJsonPath('data.list.0.status', 'processed');
        $this->actingAs($this->staffUser())->getJson('/api/accommodation-requests')->assertJsonPath('data.total', 0);

        // 重复办理被拒
        $this->actingAs($admin)->postJson("/api/accommodation-requests/{$trReq}/process", [])
            ->assertOk()->assertJsonPath('code', 2001);

        // 2) 预退宿 → 办理时写退宿时间
        $coReq = $this->actingAs($admin)->postJson('/api/accommodation-requests', [
            'type' => 'checkout', 'student_no' => 'S300', 'name' => '办理学生',
        ])->json('data.id');
        $this->actingAs($admin)->postJson("/api/accommodation-requests/{$coReq}/process", [
            'check_out_at' => '2026-12-28', 'card_returned' => true,
        ])->assertOk()->assertJsonPath('code', 0);
        $this->assertDatabaseHas('accommodations', ['id' => $a->id, 'biz_type' => 'checkout', 'card_returned' => 1]);
        $this->assertNotNull($a->fresh()->check_out_at);

        // 3) 预安排入住 → 办理时真正占床位
        $inReq = $this->actingAs($admin)->postJson('/api/accommodation-requests', [
            'type' => 'checkin', 'student_no' => 'S301', 'name' => '新入住',
            'gender' => 'female', 'room_id' => $r1->id, 'bed_no' => 2,
        ])->json('data.id');
        $this->actingAs($admin)->postJson("/api/accommodation-requests/{$inReq}/process", [
            'biz_type' => 'checkin', 'room_id' => $r1->id, 'student_no' => 'S301',
            'name' => '新入住', 'gender' => 'female', 'bed_no' => 2,
        ])->assertOk()->assertJsonPath('code', 0);
        $this->assertDatabaseHas('accommodations', ['student_no' => 'S301', 'room_id' => $r1->id, 'bed_no' => 2]);
        $new = Accommodation::where('student_no', 'S301')->firstOrFail();
        // 办理完成即「已入住」：未填入住时间/手续时也派生为已入住
        $this->assertTrue((bool) $new->is_procedure_done);
        $this->assertNotNull($new->check_in_at);
        $this->assertSame('已入住', $new->stayStatusInfo()['label']);
        $this->assertSame(1, AccommodationEvent::where('student_name', '新入住')->count());
        Carbon::setTestNow();
    }

    public function test_checkin_without_completed_procedure_only_saves_and_notifies_creator(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->adminUser();
        $creator = $this->staffUser();
        $room = $this->room('303', 4);
        $reqId = $this->actingAs($creator)->postJson('/api/accommodation-requests', [
            'type' => 'checkin', 'student_no' => 'S101', 'name' => '待补办学生',
            'gender' => 'female', 'room_id' => $room->id, 'bed_no' => 2,
        ])->assertOk()->json('data.id');
        $acc = Accommodation::where('student_no', 'S101')->firstOrFail();

        $payload = [
            'room_id' => $room->id, 'student_no' => 'S101', 'name' => '待补办学生',
            'gender' => 'female', 'bed_no' => 2, 'is_procedure_done' => false,
            'foreigner_registration' => 'unregistered', 'remark' => '手续待补办',
        ];
        $this->actingAs($admin)->postJson("/api/accommodation-requests/{$reqId}/process", $payload)
            ->assertOk()->assertJsonPath('code', 0);
        // 重复保存不重复发待办
        $this->actingAs($admin)->postJson("/api/accommodation-requests/{$reqId}/process", $payload)
            ->assertOk()->assertJsonPath('code', 0);

        $this->assertDatabaseHas('accommodations', [
            'id' => $acc->id, 'stay_status' => 'pending_checkin', 'is_procedure_done' => 0,
            'foreigner_registration' => 'unregistered', 'remark' => '手续待补办',
        ]);
        $this->assertDatabaseHas('accommodation_requests', ['id' => $reqId, 'status' => 'pending']);
        $this->assertDatabaseCount('accommodation_flows', 1); // 仍只有预安排流水
        $this->assertDatabaseCount('accommodation_events', 0);
        $this->assertDatabaseCount('todos', 1);
        $todo = Todo::firstOrFail();
        $this->assertStringStartsWith('入住手续待补办：', $todo->title);
        $this->assertDatabaseHas('todo_assignees', ['todo_id' => $todo->id, 'user_id' => $creator->id]);

        // 补办完成后才转已入住、写办理流水并关闭补办待办
        $this->actingAs($admin)->postJson("/api/accommodation-requests/{$reqId}/process", array_merge($payload, ['is_procedure_done' => true]))
            ->assertOk()->assertJsonPath('code', 0);
        $this->assertDatabaseHas('accommodation_requests', ['id' => $reqId, 'status' => 'processed']);
        $this->assertDatabaseHas('accommodations', ['id' => $acc->id, 'is_procedure_done' => 1]);
        $this->assertSame(2, AccommodationFlow::where('accommodation_id', $acc->id)->count());
        $this->assertDatabaseHas('todos', ['id' => $todo->id, 'status' => 'completed']);
        Carbon::setTestNow();
    }

    public function test_completing_procedure_todo_finishes_checkin_and_updates_menu_badge(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->adminUser();
        $creator = $this->staffUser();
        $room = $this->room('304', 4);
        $reqId = $this->actingAs($creator)->postJson('/api/accommodation-requests', [
            'type' => 'checkin', 'student_no' => 'S102', 'name' => '待办补办学生',
            'gender' => 'female', 'room_id' => $room->id, 'bed_no' => 3,
        ])->assertOk()->json('data.id');
        $acc = Accommodation::where('student_no', 'S102')->firstOrFail();
        $this->actingAs($admin)->postJson("/api/accommodation-requests/{$reqId}/process", [
            'room_id' => $room->id, 'student_no' => 'S102', 'name' => '待办补办学生',
            'gender' => 'female', 'bed_no' => 3, 'is_procedure_done' => false,
            'remark' => '保留补办信息',
        ])->assertOk()->assertJsonPath('code', 0);
        $todo = Todo::firstOrFail();
        $this->assertSame(1, \App\Services\MenuBadgeService::counts($creator)['accommodation']);

        $this->actingAs($creator)->postJson("/api/todos/{$todo->id}/complete")
            ->assertOk()->assertJsonPath('code', 0);

        $this->assertDatabaseHas('accommodations', [
            'id' => $acc->id, 'is_procedure_done' => 1, 'stay_status' => 'normal', 'remark' => '保留补办信息',
        ]);
        $this->assertDatabaseHas('accommodation_requests', ['id' => $reqId, 'status' => 'processed']);
        $this->assertDatabaseHas('accommodation_flows', [
            'accommodation_id' => $acc->id, 'action' => 'checkin', 'stage' => 'complete', 'action_label' => '办理入住',
        ]);
        $this->assertSame(1, AccommodationEvent::where('student_name', '待办补办学生')->count());
        $this->assertDatabaseHas('todos', ['id' => $todo->id, 'status' => 'completed']);
        $this->assertSame(0, \App\Services\MenuBadgeService::counts($creator)['accommodation']);
        Carbon::setTestNow();
    }

    public function test_beds_grid_shows_pending_checkin_as_real_occupying_record(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->adminUser();
        $room = $this->room('801', 4);
        $this->living($room, 'S600', '真实在住');

        // 床位 3 有 pending 预安排入住单（同时落待入住记录）
        $this->actingAs($admin)->postJson('/api/accommodation-requests', [
            'type' => 'checkin', 'student_no' => 'S601', 'name' => '预入住学生',
            'gender' => 'male', 'room_id' => $room->id, 'bed_no' => 3,
        ])->assertOk()->assertJsonPath('code', 0);

        $res = $this->actingAs($admin)->getJson("/api/rooms/{$room->id}/beds");
        $res->assertOk()->assertJsonPath('data.occupied', 2); // 待入住计入已住人数
        $list = collect($res->json('data.bed_list'))->keyBy('bed_no');
        $this->assertSame('已入住', $list[1]['student']['stay_status_label']);
        $this->assertTrue($list[3]['occupied']);
        $this->assertSame('待入住', $list[3]['student']['stay_status_label']);
        $this->assertSame('S601', $list[3]['student']['student_no']);
        $this->assertNotNull($list[3]['student']['id']); // 真实记录，详情/编辑/调宿/退宿/删除均可用
        $this->assertFalse($list[2]['occupied']);
        $this->assertFalse($list[4]['occupied']);

        // 办理完成后：同一条记录转为「已入住」，不新增第二条
        $reqId = AccommodationRequest::where('student_no', 'S601')->firstOrFail()->id;
        $pendingId = $list[3]['student']['id'];
        $this->actingAs($admin)->postJson("/api/accommodation-requests/{$reqId}/process", [
            'biz_type' => 'checkin', 'room_id' => $room->id, 'student_no' => 'S601',
            'name' => '预入住学生', 'gender' => 'male', 'bed_no' => 3,
        ])->assertOk()->assertJsonPath('code', 0);

        $after = $this->actingAs($admin)->getJson("/api/rooms/{$room->id}/beds");
        $after->assertOk()->assertJsonPath('data.occupied', 2);
        $list2 = collect($after->json('data.bed_list'))->keyBy('bed_no');
        $this->assertSame('已入住', $list2[3]['student']['stay_status_label']);
        $this->assertSame($pendingId, $list2[3]['student']['id']);
        $this->assertSame(2, Accommodation::count());
        Carbon::setTestNow();
    }

    public function test_search_returns_only_living_students(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->adminUser();
        $r1 = $this->room('601');
        $this->living($r1, 'S400', '在住张三');
        Accommodation::create([
            'room_id' => $r1->id, 'student_no' => 'S401', 'name' => '已退宿李四',
            'gender' => 'male', 'biz_type' => 'checkin', 'status' => 'living',
            'check_out_at' => '2026-12-20', 'is_procedure_done' => true,
        ]);

        $res = $this->actingAs($admin)->getJson('/api/accommodation-requests/search?keyword=张');
        $res->assertOk()->assertJsonPath('data.list.0.name', '在住张三')->assertJsonCount(1, 'data.list');
        $this->assertSame(0, $this->actingAs($admin)->getJson('/api/accommodation-requests/search?keyword=李四')->json('data.total') ?? 0);
        $this->assertCount(0, $this->actingAs($admin)->getJson('/api/accommodation-requests/search?keyword=李四')->json('data.list'));
        Carbon::setTestNow();
    }

    public function test_import_and_export_use_request_schema(): void
    {
        $admin = $this->adminUser();
        $r1 = $this->room('701');
        $r2 = $this->room('702');
        $this->living($r1, 'S500', '调宿导入');

        $rows = [
            ['申请类型', '学号', '姓名', '性别', '原房间号', '目标房间号', '床位号'],
            ['预安排入住', 'S501', '入住导入', '女', '', '702', 2],
            ['预调宿', 'S500', '调宿导入', '男', '701', '702', 3],
        ];
        $res = $this->actingAs($admin)->post('/api/accommodation-requests/import', ['file' => $this->xlsx($rows)]);
        $res->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.imported', 2);
        $this->assertDatabaseHas('accommodation_requests', ['student_no' => 'S501', 'type' => 'checkin', 'room_id' => $r2->id, 'bed_no' => 2]);
        $this->assertDatabaseHas('accommodation_requests', ['student_no' => 'S500', 'type' => 'transfer', 'from_room_no' => '701', 'room_id' => $r2->id]);
        $this->assertDatabaseCount('accommodations', 2); // 1 原有在住 + 1 导入预安排入住待入住记录

        $export = $this->actingAs($admin)->get('/api/accommodation-requests/export');
        $export->assertOk();
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx').'.xlsx';
        file_put_contents($tmp, $export->getContent());
        $sheet = IOFactory::load($tmp)->getActiveSheet();
        $this->assertSame('申请类型', $sheet->getCell('B1')->getValue());
        $this->assertSame('预安排入住', $sheet->getCell('B2')->getValue());
        $this->assertSame('预调宿', $sheet->getCell('B3')->getValue());
    }

    public function test_processed_requests_visible_only_to_admin_and_supervisor(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->adminUser();
        $supervisor = User::factory()->create(['identity' => Identity::Supervisor]);
        $staff = $this->staffUser();
        $security = User::factory()->create(['identity' => Identity::Security]);
        $room = $this->room('901', 4);

        $pendingId = $this->actingAs($admin)->postJson('/api/accommodation-requests', [
            'type' => 'checkin', 'student_no' => 'S700', 'name' => '待办理',
            'gender' => 'male', 'room_id' => $room->id, 'bed_no' => 1,
        ])->assertOk()->json('data.id');
        $doneId = $this->actingAs($admin)->postJson('/api/accommodation-requests', [
            'type' => 'checkin', 'student_no' => 'S701', 'name' => '已办理',
            'gender' => 'male', 'room_id' => $room->id, 'bed_no' => 2,
        ])->assertOk()->json('data.id');
        $this->actingAs($admin)->postJson("/api/accommodation-requests/{$doneId}/process", [
            'biz_type' => 'checkin', 'room_id' => $room->id, 'student_no' => 'S701',
            'name' => '已办理', 'gender' => 'male', 'bed_no' => 2,
        ])->assertOk()->assertJsonPath('code', 0);

        // 管理员、主管：看全部（含已办理），可按状态筛选
        foreach ([$admin, $supervisor] as $viewer) {
            $res = $this->actingAs($viewer)->getJson('/api/accommodation-requests');
            $res->assertOk()->assertJsonPath('data.total', 2);
            $labels = array_column($res->json('data.list'), 'status_label', 'id');
            $this->assertSame('已办理', $labels[$doneId]);
            $this->assertSame('待办理', $labels[$pendingId]);
            $this->actingAs($viewer)->getJson('/api/accommodation-requests?status=processed')
                ->assertJsonPath('data.total', 1)->assertJsonPath('data.list.0.id', $doneId);
        }

        // 工作人员、内保：只看待办理，已办理不可见（显式传 status=processed 也无法越权）
        foreach ([$staff, $security] as $viewer) {
            $this->actingAs($viewer)->getJson('/api/accommodation-requests')
                ->assertJsonPath('data.total', 1)->assertJsonPath('data.list.0.id', $pendingId);
            $this->actingAs($viewer)->getJson('/api/accommodation-requests?status=processed')
                ->assertJsonPath('data.total', 1)->assertJsonPath('data.list.0.id', $pendingId);
        }

        // 导出可见范围与列表一致
        $parseSheet = function (string $content): array {
            $tmp = tempnam(sys_get_temp_dir(), 'exp').'.xlsx';
            file_put_contents($tmp, $content);
            $rows = IOFactory::load($tmp)->getActiveSheet()->toArray(null, true, true, true);
            @unlink($tmp);

            return $rows;
        };
        $adminRows = $parseSheet($this->actingAs($admin)->get('/api/accommodation-requests/export')->getContent());
        $staffRows = $parseSheet($this->actingAs($staff)->get('/api/accommodation-requests/export')->getContent());
        $this->assertSame('办理状态', $adminRows[1]['K']);
        $this->assertCount(3, $adminRows); // 表头 + 2 条
        $this->assertNull($staffRows[1]['K'] ?? null);
        $this->assertCount(2, $staffRows); // 表头 + 1 条待办理
        Carbon::setTestNow();
    }

    public function test_export_writes_long_numeric_student_no_as_text(): void
    {
        $admin = $this->grantMenus($this->adminUser(), 'room', 'accommodation', 'accommodation-request');
        $no = '112026010100234'; // 15 位纯数字学号，Excel 数值会变科学计数法
        $room = $this->room('301');
        $this->living($room, $no, '朱慈航');

        $parseSheet = function (string $content): array {
            $tmp = tempnam(sys_get_temp_dir(), 'exp').'.xlsx';
            file_put_contents($tmp, $content);
            $rows = IOFactory::load($tmp)->getActiveSheet()->toArray(null, true, true, true);
            @unlink($tmp);

            return $rows;
        };

        // 房源管理「导出住宿人」：学号在 C 列
        $rows = $parseSheet($this->actingAs($admin)->get('/api/accommodations/export')->getContent());
        $this->assertSame('学号', $rows[1]['C']);
        $this->assertSame($no, $rows[2]['C']);

        // 住宿办理「导出申请」：学号在 C 列
        $this->actingAs($admin)->postJson('/api/accommodation-requests', [
            'type' => 'checkin', 'student_no' => $no, 'name' => '朱慈航', 'gender' => 'male', 'room_id' => $room->id,
        ])->assertOk();
        $rows = $parseSheet($this->actingAs($admin)->get('/api/accommodation-requests/export')->getContent());
        $this->assertSame('学号', $rows[1]['C']);
        $this->assertSame($no, $rows[2]['C']);
    }

    public function test_student_import_creates_pending_checkin_request(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->adminUser();
        $room = $this->room('801', 4);

        // 34 列学生导入模板：A=学号 B=姓名 C=性别 Q=房间号 R=床位号
        $rows = [
            [0 => '学号'],
            [0 => 'S900', 1 => '导入学生', 2 => '男', 16 => '801', 17 => 2],
        ];
        $res = $this->actingAs($admin)->post('/api/accommodations/import', ['file' => $this->xlsx($rows)]);
        $res->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.imported', 1);

        // 落一条「待入住」占位记录（占床位），不写工作量/待办，写预安排入住流水
        $this->assertDatabaseCount('accommodations', 1);
        $acc = Accommodation::where('student_no', 'S900')->firstOrFail();
        $this->assertSame('pending_checkin', $acc->stay_status);
        $this->assertFalse((bool) $acc->is_procedure_done);
        $this->assertNull($acc->check_in_at);
        $this->assertSame(2, $acc->bed_no);
        $this->assertSame(1, $room->fresh()->livingCount());
        $this->assertDatabaseCount('accommodation_events', 0);
        $this->assertDatabaseCount('todos', 0);
        $this->assertDatabaseCount('accommodation_flows', 1);
        $this->assertDatabaseHas('accommodation_flows', ['student_no' => 'S900', 'action' => 'checkin', 'stage' => 'pre']);

        // 同步生成一条「预安排入住」待办理申请单，绑定该占位记录
        $this->assertDatabaseCount('accommodation_requests', 1);
        $req = AccommodationRequest::firstOrFail();
        $this->assertSame('checkin', $req->type);
        $this->assertSame('pending', $req->status);
        $this->assertSame($acc->id, $req->accommodation_id);
        $this->assertSame($room->id, $req->room_id);
        $this->actingAs($admin)->getJson('/api/accommodation-requests')
            ->assertOk()->assertJsonPath('data.total', 1);

        // 办理入住后：同一条记录转为「已入住」，不新增第二条，且写流水与工作量
        $this->actingAs($admin)->postJson("/api/accommodation-requests/{$req->id}/process", [
            'biz_type' => 'checkin', 'room_id' => $room->id, 'student_no' => 'S900',
            'name' => '导入学生', 'gender' => 'male', 'bed_no' => 2,
        ])->assertOk()->assertJsonPath('code', 0);
        $this->assertDatabaseCount('accommodations', 1);
        $this->assertSame('已入住', $acc->fresh()->stayStatusInfo()['label']);
        $this->assertDatabaseHas('accommodation_requests', ['id' => $req->id, 'status' => 'processed']);
        $this->assertSame(1, AccommodationEvent::where('accommodation_id', $acc->id)->count());
        $this->assertSame(2, AccommodationFlow::where('student_no', 'S900')->count());
        $this->assertDatabaseHas('accommodation_flows', ['student_no' => 'S900', 'stage' => 'pre', 'request_id' => $req->id]);
        $this->assertDatabaseHas('accommodation_flows', ['student_no' => 'S900', 'stage' => 'complete', 'request_id' => $req->id]);

        // 重复导入同一条跳过，不重复建单
        $this->actingAs($admin)->post('/api/accommodations/import', ['file' => $this->xlsx($rows)])
            ->assertOk()->assertJsonPath('data.imported', 0)->assertJsonPath('data.skipped', 1);
        $this->assertDatabaseCount('accommodations', 1);
        $this->assertDatabaseCount('accommodation_requests', 1);
        Carbon::setTestNow();
    }

    public function test_request_import_template_is_compact_five_columns(): void
    {
        $admin = $this->adminUser();
        $res = $this->actingAs($admin)->get('/api/accommodation-requests/template')->assertOk();
        ob_start();
        $res->sendContent();
        $content = ob_get_clean();
        $tmp = tempnam(sys_get_temp_dir(), 'tpl').'.xlsx';
        file_put_contents($tmp, $content);
        $ss = IOFactory::load($tmp);
        $rows = $ss->getSheet(0)->toArray(null, true, true, true);
        $headers = array_values(array_filter($rows[1], fn ($v) => $v !== null));
        @unlink($tmp);

        $this->assertSame(['学号', '姓名', '性别', '房间号', '床位号'], $headers);
        $this->assertSame('预安排入住导入', $ss->getSheet(0)->getTitle());
    }

    public function test_request_import_accepts_compact_and_old_wide_templates_with_dedup(): void
    {
        $admin = $this->adminUser();
        $room = $this->room('306');

        // 精简 5 列模板
        $compact = [
            ['学号', '姓名', '性别', '房间号', '床位号'],
            ['1234567', '问问鹅鹅鹅饿', '男', '306', '3'],
        ];
        $this->actingAs($admin)->post('/api/accommodation-requests/import', ['file' => $this->xlsx($compact)])
            ->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.imported', 1)->assertJsonPath('data.skipped', 0);

        $req = AccommodationRequest::firstOrFail();
        $this->assertSame('checkin', $req->type);
        $this->assertSame('pending', $req->status);
        $this->assertSame('1234567', $req->student_no);
        $this->assertSame($room->id, $req->room_id);
        $this->assertSame(3, $req->bed_no);
        $this->assertSame('pending_checkin', Accommodation::firstOrFail()->stay_status);

        // 按学号判重：重复导入同一精简模板跳过
        $this->actingAs($admin)->post('/api/accommodation-requests/import', ['file' => $this->xlsx($compact)])
            ->assertOk()->assertJsonPath('data.imported', 0)->assertJsonPath('data.skipped', 1);
        $this->assertDatabaseCount('accommodation_requests', 1);
        $this->assertDatabaseCount('accommodations', 1);

        // 兼容旧 34 列住宿模板（按表头列名定位，学号A/姓名B/性别C/房间号Q/床位号R）
        $wide = [array_fill(0, 34, '')];
        $wide[0][0] = '学号'; $wide[0][1] = '姓名'; $wide[0][2] = '性别';
        $wide[0][16] = '房间号'; $wide[0][17] = '床位号';
        $wide[1] = array_fill(0, 34, '');
        $wide[1][0] = '7654321'; $wide[1][1] = '旧模板学生'; $wide[1][2] = '男';
        $wide[1][16] = '306'; $wide[1][17] = '4';
        $this->actingAs($admin)->post('/api/accommodation-requests/import', ['file' => $this->xlsx($wide)])
            ->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.imported', 1);
        $this->assertDatabaseHas('accommodation_requests', ['student_no' => '7654321', 'room_id' => $room->id, 'bed_no' => 4]);
        $this->assertDatabaseCount('accommodation_requests', 2);
        $this->assertDatabaseCount('accommodations', 2);
    }
}
