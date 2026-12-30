<?php

namespace Tests\Feature;

use App\Models\Menu;
use App\Models\RepairFollow;
use App\Models\User;
use Carbon\Carbon;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 维修跟修：旗杆维护/设施改造，检修时间自动 + 菜单权限 + 分类字段 */
class RepairFollowTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function adminWithMenu(): User
    {
        $admin = $this->adminUser();
        $menu = Menu::updateOrCreate(['key' => 'repair-follow'], ['label' => '维修跟修', 'sort' => 27]);
        $admin->menus()->syncWithoutDetaching([$menu->id]);

        return $admin->refresh();
    }

    public function test_store_pole_auto_check_at_and_fields(): void
    {
        Carbon::setTestNow('2026-12-20 15:30:00');
        $admin = $this->adminWithMenu();

        $res = $this->actingAs($admin)->postJson('/api/repair-follows', [
            'type' => 'pole', 'maintain_content' => '更换旗杆绳索',
            'maintain_unit' => '后勤处', 'maintain_cost' => '1200.50', 'status' => 'pending',
        ]);
        $res->assertOk()->assertJsonPath('code', 0);
        $data = $res->json('data');

        $this->assertSame('2026-12-20 15:30:00', $data['check_at']);
        $this->assertSame('旗杆维护', $data['type_label']);
        $this->assertSame('未完成', $data['status_label']);
        $this->assertSame($admin->username, $data['reporter']);
        $this->assertDatabaseHas('repair_follows', [
            'type' => 'pole', 'maintain_unit' => '后勤处', 'status' => 'pending',
            'reporter_id' => $admin->id,
        ]);
    }

    public function test_store_facility_fields(): void
    {
        $admin = $this->adminWithMenu();

        $res = $this->actingAs($admin)->postJson('/api/repair-follows', [
            'type' => 'facility', 'location' => '305', 'problem_desc' => '墙面渗水',
            'submitted' => 'yes', 'approved' => 'no', 'status' => 'done',
        ]);
        $res->assertOk()->assertJsonPath('code', 0);
        $data = $res->json('data');

        $this->assertSame('设施改造', $data['type_label']);
        $this->assertSame('305', $data['location']);
        $this->assertSame('yes', $data['submitted']);
        $this->assertSame('no', $data['approved']);
        $this->assertSame('已完成', $data['status_label']);
    }

    public function test_type_and_status_are_required(): void
    {
        $admin = $this->adminWithMenu();

        $res = $this->actingAs($admin)->postJson('/api/repair-follows', [
            'maintain_content' => '缺类型缺状态',
        ]);
        $res->assertStatus(422)->assertJsonPath('code', 2001);
        $this->assertDatabaseMissing('repair_follows', ['maintain_content' => '缺类型缺状态']);
    }

    public function test_index_filters_by_type(): void
    {
        $admin = $this->adminWithMenu();
        RepairFollow::create(['type' => 'pole', 'check_at' => now(), 'status' => 'pending']);
        RepairFollow::create(['type' => 'facility', 'check_at' => now(), 'status' => 'done', 'location' => '307']);

        $res = $this->actingAs($admin)->getJson('/api/repair-follows?type=facility');
        $res->assertOk()->assertJsonPath('code', 0);
        $list = $res->json('data.list');
        $this->assertCount(1, $list);
        $this->assertSame('307', $list[0]['location']);
    }

    public function test_edit_does_not_change_check_at(): void
    {
        Carbon::setTestNow('2026-12-20 10:00:00');
        $admin = $this->adminWithMenu();
        $row = RepairFollow::create(['type' => 'pole', 'check_at' => now(), 'maintain_unit' => '甲', 'status' => 'pending']);

        Carbon::setTestNow('2026-12-20 18:00:00');
        $res = $this->actingAs($admin)->putJson("/api/repair-follows/{$row->id}", [
            'type' => 'pole', 'maintain_unit' => '乙', 'status' => 'done',
        ]);
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('2026-12-20 10:00:00', $row->refresh()->check_at->format('Y-m-d H:i:s'));
        $this->assertSame('乙', $row->maintain_unit);
        $this->assertSame('done', $row->status->value);
    }

    public function test_delete_and_options(): void
    {
        $admin = $this->adminWithMenu();
        $row = RepairFollow::create(['type' => 'pole', 'check_at' => now(), 'status' => 'pending']);

        $res = $this->actingAs($admin)->deleteJson("/api/repair-follows/{$row->id}");
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertSoftDeleted('repair_follows', ['id' => $row->id]);

        $opt = $this->actingAs($admin)->getJson('/api/repair-follows/options');
        $opt->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('旗杆维护', $opt->json('data.types.0.label'));
        $this->assertSame('设施改造', $opt->json('data.types.1.label'));
    }

    public function test_facility_maintenance_menu_can_access_shared_follow_api(): void
    {
        $staff = $this->grantMenus($this->staffUser(), 'facility-maintenance');

        $this->actingAs($staff)->getJson('/api/repair-follows')
            ->assertOk()->assertJsonPath('code', 0);
    }

    public function test_staff_only_sees_last_three_days_in_list_and_export(): void
    {
        Carbon::setTestNow('2026-12-20 12:00:00');
        $staff = $this->grantMenus($this->staffUser(), 'repair-follow');
        $old = RepairFollow::create([
            'type' => 'pole', 'check_at' => '2026-12-17 23:59:59', 'status' => 'pending', 'remark' => '历史记录',
        ]);
        $boundary = RepairFollow::create([
            'type' => 'pole', 'check_at' => '2026-12-18 00:00:00', 'status' => 'pending', 'remark' => '三天内记录',
        ]);

        $res = $this->actingAs($staff)->getJson('/api/repair-follows');
        $res->assertOk()->assertJsonPath('code', 0);
        $ids = array_column($res->json('data.list'), 'id');
        $this->assertContains($boundary->id, $ids);
        $this->assertNotContains($old->id, $ids);

        $export = $this->actingAs($staff)->get('/api/repair-follows/export');
        $export->assertOk();
        $base = $export->baseResponse ?? $export;
        $tmp = tempnam(sys_get_temp_dir(), 'repair-follow-xlsx').'.xlsx';
        file_put_contents($tmp, (string) $base->getContent());
        $text = collect(IOFactory::load($tmp)->getActiveSheet()->toArray())->flatten()->implode(' | ');
        $this->assertStringContainsString('三天内记录', $text);
        $this->assertStringNotContainsString('历史记录', $text);
    }

    public function test_supervisor_and_admin_see_all_history(): void
    {
        Carbon::setTestNow('2026-12-20 12:00:00');
        $old = RepairFollow::create([
            'type' => 'pole', 'check_at' => '2026-01-01 09:00:00', 'status' => 'pending',
        ]);
        $users = [
            $this->grantMenus(User::factory()->supervisor()->create(), 'repair-follow'),
            $this->adminWithMenu(),
        ];

        foreach ($users as $user) {
            $res = $this->actingAs($user)->getJson('/api/repair-follows');
            $res->assertOk()->assertJsonPath('code', 0);
            $this->assertContains($old->id, array_column($res->json('data.list'), 'id'));
        }
    }

    public function test_staff_without_menu_is_forbidden(): void
    {
        $staff = $this->staffUser();
        $this->actingAs($staff)->getJson('/api/repair-follows')->assertStatus(403);
    }
}
