<?php

namespace Tests\Feature;

use App\Enums\Identity;
use App\Models\Accommodation;
use App\Models\AccommodationEvent;
use App\Models\AccommodationFlow;
use App\Models\Room;
use App\Models\RoomCleaning;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 退宿/调宿计划任务化 + 房间保洁拍照闭环。
 */
class ScheduledAccommodationAndCleaningTest extends TestCase
{
    use RefreshDatabase;

    private function room(string $no, int $beds = 4): Room
    {
        return Room::create([
            'room_code' => $no, 'room_no' => $no, 'type' => 'dorm', 'beds' => $beds,
            'floor' => 3, 'gender' => '男', 'dorm_type' => '学生宿舍',
        ]);
    }

    private function living(Room $room, string $studentNo, string $name, ?string $checkOutAt = null): Accommodation
    {
        return Accommodation::create([
            'room_id' => $room->id, 'student_no' => $studentNo, 'name' => $name,
            'gender' => 'male', 'biz_type' => 'checkin', 'status' => 'living',
            'is_procedure_done' => true, 'check_in_at' => '2026-09-01',
            'check_out_at' => $checkOutAt, 'bed_no' => 1,
        ]);
    }

    private function adminWithCleaning(): User
    {
        \App\Models\Menu::updateOrCreate(['key' => 'room-cleaning'], ['label' => '房间保洁', 'sort' => 26]);

        return $this->grantMenus($this->adminUser(), 'room-cleaning');
    }

    public function test_checkout_due_command_finalizes_flow_workload_and_marks_room_vacant(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->adminUser();
        $room = $this->room('301');
        $a = $this->living($room, 'S1', '到期退宿', '2026-12-25');

        // 未到期时不处理
        $a->update(['check_out_at' => '2026-12-26']);
        $this->artisan('qiantai:execute-scheduled-accommodations')->assertExitCode(0);
        $this->assertNull($a->fresh()->checkout_finalized_at);
        $this->assertNull($room->fresh()->last_vacated_at);
        $this->assertDatabaseCount('accommodation_flows', 0);

        // 到期日：定时任务补流水+工作量、打办结标记、房间腾空
        $a->update(['check_out_at' => '2026-12-25', 'created_by_name' => $admin->username]);
        $this->artisan('qiantai:execute-scheduled-accommodations')->assertExitCode(0);
        $this->assertNotNull($a->fresh()->checkout_finalized_at);
        $this->assertDatabaseHas('accommodation_flows', ['accommodation_id' => $a->id, 'action' => 'checkout', 'operator' => '系统定时任务']);
        $this->assertDatabaseHas('accommodation_events', ['accommodation_id' => $a->id, 'action' => 'checkout', 'operator_id' => $admin->id]);
        $this->assertNotNull($room->fresh()->last_vacated_at);

        // 重复执行幂等：不重复写流水/工作量
        $this->artisan('qiantai:execute-scheduled-accommodations')->assertExitCode(0);
        $this->assertSame(1, AccommodationFlow::where('accommodation_id', $a->id)->where('action', 'checkout')->count());
        $this->assertSame(1, AccommodationEvent::where('accommodation_id', $a->id)->where('action', 'checkout')->count());
        // 不新建待办（现有退宿无待办逻辑）
        $this->assertDatabaseCount('todos', 0);
        Carbon::setTestNow();
    }

    public function test_planned_transfer_command_moves_room_when_due(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->adminUser();
        $from = $this->room('401');
        $to = $this->room('402');
        $a = $this->living($from, 'S2', '计划调宿', null);
        $a->update(['created_by_name' => $admin->username]);

        // 登记计划调宿（未来日期）→ 不立即换房、不写工作量，但写预调宿流水
        $res = $this->actingAs($admin)->postJson("/api/accommodations/{$a->id}/transfer", [
            'room_id' => $to->id, 'check_in_at' => '2026-12-25', 'bed_no' => 2,
            'planned_transfer_at' => '2026-12-28',
        ]);
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertSame($from->id, $a->fresh()->room_id);
        $this->assertDatabaseHas('accommodations', ['id' => $a->id, 'planned_room_id' => $to->id, 'planned_bed_no' => 2]);
        $this->assertDatabaseCount('accommodation_flows', 1);
        $this->assertDatabaseHas('accommodation_flows', ['accommodation_id' => $a->id, 'action' => 'transfer', 'stage' => 'pre', 'from_room_no' => '401', 'room_no' => '402']);

        // 未到计划日不执行
        $this->artisan('qiantai:execute-scheduled-accommodations')->assertExitCode(0);
        $this->assertSame($from->id, $a->fresh()->room_id);

        // 到期日执行换房
        Carbon::setTestNow('2026-12-28 10:00:00');
        $this->artisan('qiantai:execute-scheduled-accommodations')->assertExitCode(0);
        $this->assertDatabaseHas('accommodations', [
            'id' => $a->id, 'room_id' => $to->id, 'bed_no' => 2,
            'biz_type' => 'transfer', 'transfer_finalized_at' => now(),
        ]);
        $this->assertNull($a->fresh()->planned_transfer_at);
        $this->assertDatabaseHas('accommodation_flows', ['accommodation_id' => $a->id, 'action' => 'transfer', 'from_room_no' => '401', 'room_no' => '402']);
        $preFlow = AccommodationFlow::where('accommodation_id', $a->id)->where('stage', 'pre')->firstOrFail();
        $this->assertDatabaseHas('accommodation_flows', ['accommodation_id' => $a->id, 'action' => 'transfer', 'stage' => 'complete', 'source_flow_id' => $preFlow->id]);
        $this->assertDatabaseHas('accommodation_events', ['accommodation_id' => $a->id, 'action' => 'transfer', 'operator_id' => $admin->id]);
        $this->assertNotNull($from->fresh()->last_vacated_at); // 原房间腾空触发待保洁
        $this->assertDatabaseCount('todos', 0);
        Carbon::setTestNow();
    }

    public function test_cleaning_grid_needs_cleaning_only_for_all_vacated_uncleaned_rooms(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->adminWithCleaning();
        $rVacated = $this->room('501');
        $rAlwaysEmpty = $this->room('502');
        $rStillLiving = $this->room('503');
        $rCleaned = $this->room('504');

        // 全员退宿（人工按到期日办理）
        $a1 = $this->living($rVacated, 'S3', '退宿学生');
        $this->actingAs($admin)->postJson("/api/accommodations/{$a1->id}/checkout", [
            'check_out_at' => '2026-12-25',
        ])->assertOk();
        // 另住一人的房间仍有在住
        $this->living($rStillLiving, 'S4', '在住学生');
        // 已退宿且已拍照保洁
        $a2 = $this->living($rCleaned, 'S5', '已保洁学生');
        $this->actingAs($admin)->postJson("/api/accommodations/{$a2->id}/checkout", [
            'check_out_at' => '2026-12-25',
        ])->assertOk();
        RoomCleaning::create([
            'cleaned_at' => now(), 'room_no' => '504', 'room_id' => $rCleaned->id,
            'acceptance' => 'pass', 'status' => 'done', 'photos' => ['a.jpg'],
            'reporter_id' => $admin->id,
        ]);

        $res = $this->actingAs($admin)->getJson('/api/room-cleanings/grid');
        $res->assertOk()->assertJsonPath('data.stats.needs_cleaning', 1);
        $map = collect($res->json('data.rooms'))->keyBy('room_no');
        $this->assertTrue($map['501']['needs_cleaning']);
        $this->assertFalse($map['501']['cleaned']);
        $this->assertFalse($map['502']['needs_cleaning']); // 一直空着
        $this->assertFalse($map['502']['cleaned']);
        $this->assertFalse($map['503']['needs_cleaning']); // 仍有在住
        $this->assertFalse($map['503']['cleaned']);
        $this->assertFalse($map['504']['needs_cleaning']); // 已保洁
        $this->assertTrue($map['504']['cleaned']);
        Carbon::setTestNow();
    }

    public function test_photo_completion_requires_at_least_one_photo_and_clears_need(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->adminWithCleaning();
        $room = $this->room('601');
        $a = $this->living($room, 'S6', '拍照保洁');
        $this->actingAs($admin)->postJson("/api/accommodations/{$a->id}/checkout", [
            'check_out_at' => '2026-12-25',
        ])->assertOk();

        // 空照片被拒
        $this->actingAs($admin)->postJson('/api/room-cleanings/photo', [
            'room_id' => $room->id, 'photos' => [],
        ])->assertStatus(422);

        // 上传一张真实 PNG 并拍照完成
        Storage::fake('local');
        $upload = $this->actingAs($admin)->post('/api/room-cleanings/upload', [
            'file' => UploadedFile::fake()->image('clean.png'),
        ])->assertOk()->assertJsonPath('code', 0);
        $name = $upload->json('data.name');
        Storage::disk('local')->assertExists("room_cleaning/{$name}");

        $done = $this->actingAs($admin)->postJson('/api/room-cleanings/photo', [
            'room_id' => $room->id, 'photos' => [$name],
        ])->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('pass', $done->json('data.acceptance'));
        $this->assertSame('done', $done->json('data.status'));

        // 图标消失
        $this->actingAs($admin)->getJson('/api/room-cleanings/grid')
            ->assertJsonPath('data.stats.needs_cleaning', 0);
        Carbon::setTestNow();
    }

    public function test_manual_checkout_before_due_still_triggers_cleaning_when_expired(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->adminWithCleaning();
        $room = $this->room('701');
        $a = $this->living($room, 'S7', '未来退宿');
        // 人工登记未来退宿时间（立即写流水工作量，打办结标记）
        $this->actingAs($admin)
            ->postJson("/api/accommodations/{$a->id}/checkout", ['check_out_at' => '2026-12-28'])
            ->assertOk();
        $this->assertNull($room->fresh()->last_vacated_at); // 尚未到期，房间仍占床

        // 到期日定时任务同步腾空状态 → 图标出现
        Carbon::setTestNow('2026-12-28 10:00:00');
        $this->artisan('qiantai:execute-scheduled-accommodations')->assertExitCode(0);
        $this->assertNotNull($room->fresh()->last_vacated_at);
        $this->actingAs($admin)
            ->getJson('/api/room-cleanings/grid')->assertJsonPath('data.stats.needs_cleaning', 1);
        Carbon::setTestNow();
    }
}
