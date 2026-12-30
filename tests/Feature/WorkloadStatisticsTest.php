<?php

namespace Tests\Feature;

use App\Models\Accommodation;
use App\Models\AccommodationEvent;
use App\Models\Repair;
use App\Models\Room;
use App\Models\RoomCard;
use App\Models\User;
use App\Models\VisitorRecord;
use App\Models\WorkRecord;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WorkloadStatisticsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function metrics(array $modules): array
    {
        return collect($modules)->keyBy('key')->map(fn ($m) => collect($m['metrics'])->pluck('count', 'key')->all())->all();
    }

    public function test_creating_repair_already_done_counts_my_completion(): void
    {
        Carbon::setTestNow('2026-12-10 18:00:00');
        $me = $this->grantMenus($this->adminUser(), ['repair']);
        $leader = User::factory()->repairFollower()->create(['identity' => \App\Enums\Identity::Supervisor->value]);

        $this->actingAs($me)->postJson('/api/repairs', [
            'report_date' => now()->toDateString(), 'location' => '直接完成', 'category' => 'water',
            'sub_category' => '漏水', 'description' => '新增时直接完成', 'appoint_period' => 'am',
            'is_agree_proxy' => false, 'contact' => '13800000000', 'is_reported_platform' => false,
            'follower_id' => $leader->id, 'repair_status' => 'done',
        ])->assertOk();

        $this->assertDatabaseHas('repairs', ['location' => '直接完成', 'completed_by' => $me->id]);
        $response = $this->actingAs($me)->getJson('/api/me/center')->assertOk();
        $this->assertSame(['followed' => 0, 'completed' => 1], $this->metrics($response->json('data.work.modules'))['repair']);
    }

    public function test_repair_todo_goes_to_reporter_and_current_follower(): void
    {
        $admin = $this->adminUser();
        $leader = User::factory()->repairFollower()->create(['identity' => \App\Enums\Identity::Supervisor->value]);
        $oldFollower = User::factory()->create();
        $newFollower = User::factory()->create();
        $this->grantMenus($admin, ['repair']);
        $payload = [
            'report_date' => now()->toDateString(), 'location' => '派单测试', 'category' => 'water',
            'sub_category' => '漏水', 'description' => '接收人验证', 'appoint_period' => 'am',
            'is_agree_proxy' => false, 'contact' => '13800000000', 'is_reported_platform' => false,
            'follower_id' => $oldFollower->id,
        ];
        $id = $this->actingAs($admin)->postJson('/api/repairs', $payload)->json('data.id');
        $todo = \App\Models\Todo::where('source_type', \App\Models\Repair::class)->where('source_id', $id)->firstOrFail();
        $this->assertEqualsCanonicalizing([$admin->id, $oldFollower->id], $todo->assignees()->pluck('user_id')->all());
        $this->assertNotContains($leader->id, $todo->assignees()->pluck('user_id')->all());

        $this->actingAs($admin)->putJson("/api/repairs/{$id}", array_merge($payload, ['follower_id' => $newFollower->id]))->assertOk();
        $this->assertEqualsCanonicalizing([$admin->id, $newFollower->id], $todo->fresh()->assignees()->pluck('user_id')->all());
    }

    public function test_all_workload_metrics_use_creator_action_and_creation_boundaries(): void
    {
        Carbon::setTestNow('2026-12-10 18:00:00');
        $me = $this->grantMenus($this->staffUser(), ['visitor', 'work-record', 'room', 'card', 'repair']);
        $other = $this->staffUser();

        foreach ([
            ['me', '2026-12-01 00:00:00', '本月一'],
            ['me', '2026-12-10 23:59:59', '本月末'],
            ['other', '2026-12-05 10:00:00', '他人本月'],
            ['me', '2026-11-30 23:59:59', '上月'],
            ['me', '2026-12-11 00:00:00', '未来'],
        ] as [$owner, $time, $name]) {
            $visitor = VisitorRecord::create(['visit_date' => '2026-10-01', 'visit_time' => '09:00', 'visitor_name' => $name, 'created_by' => $owner === 'me' ? $me->id : $other->id]);
            $visitor->forceFill(['created_at' => $time])->save();
            $work = WorkRecord::create(['record_date' => '2026-10-01', 'type' => 'other', 'description' => $name, 'created_by' => $owner === 'me' ? $me->id : $other->id]);
            $work->forceFill(['created_at' => $time])->save();
        }
        VisitorRecord::create(['visit_date' => today(), 'visit_time' => '09:00', 'visitor_name' => '软删', 'created_by' => $me->id])->delete();
        WorkRecord::create(['record_date' => today(), 'type' => 'other', 'description' => '软删', 'created_by' => $me->id])->delete();

        $room = Room::create(['room_code' => '101', 'room_no' => '101', 'type' => 'dorm', 'beds' => 10]);
        foreach ([
            ['arrange_checkin', 'S1', 'me', '2026-12-01 00:00:00'],
            ['arrange_checkin', 'S1', 'me', '2026-12-02 10:00:00'],
            ['arrange_checkin', 'S2', 'other', '2026-12-03 10:00:00'],
            ['arrange_checkin', 'S3', 'me', '2026-11-30 23:59:59'],
            ['checkin_complete', 'S1', 'me', '2026-12-04 10:00:00'],
            ['transfer', 'S1', 'me', '2026-12-04 11:00:00'],
            ['transfer', 'S2', 'me', '2026-12-04 12:00:00'],
            ['checkout', 'S1', 'me', '2026-12-05 10:00:00'],
            ['handover', 'S1', 'me', '2026-12-06 10:00:00'],
            ['handover', 'S2', 'me', '2026-12-06 11:00:00'],
        ] as [$action, $student, $owner, $time]) {
            AccommodationEvent::create(['accommodation_id' => Accommodation::create(['room_id' => $room->id, 'student_no' => $student, 'name' => $student, 'gender' => 'male', 'biz_type' => 'checkin', 'status' => 'living'])->id,
                'action' => $action, 'operator_id' => $owner === 'me' ? $me->id : $other->id, 'student_no' => $student, 'occurred_at' => $time]);
        }

        foreach ([
            ['borrow', 'me', '2026-12-01 00:00:00', '2026-10-01'],
            ['borrow', 'me', '2026-12-10 23:59:59', '2026-10-01'],
            ['resell', 'me', '2026-12-05 10:00:00', '2026-10-01'],
            ['checkout', 'me', '2026-12-05 10:00:00', '2026-10-01'],
            ['borrow', 'other', '2026-12-05 10:00:00', '2026-12-05'],
            ['borrow', 'me', '2026-11-30 23:59:59', '2026-12-05'],
        ] as [$type, $owner, $created, $happened]) {
            $card = RoomCard::create(['type' => $type, 'quantity' => 2, 'is_returned' => false, 'pay_method' => 'wechat', 'card_status' => 'active', 'created_by' => $owner === 'me' ? $me->id : $other->id, 'happened_at' => $happened]);
            $card->forceFill(['created_at' => $created])->save();
        }

        Repair::create(['report_date' => '2026-12-01', 'location' => '101', 'category' => 'water', 'sub_category' => '漏水', 'description' => '跟修', 'follower_id' => $me->id, 'repair_status' => 'pending']);
        Repair::create(['report_date' => '2026-12-10', 'location' => '102', 'category' => 'water', 'sub_category' => '漏水', 'description' => '完成', 'follower_id' => $other->id, 'repair_status' => 'done', 'completed_by' => $me->id, 'completed_at' => '2026-12-09 10:00:00']);
        Repair::create(['report_date' => '2026-12-10', 'location' => '103', 'category' => 'water', 'sub_category' => '漏水', 'description' => '他人', 'follower_id' => $other->id, 'repair_status' => 'done', 'completed_by' => $other->id, 'completed_at' => now()]);
        Repair::create(['report_date' => '2026-11-30', 'location' => '104', 'category' => 'water', 'sub_category' => '漏水', 'description' => '上月', 'follower_id' => $me->id, 'repair_status' => 'pending']);
        Repair::create(['report_date' => '2026-12-10', 'location' => '105', 'category' => 'water', 'sub_category' => '漏水', 'description' => '未来完成', 'follower_id' => $other->id, 'repair_status' => 'done', 'completed_by' => $me->id, 'completed_at' => '2026-12-11 00:00:00']);

        $response = $this->actingAs($me)->getJson('/api/me/center')->assertOk()->assertJsonCount(5, 'data.work.modules');
        $this->assertSame([
            'visitor' => ['count' => 2],
            'work-record' => ['count' => 2],
            'accommodation' => ['arrange_checkin' => 1, 'checkin_complete' => 1, 'transfer' => 2, 'checkout' => 1, 'handover' => 2],
            'card' => ['borrow' => 2, 'resell' => 1],
            'repair' => ['followed' => 1, 'completed' => 1],
        ], $this->metrics($response->json('data.work.modules')));
    }

    public function test_permission_changes_are_realtime_and_dorm_module_uses_room_or_accommodation(): void
    {
        $user = $this->staffUser();
        $user->load('menus');
        $this->assertFalse($user->hasMenu('visitor'));
        $this->actingAs($user)->getJson('/api/me/center')->assertJsonCount(0, 'data.work.modules');

        $this->grantMenus($user, 'visitor');
        $this->assertTrue($user->hasMenu('visitor'), '已加载关系后仍应查询最新权限');
        $this->actingAs($user)->getJson('/api/me/center')->assertJsonCount(1, 'data.work.modules')->assertJsonPath('data.work.modules.0.key', 'visitor');
        $this->actingAs($user)->getJson('/api/visitor-records')->assertOk();

        $this->grantMenus($user, 'room');
        $this->actingAs($user)->getJson('/api/me/center')->assertJsonPath('data.work.modules.1.key', 'accommodation');
        $user->menus()->detach(\App\Models\Menu::where('key', 'room')->value('id'));
        $this->grantMenus($user, 'accommodation');
        $this->actingAs($user)->getJson('/api/me/center')->assertJsonPath('data.work.modules.1.key', 'accommodation');

        $user->menus()->detach(\App\Models\Menu::whereIn('key', ['visitor', 'accommodation'])->pluck('id'));
        $this->actingAs($user)->getJson('/api/me/center')->assertJsonCount(0, 'data.work.modules');
        $this->actingAs($user)->getJson('/api/visitor-records')->assertJsonPath('code', 1002);
    }
}
