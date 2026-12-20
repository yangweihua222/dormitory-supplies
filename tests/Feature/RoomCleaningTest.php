<?php

namespace Tests\Feature;

use App\Models\Menu;
use App\Models\RoomCleaning;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 房间保洁：独立表 + 菜单权限 + 保洁时间前端传入 + 验收必选 */
class RoomCleaningTest extends TestCase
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
        $menu = Menu::updateOrCreate(['key' => 'room-cleaning'], ['label' => '房间保洁', 'sort' => 26]);
        $admin->menus()->syncWithoutDetaching([$menu->id]);

        return $admin->refresh();
    }

    public function test_store_uses_provided_cleaned_at_and_defaults_status(): void
    {
        $admin = $this->adminWithMenu();

        $res = $this->actingAs($admin)->postJson('/api/room-cleanings', [
            'cleaned_at' => '2026-12-18 09:15:00', 'room_no' => 'A101',
            'acceptance' => 'pass', 'status' => 'pending', 'remark' => '已清洁',
        ]);
        $res->assertOk()->assertJsonPath('code', 0);
        $data = $res->json('data');

        $this->assertSame('2026-12-18 09:15:00', $data['cleaned_at']);
        $this->assertSame('合格', $data['acceptance_label']);
        $this->assertSame('未完成', $data['status_label']);
        $this->assertDatabaseHas('room_cleanings', [
            'room_no' => 'A101', 'acceptance' => 'pass', 'status' => 'pending',
            'reporter_id' => $admin->id,
        ]);
    }

    public function test_cleaned_at_is_required(): void
    {
        $admin = $this->adminWithMenu();

        $res = $this->actingAs($admin)->postJson('/api/room-cleanings', [
            'room_no' => 'H801', 'acceptance' => 'pass', 'status' => 'pending',
        ]);
        $res->assertStatus(422)->assertJsonPath('code', 2001);
        $this->assertDatabaseMissing('room_cleanings', ['room_no' => 'H801']);
    }

    public function test_acceptance_and_status_are_independent(): void
    {
        $admin = $this->adminWithMenu();

        // 验收=不合格 但状态=已完成，两者互不联动
        $res = $this->actingAs($admin)->postJson('/api/room-cleanings', [
            'cleaned_at' => '2026-12-20 15:30:00',
            'room_no' => 'B202', 'acceptance' => 'fail', 'status' => 'done',
        ]);
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('不合格', $res->json('data.acceptance_label'));
        $this->assertSame('已完成', $res->json('data.status_label'));
    }

    public function test_acceptance_is_required(): void
    {
        $admin = $this->adminWithMenu();

        $res = $this->actingAs($admin)->postJson('/api/room-cleanings', [
            'cleaned_at' => '2026-12-20 15:30:00', 'room_no' => 'C303', 'status' => 'pending',
        ]);
        $res->assertStatus(422)->assertJsonPath('code', 2001);
        $this->assertDatabaseMissing('room_cleanings', ['room_no' => 'C303']);
    }

    public function test_index_filters_by_acceptance_and_room(): void
    {
        $admin = $this->adminWithMenu();
        RoomCleaning::create(['cleaned_at' => now(), 'room_no' => 'D401', 'acceptance' => 'pass', 'status' => 'pending']);
        RoomCleaning::create(['cleaned_at' => now(), 'room_no' => 'E501', 'acceptance' => 'fail', 'status' => 'done']);

        $res = $this->actingAs($admin)->getJson('/api/room-cleanings?acceptance=fail');
        $res->assertOk()->assertJsonPath('code', 0);
        $list = $res->json('data.list');
        $this->assertCount(1, $list);
        $this->assertSame('E501', $list[0]['room_no']);

        $res2 = $this->actingAs($admin)->getJson('/api/room-cleanings?room_no=D4');
        $this->assertCount(1, $res2->json('data.list'));
        $this->assertSame('D401', $res2->json('data.list.0.room_no'));
    }

    public function test_edit_can_change_cleaned_at(): void
    {
        $admin = $this->adminWithMenu();
        $row = RoomCleaning::create(['cleaned_at' => '2026-12-20 10:00:00', 'room_no' => 'F601', 'acceptance' => 'pass', 'status' => 'pending']);

        $res = $this->actingAs($admin)->putJson("/api/room-cleanings/{$row->id}", [
            'cleaned_at' => '2026-12-20 18:45:00', 'room_no' => 'F601',
            'acceptance' => 'fail', 'status' => 'done',
        ]);
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('2026-12-20 18:45:00', $row->refresh()->cleaned_at->format('Y-m-d H:i:s'));
        $this->assertSame('fail', $row->acceptance->value);
        $this->assertSame('done', $row->status->value);
    }

    public function test_delete_and_options(): void
    {
        $admin = $this->adminWithMenu();
        $row = RoomCleaning::create(['cleaned_at' => now(), 'room_no' => 'G701', 'acceptance' => 'pass', 'status' => 'pending']);

        $res = $this->actingAs($admin)->deleteJson("/api/room-cleanings/{$row->id}");
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertSoftDeleted('room_cleanings', ['id' => $row->id]);

        $opt = $this->actingAs($admin)->getJson('/api/room-cleanings/options');
        $opt->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('合格', $opt->json('data.acceptances.0.label'));
        $this->assertSame('未完成', $opt->json('data.statuses.0.label'));
    }

    public function test_staff_without_menu_is_forbidden(): void
    {
        $staff = $this->staffUser();
        $this->actingAs($staff)->getJson('/api/room-cleanings')->assertStatus(403);
    }
}
