<?php

namespace Tests\Feature;

use App\Models\AccommodationFlow;
use App\Models\Room;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class AccommodationHistoryTest extends TestCase
{
    use RefreshDatabase;

    private function room(string $no): Room
    {
        return Room::create([
            'room_code' => $no, 'room_no' => $no, 'type' => 'dorm', 'beds' => 4,
            'floor' => 3, 'gender' => '男', 'dorm_type' => '学生宿舍',
        ]);
    }

    public function test_history_contains_six_linked_stages_for_one_student(): void
    {
        $admin = $this->grantMenus($this->adminUser(), 'room');
        $r1 = $this->room('301');
        $r2 = $this->room('302');

        $checkin = $this->actingAs($admin)->postJson('/api/accommodation-requests', [
            'type' => 'checkin', 'student_no' => 'S1', 'name' => '全链路学生',
            'gender' => 'male', 'room_id' => $r1->id, 'bed_no' => 1,
        ])->assertOk()->json('data.id');
        $this->actingAs($admin)->postJson("/api/accommodation-requests/{$checkin}/process", [
            'biz_type' => 'checkin', 'room_id' => $r1->id, 'student_no' => 'S1',
            'name' => '全链路学生', 'gender' => 'male', 'bed_no' => 1,
        ])->assertOk()->assertJsonPath('code', 0);

        $transfer = $this->actingAs($admin)->postJson('/api/accommodation-requests', [
            'type' => 'transfer', 'student_no' => 'S1', 'name' => '全链路学生',
            'room_id' => $r2->id, 'bed_no' => 2,
        ])->assertOk()->json('data.id');
        $this->actingAs($admin)->postJson("/api/accommodation-requests/{$transfer}/process", [
            'room_id' => $r2->id, 'bed_no' => 2, 'check_in_at' => now()->toDateString(),
        ])->assertOk()->assertJsonPath('code', 0);

        $checkout = $this->actingAs($admin)->postJson('/api/accommodation-requests', [
            'type' => 'checkout', 'student_no' => 'S1', 'name' => '全链路学生',
        ])->assertOk()->json('data.id');
        $this->actingAs($admin)->postJson("/api/accommodation-requests/{$checkout}/process", [
            'check_out_at' => now()->addDay()->toDateString(),
        ])->assertOk()->assertJsonPath('code', 0);

        $this->assertSame(6, AccommodationFlow::where('student_no', 'S1')->count());
        foreach ([$checkin, $transfer, $checkout] as $requestId) {
            $this->assertDatabaseHas('accommodation_flows', ['request_id' => $requestId, 'stage' => 'pre']);
            $this->assertDatabaseHas('accommodation_flows', ['request_id' => $requestId, 'stage' => 'complete']);
            $pre = AccommodationFlow::where('request_id', $requestId)->where('stage', 'pre')->firstOrFail();
            $this->assertDatabaseHas('accommodation_flows', ['request_id' => $requestId, 'stage' => 'complete', 'source_flow_id' => $pre->id]);
        }

        $history = $this->actingAs($admin)->getJson('/api/accommodation-flows')
            ->assertOk()->assertJsonPath('data.total', 6)->assertJsonCount(6, 'data.list')
            ->assertJsonPath('data.list.0.student_no', 'S1');
        $this->assertSame([
            '办理退宿', '预安排退宿', '办理调宿', '预安排调宿', '办理入住', '预安排入住',
        ], array_column($history->json('data.list'), 'action_label'));

        $this->actingAs($admin)->getJson('/api/accommodation-flows?stage=pre')
            ->assertOk()->assertJsonPath('data.total', 3)->assertJsonCount(3, 'data.list');
        $this->actingAs($admin)->getJson('/api/accommodation-flows?action=transfer&stage=complete')
            ->assertOk()->assertJsonPath('data.total', 1)->assertJsonCount(1, 'data.list')
            ->assertJsonPath('data.list.0.from_room_no', '301');
        $this->actingAs($admin)->getJson('/api/accommodation-flows?type=pre_checkin')
            ->assertOk()->assertJsonPath('data.total', 1)->assertJsonCount(1, 'data.list')
            ->assertJsonPath('data.list.0.action_label', '预安排入住');
        $this->actingAs($admin)->getJson('/api/accommodation-flows?type=complete_checkin')
            ->assertOk()->assertJsonPath('data.total', 1)->assertJsonCount(1, 'data.list')
            ->assertJsonPath('data.list.0.action_label', '办理入住');
        $this->actingAs($admin)->getJson('/api/accommodation-flows?pageSize=2&page=2')
            ->assertOk()->assertJsonPath('data.total', 6)->assertJsonCount(2, 'data.list');
        $this->actingAs($admin)->getJson('/api/accommodation-flows?keyword=不存在')
            ->assertOk()->assertJsonPath('data.total', 0);
    }

    public function test_history_export_contains_six_stage_column_and_long_student_no(): void
    {
        $admin = $this->grantMenus($this->adminUser(), 'room');
        $room = $this->room('301');
        $studentNo = '112026010100234';
        $this->actingAs($admin)->postJson('/api/accommodation-requests', [
            'type' => 'checkin', 'student_no' => $studentNo, 'name' => '导出学生',
            'gender' => 'male', 'room_id' => $room->id,
        ])->assertOk();

        $response = $this->actingAs($admin)->get('/api/accommodation-flows/export')->assertOk();
        $tmp = tempnam(sys_get_temp_dir(), 'history').'.xlsx';
        file_put_contents($tmp, $response->getContent());
        $sheet = IOFactory::load($tmp)->getActiveSheet();
        $this->assertSame('住宿历史', $sheet->getTitle());
        $this->assertSame('业务环节', $sheet->getCell('D1')->getValue());
        $this->assertSame('预安排入住', $sheet->getCell('D2')->getValue());
        $this->assertSame($studentNo, $sheet->getCell('B2')->getValue());
        @unlink($tmp);
    }
}
