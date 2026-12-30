<?php

namespace Tests\Feature;

use App\Models\Menu;
use App\Models\Room;
use App\Models\SafetyCheck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 检查问题清单及整改：全院未整改汇总（只读，独立权限 inspection-rectify）。
 */
class InspectionRectifyTest extends TestCase
{
    use RefreshDatabase;

    private function room(): Room
    {
        return Room::create([
            'room_code' => 'IR'.fake()->unique()->numerify('####'),
            'room_no' => 'IR'.fake()->unique()->numerify('###'),
            'type' => 'dorm', 'beds' => 4,
        ]);
    }

    private function check(Room $room, ?string $rectify, string $result = 'abnormal', array $extra = []): SafetyCheck
    {
        return SafetyCheck::create(array_merge([
            'category' => 'dorm_fire',
            'check_date' => '2026-12-18',
            'room_id' => $room->id,
            'inspector_ids' => [],
            'result' => $result,
            'rectify' => $rectify,
            'remark' => '存放杂物',
            'rectify_measure' => '限期清理并复查',
        ], $extra));
    }

    /** 单独给普通用户授予 inspection-rectify 菜单（它不在测试公共 MENU_KEYS 字典里） */
    private function userWithRectifyMenu(): User
    {
        $this->seedMenus();
        $menu = Menu::updateOrCreate(['key' => 'inspection-rectify'], ['label' => '检查问题清单及整改', 'sort' => 99]);
        $user = User::factory()->create();
        $user->menus()->syncWithoutDetaching([$menu->id]);

        return $user->refresh();
    }

    /** 管理员 + 补授 inspection-rectify 菜单（adminUser 的公共字典不含此 key） */
    private function adminWithRectify(): User
    {
        $admin = $this->adminUser();
        $menu = Menu::updateOrCreate(['key' => 'inspection-rectify'], ['label' => '检查问题清单及整改', 'sort' => 99]);
        $admin->menus()->syncWithoutDetaching([$menu->id]);

        return $admin->refresh();
    }

    public function test_list_defaults_to_pending_and_excludes_done_normal_and_events(): void
    {
        $admin = $this->adminWithRectify();
        $roomA = $this->room();
        $roomB = $this->room();

        $pending = $this->check($roomA, 'pending', 'abnormal', ['remark' => '私拉电线未处理', 'inspector_ids' => [$admin->id]]);
        $done = $this->check($roomA, 'done', 'abnormal', ['inspector_ids' => [$admin->id]]);
        $normal = $this->check($roomB, null, 'normal', ['inspector_ids' => [$admin->id]]); // 正常记录无整改状态
        $event = SafetyCheck::create([                            // 事件类，不属于入室检查
            'category' => 'public_order', 'check_date' => '2026-12-18',
            'event_desc' => '纠纷', 'event_time' => now(),
            'result' => 'abnormal', 'rectify' => 'pending',
        ]);

        // 默认只看未整改
        $res = $this->actingAs($admin)->getJson('/api/inspection-rectify');
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertSame(1, $res->json('data.total'));
        $this->assertSame($pending->id, $res->json('data.list.0.id'));
        $this->assertSame('未整改', $res->json('data.list.0.rectify_label'));

        // 切已整改
        $doneRes = $this->actingAs($admin)->getJson('/api/inspection-rectify?rectify=done');
        $doneRes->assertOk();
        $this->assertSame(1, $doneRes->json('data.total'));
        $this->assertSame($done->id, $doneRes->json('data.list.0.id'));

        // 传空串 = 全部状态（仍只含 abnormal 检查类）
        $allRes = $this->actingAs($admin)->getJson('/api/inspection-rectify?rectify=');
        $this->assertSame(2, $allRes->json('data.total'));
    }

    public function test_list_filters_by_room_date_and_keyword(): void
    {
        $admin = $this->adminWithRectify();
        $roomA = $this->room();
        $roomB = $this->room();
        $this->check($roomA, 'pending', 'abnormal', ['check_date' => '2026-12-18', 'remark' => '门口堆杂物', 'inspector_ids' => [$admin->id]]);
        $this->check($roomB, 'pending', 'abnormal', ['check_date' => '2026-12-19', 'remark' => '插线板过载', 'inspector_ids' => [$admin->id]]);

        $byRoom = $this->actingAs($admin)->getJson("/api/inspection-rectify?room_id={$roomB->id}");
        $this->assertSame(1, $byRoom->json('data.total'));

        $byDate = $this->actingAs($admin)->getJson('/api/inspection-rectify?date=2026-12-18');
        $this->assertSame(1, $byDate->json('data.total'));

        $byKw = $this->actingAs($admin)->getJson('/api/inspection-rectify?keyword=插线板');
        $this->assertSame(1, $byKw->json('data.total'));
    }

    public function test_show_returns_full_detail(): void
    {
        $admin = $this->adminWithRectify();
        $room = $this->room();
        $check = $this->check($room, 'pending', 'abnormal', ['private_wiring' => true, 'inspector_ids' => [$admin->id]]);

        $res = $this->actingAs($admin)->getJson("/api/inspection-rectify/{$check->id}");
        $res->assertOk()->assertJsonPath('data.id', $check->id);
        $this->assertSame('限期清理并复查', $res->json('data.rectify_measure'));
        $this->assertTrue($res->json('data.fire_items.private_wiring.value'));
        $this->assertSame($room->room_no, $res->json('data.room_no'));
    }

    public function test_export_returns_xlsx_and_respects_filters_and_permission(): void
    {
        $admin = $this->adminWithRectify();
        $roomA = $this->room();
        $roomB = $this->room();
        $this->check($roomA, 'pending', 'abnormal', ['remark' => '待整改甲', 'rectify_measure' => '限期清理', 'inspector_ids' => [$admin->id]]);
        $this->check($roomA, 'done', 'abnormal', ['inspector_ids' => [$admin->id]]);
        $this->check($roomB, 'pending', 'abnormal', ['remark' => '待整改乙', 'inspector_ids' => [$admin->id]]);

        // 默认（未整改）导出：含两房间未整改 2 条，不含已整改
        $res = $this->actingAs($admin)->get('/api/inspection-rectify/export');
        $res->assertOk();
        $this->assertStringContainsString('spreadsheetml.sheet', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', $res->headers->get('Content-Disposition'));
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx').'.xlsx';
        file_put_contents($tmp, $res->getContent());
        $rows = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp)->getActiveSheet()->toArray(null, true, true, true);
        $this->assertSame('序号', $rows[1]['A']);
        $this->assertSame('房间号', $rows[1]['B']);
        $this->assertSame('状态', $rows[1]['G']);
        $this->assertCount(3, $rows); // 表头 + 2 条未整改
        $joined = implode('|', array_map(fn ($r) => implode(',', $r), $rows));
        $this->assertStringContainsString('待整改甲', $joined);
        $this->assertStringContainsString('待整改乙', $joined);

        // 房间筛选：只导该房间 1 条
        $byRoom = $this->actingAs($admin)->get("/api/inspection-rectify/export?room_id={$roomA->id}");
        $byRoom->assertOk();
        $rtmp = tempnam(sys_get_temp_dir(), 'xlsx').'.xlsx';
        file_put_contents($rtmp, $byRoom->getContent());
        $rrows = \PhpOffice\PhpSpreadsheet\IOFactory::load($rtmp)->getActiveSheet()->toArray(null, true, true, true);
        $this->assertCount(2, $rrows); // 表头 + 1 条

        // 无权限用户 → 403
        $this->actingAs($this->staffUser())->get('/api/inspection-rectify/export')->assertStatus(403);
    }

    public function test_permission_is_isolated(): void
    {
        $room = $this->room();
        $check = $this->check($room, 'pending');

        // 无任何菜单权限的普通用户 → 403
        $staff = $this->staffUser();
        $this->actingAs($staff)->getJson('/api/inspection-rectify')->assertStatus(403);
        $this->actingAs($staff)->getJson("/api/inspection-rectify/{$check->id}")->assertStatus(403);

        // 授予 inspection-rectify 后 → 列表 200，但不属于本人的记录详情仍不可见
        $user = $this->userWithRectifyMenu();
        $this->actingAs($user)->getJson('/api/inspection-rectify')->assertOk()->assertJsonPath('data.total', 0);
        $this->actingAs($user)->getJson("/api/inspection-rectify/{$check->id}")->assertNotFound();
    }

    public function test_each_user_only_sees_checks_they_participated_in(): void
    {
        $user = $this->userWithRectifyMenu();
        $other = User::factory()->create();
        $room = $this->room();
        $own = $this->check($room, 'pending', 'abnormal', [
            'remark' => '本人检查', 'inspector_ids' => [$other->id, $user->id],
        ]);
        $foreign = $this->check($room, 'pending', 'abnormal', [
            'remark' => '他人检查', 'inspector_ids' => [$other->id],
        ]);

        $this->actingAs($user)->getJson('/api/inspection-rectify')
            ->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.list.0.id', $own->id);
        $this->actingAs($user)->getJson("/api/inspection-rectify/{$own->id}")->assertOk();
        $this->actingAs($user)->getJson("/api/inspection-rectify/{$foreign->id}")->assertNotFound();

        $export = $this->actingAs($user)->get('/api/inspection-rectify/export');
        $export->assertOk();
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx').'.xlsx';
        file_put_contents($tmp, $export->getContent());
        $rows = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp)->getActiveSheet()->toArray(null, true, true, true);
        $joined = implode('|', array_map(fn ($r) => implode(',', $r), $rows));
        $this->assertStringContainsString('本人检查', $joined);
        $this->assertStringNotContainsString('他人检查', $joined);
    }
}
