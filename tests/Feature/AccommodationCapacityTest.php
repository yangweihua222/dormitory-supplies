<?php

namespace Tests\Feature;

use App\Enums\AccommodationStatus;
use App\Models\Accommodation;
use App\Models\Room;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 住宿容量上限（需求 §5.2）：房间床位数 = 可住人数上限，
 * 入住 / 调宿 / 编辑换房 都不得突破上限。
 */
class AccommodationCapacityTest extends TestCase
{
    use RefreshDatabase;

    /** 造一个 4 床位的宿舍 */
    private function dorm(int $beds = 4): Room
    {
        return Room::create([
            'room_code' => 'A'.random_int(1000, 9999),
            'room_no' => '101',
            'type' => 'dorm',
            'beds' => $beds,
        ]);
    }

    private function checkin(Room $room, string $no, string $biz = 'checkin', ?int $sourceId = null)
    {
        return $this->postJson('/api/accommodations', array_filter([
            'room_id' => $room->id,
            'student_no' => $no,
            'name' => '学生'.$no,
            'gender' => 'male',
            'biz_type' => $biz,
            'check_in_at' => '2026-10-23',
            'source_id' => $sourceId,
        ]));
    }

    /** 床位住满后，第 5 个人不能再入住 */
    public function test_checkin_rejected_when_room_is_full(): void
    {
        $room = $this->dorm(4);
        $admin = $this->adminUser();

        foreach (['S1', 'S2', 'S3', 'S4'] as $no) {
            $this->actingAs($admin)->checkin($room, $no)->assertOk();
        }

        $res = $this->actingAs($admin)->checkin($room, 'S5');

        $res->assertStatus(422)
            ->assertJsonPath('data.errors.room_id.0', '房间 101 床位已满（4/4 人），无法办理入住');
        $this->assertSame(4, Accommodation::where('room_id', $room->id)->where('status', 'living')->count(),
            '超员入住被拒后不应留下记录');
    }

    /** 还有空位时正常入住 */
    public function test_checkin_allowed_when_room_has_vacancy(): void
    {
        $room = $this->dorm(4);
        $admin = $this->adminUser();

        $this->actingAs($admin)->checkin($room, 'S1')->assertOk();
        $this->actingAs($admin)->checkin($room, 'S2')->assertOk()->assertJsonPath('code', 0);

        $this->assertSame(2, $room->fresh()->livingCount());
    }

    /** 调宿到已满房间同样被拒 */
    public function test_transfer_to_full_room_rejected(): void
    {
        $from = $this->dorm(4);
        $to = $this->dorm(1);
        $admin = $this->adminUser();

        $this->actingAs($admin)->checkin($from, 'S1')->assertOk();
        $this->actingAs($admin)->checkin($to, 'T1')->assertOk();

        $source = Accommodation::where('room_id', $from->id)->first();

        $res = $this->actingAs($admin)->postJson('/api/accommodations', [
            'room_id' => $to->id,
            'student_no' => 'S1',
            'name' => '学生S1',
            'gender' => 'male',
            'biz_type' => 'transfer',
            'check_in_at' => '2026-10-23',
            'source_id' => $source->id,
        ]);

        $res->assertStatus(422)
            ->assertJsonPath('data.errors.room_id.0', '房间 101 床位已满（1/1 人），无法办理入住');
        $this->assertSame(AccommodationStatus::LIVING, $source->fresh()->status,
            '调宿失败后原在住记录不应被置为搬出');
    }

    /** 编辑在住记录换到满员房间被拒 */
    public function test_update_living_record_to_full_room_rejected(): void
    {
        $from = $this->dorm(4);
        $to = $this->dorm(1);
        $admin = $this->adminUser();

        $this->actingAs($admin)->checkin($from, 'S1')->assertOk();
        $this->actingAs($admin)->checkin($to, 'T1')->assertOk();

        $record = Accommodation::where('room_id', $from->id)->first();

        $res = $this->actingAs($admin)->putJson('/api/accommodations/'.$record->id, [
            'room_id' => $to->id,
            'student_no' => 'S1',
            'name' => '学生S1',
            'gender' => 'male',
            'biz_type' => 'checkin',
            'check_in_at' => '2026-10-23',
        ]);

        $res->assertStatus(422)->assertJsonPath('data.errors.room_id.0', '房间 101 床位已满（1/1 人），无法办理入住');
        $this->assertSame($from->id, $record->fresh()->room_id);
    }

    /** 编辑自身（不换房）不应被自己的占用数误判为满员 */
    public function test_update_same_room_not_blocked_by_own_record(): void
    {
        $room = $this->dorm(1);
        $admin = $this->adminUser();

        $this->actingAs($admin)->checkin($room, 'S1')->assertOk();
        $record = Accommodation::where('room_id', $room->id)->first();

        $res = $this->actingAs($admin)->putJson('/api/accommodations/'.$record->id, [
            'room_id' => $room->id,
            'student_no' => 'S1',
            'name' => '改名后',
            'gender' => 'female',
            'biz_type' => 'checkin',
            'check_in_at' => '2026-10-23',
        ]);

        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('改名后', $record->fresh()->name);
    }

    /** 未设床位数的房间不允许入住 */
    public function test_checkin_rejected_when_room_has_no_beds(): void
    {
        $room = $this->dorm(0);
        $admin = $this->adminUser();

        $this->actingAs($admin)->checkin($room, 'S1')
            ->assertStatus(422)
            ->assertJsonPath('data.errors.room_id.0', '房间 101 未设置床位数，无法办理入住');
    }

    /** 退宿释放床位后，该房间可再次入住 */
    public function test_checkout_frees_a_bed(): void
    {
        $room = $this->dorm(1);
        $admin = $this->adminUser();

        $this->actingAs($admin)->checkin($room, 'S1')->assertOk();
        $record = Accommodation::where('room_id', $room->id)->first();

        $this->actingAs($admin)->postJson('/api/accommodations', [
            'room_id' => $room->id,
            'student_no' => 'S1',
            'name' => '学生S1',
            'gender' => 'male',
            'biz_type' => 'checkout',
            'check_out_at' => '2026-10-23',
            'source_id' => $record->id,
        ])->assertOk();

        $this->actingAs($admin)->checkin($room, 'S2')->assertOk()->assertJsonPath('code', 0);
        $this->assertSame(1, $room->fresh()->livingCount());
    }
}
