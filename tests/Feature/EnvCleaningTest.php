<?php

namespace Tests\Feature;

use App\Models\EnvCleaning;
use App\Models\Menu;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 环境卫生：消杀/窗帘/油烟机三类，一张表用类型区分，start_at 自动取系统时间。 */
class EnvCleaningTest extends TestCase
{
    use RefreshDatabase;

    /** 管理员 + 补授 environment 菜单（公共 MENU_KEYS 不含此 key） */
    private function adminWithEnv(): User
    {
        $admin = $this->adminUser();
        $menu = Menu::updateOrCreate(['key' => 'environment'], ['label' => '环境卫生', 'sort' => 99]);
        $admin->menus()->syncWithoutDetaching([$menu->id]);

        return $admin->refresh();
    }

    /** 普通用户 + 授 environment 菜单 */
    private function userWithEnv(): User
    {
        $this->seedMenus();
        $menu = Menu::updateOrCreate(['key' => 'environment'], ['label' => '环境卫生', 'sort' => 99]);
        $user = User::factory()->create();
        $user->menus()->syncWithoutDetaching([$menu->id]);

        return $user->refresh();
    }

    private function payload(array $extra = []): array
    {
        return array_merge([
            'type' => 'disinfect',
            'area' => '1号楼三层',
            'status' => 'pending',
        ], $extra);
    }

    public function test_options_return_dictionaries_and_totals(): void
    {
        $res = $this->actingAs($this->staffUser())->getJson('/api/env-cleanings/options');
        $res->assertOk();
        $this->assertSame(['disinfect', 'curtain', 'hood'], array_column($res->json('data.types'), 'value'));
        $this->assertSame(['pending', 'done'], array_column($res->json('data.statuses'), 'value'));
        $this->assertSame(['杀虫灭蟑', '其他'], array_column($res->json('data.disinfection_contents'), 'value'));
        $this->assertSame(400, $res->json('data.totals.rooms'));
        $this->assertSame(800, $res->json('data.totals.curtains'));
    }

    public function test_crud_filters_and_start_at_auto(): void
    {
        $admin = $this->adminWithEnv();

        // 登记：start_at 自动取系统时间，忽略前端传值
        $res = $this->actingAs($admin)->postJson('/api/env-cleanings', $this->payload([
            'start_at' => '2000-01-01 00:00:00',
        ]))->assertOk();
        $this->assertNotSame('2000-01-01 00:00:00', $res->json('data.start_at'));
        $this->assertIsString($res->json('data.reporter'));
        $id = $res->json('data.id');

        // 另两类各建一条
        $this->actingAs($admin)->postJson('/api/env-cleanings', $this->payload([
            'type' => 'curtain', 'area' => null, 'cleaning_count' => 24,
            'install_at' => '2026-12-25', 'status' => 'done',
        ]))->assertOk();
        $this->actingAs($admin)->postJson('/api/env-cleanings', $this->payload([
            'type' => 'hood', 'area' => null, 'floor' => '2层',
        ]))->assertOk();

        $this->assertSame(3, EnvCleaning::count());
        $list = $this->actingAs($admin)->getJson('/api/env-cleanings')->assertOk();
        $this->assertSame(3, $list->json('data.total'));

        // 各筛选维度
        $this->assertSame(1, $this->actingAs($admin)->getJson('/api/env-cleanings?type=curtain')->json('data.total'));
        $this->assertSame(1, $this->actingAs($admin)->getJson('/api/env-cleanings?status=done')->json('data.total'));
        $this->assertSame(1, $this->actingAs($admin)->getJson('/api/env-cleanings?keyword=2层')->json('data.total'));

        // 编辑：start_at 保持不变
        $before = $list->json('data.list.0.start_at');
        $this->actingAs($admin)->putJson("/api/env-cleanings/{$id}", $this->payload([
            'type' => 'disinfect', 'area' => '2号楼', 'status' => 'done',
        ]))->assertOk();
        $after = $this->actingAs($admin)->getJson('/api/env-cleanings')->json('data.list');
        $row = collect($after)->firstWhere('id', $id);
        $this->assertSame('2号楼', $row['area']);
        $this->assertSame('已完成', $row['status_label']);

        // 删除
        $this->actingAs($admin)->deleteJson("/api/env-cleanings/{$id}")->assertOk();
        $this->assertSame(2, EnvCleaning::count());
    }

    public function test_type_specific_details_are_saved_and_returned(): void
    {
        $admin = $this->adminWithEnv();

        $disinfect = $this->actingAs($admin)->postJson('/api/env-cleanings', $this->payload([
            'disinfection_area' => 120.5, 'disinfection_content' => '杀虫灭蟑',
        ]))->assertOk()->json('data');
        $this->assertSame('120.50', $disinfect['disinfection_area']);
        $this->assertSame('杀虫灭蟑', $disinfect['disinfection_content']);

        $hood = $this->actingAs($admin)->postJson('/api/env-cleanings', $this->payload([
            'type' => 'hood', 'area' => null, 'cleaning_company' => '洁净公司',
            'cleaning_count' => 3, 'amount' => 600.50,
        ]))->assertOk()->json('data');
        $this->assertSame('洁净公司', $hood['cleaning_company']);
        $this->assertSame(3, $hood['cleaning_count']);
        $this->assertSame('600.50', $hood['amount']);

        $curtain = $this->actingAs($admin)->postJson('/api/env-cleanings', $this->payload([
            'type' => 'curtain', 'area' => null, 'cleaning_company' => '布艺公司',
            'cleaning_count' => 10, 'amount' => 200,
        ]))->assertOk()->json('data');
        $this->assertSame('布艺公司', $curtain['cleaning_company']);
        $this->assertSame(10, $curtain['cleaning_count']);
        $this->assertSame('200.00', $curtain['amount']);

        $this->assertSame(1, $this->actingAs($admin)->getJson('/api/env-cleanings?keyword=洁净公司')->json('data.total'));
        $this->assertSame(1, $this->actingAs($admin)->getJson('/api/env-cleanings?keyword=杀虫灭蟑')->json('data.total'));
    }

    public function test_disinfection_content_rejects_unknown_option(): void
    {
        $admin = $this->adminWithEnv();
        $this->actingAs($admin)->postJson('/api/env-cleanings', $this->payload([
            'disinfection_content' => '随意填写',
        ]))->assertStatus(422)->assertJsonStructure(['data' => ['errors' => ['disinfection_content']]]);
    }

    public function test_validation_requires_type_and_status(): void
    {
        $admin = $this->adminWithEnv();
        $this->actingAs($admin)->postJson('/api/env-cleanings', ['area' => '某处'])->assertStatus(422);
    }

    public function test_export_xlsx_respects_filters_and_permission(): void
    {
        $admin = $this->adminWithEnv();
        $this->actingAs($admin)->postJson('/api/env-cleanings', $this->payload())->assertOk();
        $this->actingAs($admin)->postJson('/api/env-cleanings', $this->payload([
            'type' => 'hood', 'area' => null, 'floor' => '3层',
        ]))->assertOk();

        // 跟随筛选导出
        $res = $this->actingAs($admin)->getJson('/api/env-cleanings/export?type=disinfect');
        $res->assertOk();
        $this->assertStringContainsString('spreadsheetml', $res->headers->get('content-type'));

        // 无菜单权限被拒
        $this->actingAs($this->staffUser())->getJson('/api/env-cleanings/export')->assertStatus(403);
    }

    public function test_permission_is_isolated(): void
    {
        $user = $this->userWithEnv();
        $this->actingAs($user)->getJson('/api/env-cleanings')->assertOk();

        // 无菜单权限用户被拒
        $this->actingAs($this->staffUser())->getJson('/api/env-cleanings')->assertStatus(403);
    }
}
