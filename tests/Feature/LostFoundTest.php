<?php

namespace Tests\Feature;

use App\Models\LostFound;
use App\Models\Menu;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** 失物招领：拾获/挂失登记，三态流转，图片/导出/个人中心统计。 */
class LostFoundTest extends TestCase
{
    use RefreshDatabase;

    /** 管理员 + 补授 lost-found 菜单（adminUser 的公共字典不含此 key） */
    private function adminWithLostFound(): User
    {
        $admin = $this->adminUser();
        $menu = Menu::updateOrCreate(['key' => 'lost-found'], ['label' => '失物招领', 'sort' => 99]);
        $admin->menus()->syncWithoutDetaching([$menu->id]);

        return $admin->refresh();
    }

    /** 普通用户 + 授 lost-found 菜单 */
    private function userWithLostFound(): User
    {
        $this->seedMenus();
        $menu = Menu::updateOrCreate(['key' => 'lost-found'], ['label' => '失物招领', 'sort' => 99]);
        $user = User::factory()->create();
        $user->menus()->syncWithoutDetaching([$menu->id]);

        return $user->refresh();
    }

    private function payload(array $extra = []): array
    {
        return array_merge([
            'item_date' => '2026-12-18',
            'type' => 'found',
            'item_name' => '黑色双肩包',
            'category' => 'other',
            'location' => '3号楼201',
            'description' => '内有课本和饭卡',
            'contact' => '13800000000',
            'status' => 'pending',
        ], $extra);
    }

    public function test_options_return_dictionaries(): void
    {
        $res = $this->actingAs($this->staffUser())->getJson('/api/lost-founds/options');
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertSame([['value' => 'found', 'label' => '拾获'], ['value' => 'lost', 'label' => '挂失']], $res->json('data.types'));
        $this->assertCount(3, $res->json('data.statuses'));
        $this->assertSame('待认领', $res->json('data.statuses.0.label'));
    }

    public function test_crud_list_and_filters(): void
    {
        $admin = $this->adminWithLostFound();
        $this->actingAs($admin)->postJson('/api/lost-founds', $this->payload())->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($admin)->postJson('/api/lost-founds', $this->payload([
            'type' => 'lost', 'item_name' => '学生证', 'category' => 'cert', 'status' => 'claimed',
            'item_date' => '2026-12-19', 'location' => '图书馆',
        ]))->assertOk();

        $this->assertSame(2, LostFound::count());

        $res = $this->actingAs($admin)->getJson('/api/lost-founds');
        $res->assertOk();
        $this->assertSame(2, $res->json('data.total'));
        // 按 item_date 倒序，12-19 的挂失排在前面
        $this->assertSame('挂失', $res->json('data.list.0.type_label'));
        $this->assertSame('学生证', $res->json('data.list.0.item_name'));
        // reporter 必须是字符串用户名，不能是预加载的用户对象（toArray 用 + 会漏覆盖）
        $this->assertIsString($res->json('data.list.0.reporter'));

        // 各筛选维度
        $this->assertSame(1, $this->actingAs($admin)->getJson('/api/lost-founds?type=lost')->json('data.total'));
        $this->assertSame(1, $this->actingAs($admin)->getJson('/api/lost-founds?status=claimed')->json('data.total'));
        $this->assertSame(1, $this->actingAs($admin)->getJson('/api/lost-founds?category=cert')->json('data.total'));
        $this->assertSame(1, $this->actingAs($admin)->getJson('/api/lost-founds?date=2026-12-18')->json('data.total'));
        $this->assertSame(1, $this->actingAs($admin)->getJson('/api/lost-founds?keyword=学生证')->json('data.total'));

        // 编辑状态流转：待认领 → 已归还
        $id = LostFound::first()->id;
        $edit = $this->actingAs($admin)->putJson("/api/lost-founds/{$id}", $this->payload([
            'status' => 'returned', 'claimant' => '张三', 'claimed_at' => '2026-12-20',
        ]));
        $edit->assertOk()->assertJsonPath('data.status_label', '已归还');
        $this->assertSame('张三', LostFound::find($id)->claimant);

        // 删除
        $this->actingAs($admin)->deleteJson("/api/lost-founds/{$id}")->assertOk();
        $this->assertSame(1, LostFound::count());
    }

    public function test_validation_requires_core_fields(): void
    {
        $admin = $this->adminWithLostFound();
        $this->actingAs($admin)->postJson('/api/lost-founds', ['type' => 'found'])
            ->assertStatus(422);
    }

    public function test_image_upload_and_attachment_sync(): void
    {
        Storage::fake('local');
        $admin = $this->adminWithLostFound();

        $up = $this->actingAs($admin)->post('/api/lost-founds/upload', [
            'file' => UploadedFile::fake()->image('item.jpg', 10, 10),
        ]);
        $up->assertOk();
        $name = $up->json('data.name');
        $this->assertSame("/api/lost-founds/image?name={$name}", $up->json('data.url'));
        Storage::disk('local')->assertExists("lost_found/{$name}");

        // 登记时带图片 → 落 Attachment；列表返回图片 URL
        $res = $this->actingAs($admin)->postJson('/api/lost-founds', $this->payload(['images' => [$name]]));
        $res->assertOk();
        $id = $res->json('data.id');
        $this->assertCount(1, LostFound::find($id)->attachments);
        $this->assertStringContainsString('name='.$name, $res->json('data.images.0'));

        // 图片读取接口
        $this->actingAs($admin)->get("/api/lost-founds/image?name={$name}")->assertOk();
    }

    public function test_export_xlsx_respects_filters_and_permission(): void
    {
        $admin = $this->adminWithLostFound();
        $this->actingAs($admin)->postJson('/api/lost-founds', $this->payload(['item_name' => '钱包', 'type' => 'found']));
        $this->actingAs($admin)->postJson('/api/lost-founds', $this->payload(['item_name' => '耳机', 'type' => 'lost']));

        $res = $this->actingAs($admin)->get('/api/lost-founds/export');
        $res->assertOk();
        $this->assertStringContainsString('spreadsheetml.sheet', $res->headers->get('Content-Type'));
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx').'.xlsx';
        file_put_contents($tmp, $res->getContent());
        $rows = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp)->getActiveSheet()->toArray(null, true, true, true);
        $this->assertSame('序号', $rows[1]['A']);
        $this->assertSame('物品名称', $rows[1]['D']);
        $this->assertCount(3, $rows); // 表头 + 2 条
        $joined = implode('|', array_map(fn ($r) => implode(',', $r), $rows));
        $this->assertStringContainsString('钱包', $joined);
        $this->assertStringContainsString('耳机', $joined);

        // 筛选导出：只 1 条
        $byType = $this->actingAs($admin)->get('/api/lost-founds/export?type=lost');
        $tmp2 = tempnam(sys_get_temp_dir(), 'xlsx').'.xlsx';
        file_put_contents($tmp2, $byType->getContent());
        $rows2 = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp2)->getActiveSheet()->toArray(null, true, true, true);
        $this->assertCount(2, $rows2);

        // 无权限 → 403
        $this->actingAs($this->staffUser())->get('/api/lost-founds/export')->assertStatus(403);
    }

    public function test_permission_is_isolated(): void
    {
        $staff = $this->staffUser();
        $this->actingAs($staff)->getJson('/api/lost-founds')->assertStatus(403);
        $this->actingAs($staff)->postJson('/api/lost-founds', $this->payload())->assertStatus(403);

        $user = $this->userWithLostFound();
        $this->actingAs($user)->getJson('/api/lost-founds')->assertOk();
        $this->actingAs($user)->postJson('/api/lost-founds', $this->payload())->assertOk();
    }

    public function test_personal_center_counts_my_lost_found(): void
    {
        $user = $this->userWithLostFound();
        // 我本月 2 条（reporter_id 自动带当前用户），他人 1 条
        $this->actingAs($user)->postJson('/api/lost-founds', $this->payload(['item_name' => '我的甲']))->assertOk();
        $this->actingAs($user)->postJson('/api/lost-founds', $this->payload(['item_name' => '我的乙']))->assertOk();
        LostFound::create($this->payload(['item_name' => '他人的', 'reporter_id' => $this->staffUser()->id]));

        $res = $this->actingAs($user)->getJson('/api/me/center');
        $res->assertOk();
        $stats = collect($res->json('data.work.statistics'))->keyBy('key');
        $this->assertSame(2, $stats['lost-found']['count']);
        $this->assertSame('失物招领', $stats['lost-found']['label']);
    }
}
