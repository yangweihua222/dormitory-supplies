<?php

namespace Tests\Feature;

use App\Enums\Identity;
use App\Models\PublicOrderRecord;
use App\Models\Room;
use App\Models\SafetyCheck;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 批次10：入室安全检查（复用 safety_checks）+ 公共秩序（每日6点定时生成）。
 */
class RoomSafetyAndPublicOrderTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function room(): Room
    {
        return Room::create([
            'room_code' => 'RS'.fake()->unique()->numerify('####'),
            'room_no' => 'RS'.fake()->unique()->numerify('###'),
            'type' => 'dorm', 'beds' => 4,
        ]);
    }

    // ---------- 入室安全检查 ----------

    public function test_room_safety_store_with_new_fields_and_room_list(): void
    {
        $admin = $this->adminUser();
        $room = $this->room();

        $payload = [
            'category' => 'dorm_fire',
            'check_date' => '2026-12-16',
            'room_id' => $room->id,
            'inspector_ids' => [$admin->id],
            'private_wiring' => true,
            'strip_overload' => false,
            'high_wattage' => true,
            'other_appliance' => true,
            'power_off' => false,
            'trash_at_door' => false,
            'smoke_blocked' => true,
            'result' => 'abnormal',
            'rectify' => 'pending',
            'remark' => '存放杂物',
            'rectify_measure' => '限期清理并复查',
            'images' => [],
        ];
        $res = $this->actingAs($admin)->postJson('/api/safety-checks', $payload);
        $res->assertOk()->assertJsonPath('code', 0);
        $id = $res->json('data.id');

        // 7 个勾选项必须全部落库（rules() 漏声明会令 validate() 丢弃字段）
        $this->assertDatabaseHas('safety_checks', [
            'id' => $id,
            'private_wiring' => 1,
            'strip_overload' => 0,
            'high_wattage' => 1,
            'other_appliance' => 1,
            'power_off' => 0,
            'trash_at_door' => 0,
            'smoke_blocked' => 1,
            'rectify' => 'pending',
            'rectify_measure' => '限期清理并复查',
        ]);

        // 房间维度列表只返回该房间记录，含新字段
        $list = $this->actingAs($admin)->getJson("/api/room-safety/checks?room_id={$room->id}");
        $list->assertOk()->assertJsonPath('code', 0);
        $this->assertCount(1, $list->json('data.list'));
        $this->assertSame('限期清理并复查', $list->json('data.list.0.rectify_measure'));
        $this->assertTrue($list->json('data.list.0.other_appliance'));
        $this->assertTrue($list->json('data.list.0.high_wattage'));
        $this->assertTrue($list->json('data.list.0.fire_items.private_wiring.value'));
        $this->assertFalse($list->json('data.list.0.fire_items.strip_overload.value'));
        $this->assertTrue($list->json('data.list.0.fire_items.smoke_blocked.value'));

        // 详情：编辑弹窗据此回显，7 个勾选项 + 状态必须完整
        $show = $this->actingAs($admin)->getJson("/api/room-safety/checks/{$id}");
        $show->assertOk()->assertJsonPath('data.id', $id);
        $this->assertTrue($show->json('data.high_wattage'));
        $this->assertTrue($show->json('data.other_appliance'));
        $this->assertTrue($show->json('data.fire_items.private_wiring.value'));
        $this->assertTrue($show->json('data.fire_items.power_off.value') === false);
        $this->assertSame('pending', $show->json('data.rectify'));

        // 关键词 + 状态筛选
        $this->actingAs($admin)->getJson("/api/room-safety/checks?room_id={$room->id}&keyword=杂物")
            ->assertOk();
        $pending = $this->actingAs($admin)->getJson("/api/room-safety/checks?room_id={$room->id}&rectify=pending");
        $this->assertCount(1, $pending->json('data.list'));
    }

    public function test_rectify_label_is_changed_to_yi_zheng_gai(): void
    {
        $admin = $this->adminUser();
        $room = $this->room();
        SafetyCheck::create([
            'category' => 'dorm_fire', 'check_date' => '2026-12-16', 'room_id' => $room->id,
            'inspector_ids' => [$admin->id], 'result' => 'abnormal', 'rectify' => 'done',
        ]);
        $list = $this->actingAs($admin)->getJson("/api/room-safety/checks?room_id={$room->id}");
        $this->assertSame('已整改', $list->json('data.list.0.rectify_label'));
    }

    public function test_room_checks_export_returns_xlsx_and_respects_room_and_filters(): void
    {
        $admin = $this->adminUser();
        $room = $this->room();
        $other = $this->room();
        // 目标房间：1 条已整改 + 1 条未整改；另一房间：1 条（不应被导出）
        SafetyCheck::create([
            'category' => 'dorm_fire', 'check_date' => '2026-12-16', 'room_id' => $room->id,
            'inspector_ids' => [$admin->id], 'result' => 'abnormal', 'rectify' => 'done',
            'rectify_measure' => '已清理', 'remark' => '房间A记录',
        ]);
        SafetyCheck::create([
            'category' => 'dorm_fire', 'check_date' => '2026-12-15', 'room_id' => $room->id,
            'inspector_ids' => [$admin->id], 'result' => 'abnormal', 'rectify' => 'pending',
            'remark' => '房间A待整改',
        ]);
        SafetyCheck::create([
            'category' => 'dorm_fire', 'check_date' => '2026-12-16', 'room_id' => $other->id,
            'inspector_ids' => [$admin->id], 'result' => 'abnormal', 'rectify' => 'done',
            'remark' => '房间B记录',
        ]);

        // 导出接口返回 xlsx 下载响应
        $res = $this->actingAs($admin)->get("/api/room-safety/checks/export?room_id={$room->id}&room_no=A301");
        $res->assertOk();
        $this->assertStringContainsString('spreadsheetml.sheet', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', $res->headers->get('Content-Disposition'));

        // 解析 xlsx：应含目标房间 2 条，不含另一房间；表头与表格一致
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx').'.xlsx';
        file_put_contents($tmp, $res->getContent());
        $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp);
        $rows = $book->getActiveSheet()->toArray(null, true, true, true);
        $this->assertSame('序号', $rows[1]['A']);
        $this->assertSame('检查日期', $rows[1]['B']);
        $this->assertSame('检查人员', $rows[1]['C']);
        $this->assertSame('采取措施', $rows[1]['E']);
        $this->assertSame('房间卫生等级', $rows[1]['F']);
        $this->assertSame('状态', $rows[1]['G']);
        $this->assertArrayNotHasKey('H', $rows[1]); // 图片列已移除（Excel 显示不出来）
        $this->assertCount(3, $rows); // 表头 + 2 条
        $joined = implode('|', array_map(fn ($r) => implode(',', $r), $rows));
        $this->assertStringContainsString('房间A记录', $joined);
        $this->assertStringNotContainsString('房间B记录', $joined);

        // rectify 筛选：只导未整改那 1 条
        $pending = $this->actingAs($admin)->get("/api/room-safety/checks/export?room_id={$room->id}&rectify=pending");
        $pending->assertOk();
        $ptmp = tempnam(sys_get_temp_dir(), 'xlsx').'.xlsx';
        file_put_contents($ptmp, $pending->getContent());
        $pbook = \PhpOffice\PhpSpreadsheet\IOFactory::load($ptmp);
        $prows = $pbook->getActiveSheet()->toArray(null, true, true, true);
        $this->assertCount(2, $prows); // 表头 + 1 条
        $pjoined = implode('|', array_map(fn ($r) => implode(',', $r), $prows));
        $this->assertStringContainsString('房间A待整改', $pjoined);
        $this->assertStringNotContainsString('房间A记录', $pjoined);
    }

    // ---------- 公共秩序 ----------

    public function test_public_order_scheduled_command_creates_today_without_login(): void
    {
        Carbon::setTestNow('2026-12-16 06:00:00');
        $sec = $this->securityUser();

        $this->artisan('qiantai:generate-public-order-records')->assertSuccessful();
        $res = $this->actingAs($sec)->getJson('/api/public-order/records');
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertCount(1, $res->json('data.list'));
        $this->assertSame('2026-12-16', $res->json('data.list.0.record_date'));
        $this->assertFalse($res->json('data.list.0.morning'));
        $this->assertSame('pending', $res->json('data.list.0.status'));
    }

    public function test_public_order_backfill_two_missed_days_creates_three_records(): void
    {
        // 12-15 定时建 1 条；12-16、12-17 调度未执行；12-18 定时补齐 3 条
        Carbon::setTestNow('2026-12-15 06:00:00');
        $sec = $this->securityUser();
        $this->artisan('qiantai:generate-public-order-records')->assertSuccessful();
        $this->assertSame(1, PublicOrderRecord::where('user_id', $sec->id)->count());

        Carbon::setTestNow('2026-12-18 06:00:00');
        $this->artisan('qiantai:generate-public-order-records')->assertSuccessful();
        $res = $this->actingAs($sec)->getJson('/api/public-order/records');
        $res->assertOk();
        $dates = collect($res->json('data.list'))->pluck('record_date')->sort()->values()->all();
        $this->assertSame(['2026-12-15', '2026-12-16', '2026-12-17', '2026-12-18'], $dates);
        // 补生成的记录全部未勾选
        foreach ($res->json('data.list') as $row) {
            $this->assertFalse($row['morning']);
            $this->assertFalse($row['noon'] ?? false);
            $this->assertFalse($row['evening']);
            $this->assertSame('pending', $row['status']);
        }
    }

    public function test_public_order_all_three_checked_marks_done(): void
    {
        Carbon::setTestNow('2026-12-16 10:00:00');
        $sec = $this->securityUser();
        $this->artisan('qiantai:generate-public-order-records')->assertSuccessful();
        $id = PublicOrderRecord::where('user_id', $sec->id)->value('id');

        $this->actingAs($sec)->putJson("/api/public-order/records/{$id}", ['morning' => true, 'noon' => true])
            ->assertOk()->assertJsonPath('data.status', 'pending');
        $this->actingAs($sec)->putJson("/api/public-order/records/{$id}", ['evening' => true])
            ->assertOk()->assertJsonPath('data.status', 'done')
            ->assertJsonPath('data.status_label', '完成');
    }

    public function test_public_order_security_only_sees_own(): void
    {
        Carbon::setTestNow('2026-12-16 10:00:00');
        $sec1 = $this->securityUser('1001');
        $sec2 = $this->securityUser('1002');
        $this->artisan('qiantai:generate-public-order-records')->assertSuccessful();
        $this->assertSame(2, PublicOrderRecord::count());

        $list = $this->actingAs($sec1)->getJson('/api/public-order/records');
        $this->assertCount(1, $list->json('data.list'));
        $this->assertSame($sec1->id, $list->json('data.list.0.user_id'));
    }

    public function test_public_order_admin_sees_all(): void
    {
        Carbon::setTestNow('2026-12-16 10:00:00');
        $admin = $this->adminUser();
        $sec = $this->securityUser();
        $this->grantMenus($admin, 'public-order');
        $this->artisan('qiantai:generate-public-order-records')->assertSuccessful();

        $list = $this->actingAs($admin)->getJson('/api/public-order/records');
        $list->assertOk();
        $this->assertTrue($list->json('data.0') !== null || count($list->json('data.list')) >= 1);
        $this->assertCount(1, $list->json('data.list'));
    }

    public function test_public_order_pagination_with_page_size(): void
    {
        Carbon::setTestNow('2026-12-16 10:00:00');
        $admin = $this->adminUser();
        $this->grantMenus($admin, 'public-order');
        // 定时任务为 3 个内保各建 1 条，admin 看全部共 3 条
        $this->securityUser('9001');
        $this->securityUser('9002');
        $this->securityUser('9003');
        $this->artisan('qiantai:generate-public-order-records')->assertSuccessful();

        // 传 pageSize=2：第 1 页 2 条，total 仍为 3
        $p1 = $this->actingAs($admin)->getJson('/api/public-order/records?pageSize=2&page=1');
        $p1->assertOk();
        $this->assertCount(2, $p1->json('data.list'));
        $this->assertSame(3, $p1->json('data.total'));

        // 第 2 页剩 1 条
        $p2 = $this->actingAs($admin)->getJson('/api/public-order/records?pageSize=2&page=2');
        $this->assertCount(1, $p2->json('data.list'));
        $this->assertSame(3, $p2->json('data.total'));

        // 不传 pageSize：兼容旧调用，返回全量 3 条
        $all = $this->actingAs($admin)->getJson('/api/public-order/records');
        $this->assertCount(3, $all->json('data.list'));
        $this->assertSame(3, $all->json('data.total'));
    }

    public function test_public_order_command_generates_for_all_security_users_and_is_idempotent(): void
    {
        Carbon::setTestNow('2026-12-16 06:00:00');
        $sec1 = $this->securityUser('9001');
        $sec2 = $this->securityUser('9002');
        $admin = $this->adminUser();

        $this->artisan('qiantai:generate-public-order-records')->assertSuccessful();
        $this->assertSame(2, PublicOrderRecord::count());
        $this->assertSame([$sec1->id, $sec2->id], PublicOrderRecord::orderBy('user_id')->pluck('user_id')->all());
        $this->assertSame(0, PublicOrderRecord::where('user_id', $admin->id)->count());

        $this->artisan('qiantai:generate-public-order-records')->assertSuccessful();
        $this->assertSame(2, PublicOrderRecord::count());
    }

    public function test_public_order_page_visits_never_generate_records(): void
    {
        Carbon::setTestNow('2026-12-16 10:00:00');
        $sec = $this->securityUser();
        $admin = $this->adminUser();
        $this->grantMenus($admin, 'public-order');

        $this->actingAs($sec)->getJson('/api/public-order/records')->assertOk();
        $this->actingAs($admin)->getJson('/api/public-order/records')->assertOk();
        $this->assertSame(0, PublicOrderRecord::count());
    }

    public function test_public_order_command_is_scheduled_daily_at_six(): void
    {
        $events = collect(\Illuminate\Support\Facades\Schedule::events())
            ->filter(fn ($event) => str_contains($event->command, 'qiantai:generate-public-order-records'))
            ->values();

        $this->assertCount(1, $events);
        $this->assertSame('0 6 * * *', $events->first()->expression);
    }

    private function securityUser(string $no = '9001'): User
    {
        $user = User::factory()->create([
            'employee_no' => $no,
            'identity' => Identity::Security,
        ]);
        return $this->grantMenus($user, 'public-order');
    }
}
