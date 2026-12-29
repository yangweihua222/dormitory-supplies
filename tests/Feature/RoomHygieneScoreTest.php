<?php

namespace Tests\Feature;

use App\Models\Room;
use App\Models\SafetyCheck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RoomHygieneScoreTest extends TestCase
{
    use RefreshDatabase;

    private function room(): Room
    {
        return Room::create([
            'room_code' => 'HY'.fake()->unique()->numerify('####'),
            'room_no' => 'HY'.fake()->unique()->numerify('###'),
            'type' => 'dorm', 'beds' => 4,
        ]);
    }

    private function payload(Room $room, User $admin, array $hygiene, string $date = '2026-12-25'): array
    {
        return [
            'category' => 'dorm_fire',
            'check_date' => $date,
            'room_id' => $room->id,
            'inspector_ids' => [$admin->id],
            'result' => 'normal',
            'hygiene_items' => $hygiene,
        ];
    }

    public function test_hygiene_grade_uses_average_and_is_independent_of_result(): void
    {
        $admin = $this->adminUser();
        $room = $this->room();

        // 3 项优秀(4) + 1 项合格(2) → 平均 3.5 → 四舍五入「优秀」，result 仍为 normal（独立不联动待办）
        $hygiene = [
            'floor_clean' => 'excellent',
            'desk_tidy' => 'excellent',
            'bed_tidy' => 'excellent',
            'trash_clean' => 'pass',
        ];
        $res = $this->actingAs($admin)->postJson('/api/safety-checks', $this->payload($room, $admin, $hygiene));
        $res->assertOk()->assertJsonPath('code', 0);
        $id = $res->json('data.id');

        $this->assertDatabaseHas('safety_checks', [
            'id' => $id,
            'hygiene_grade' => 'excellent',
            'result' => 'normal',
            'rectify' => null,
        ]);

        $show = $this->actingAs($admin)->getJson("/api/room-safety/checks/{$id}");
        $show->assertOk()
            ->assertJsonPath('data.hygiene_grade', 'excellent')
            ->assertJsonPath('data.hygiene_grade_label', '优秀')
            ->assertJsonPath('data.hygiene_items.trash_clean', 'pass')
            ->assertJsonPath('data.result', 'normal');

        // 单项不合格不会一票否决：3 优秀(4) + 1 不合格(1) → 平均 3.25 → 「良好」
        $hygiene['bed_tidy'] = 'fail';
        $res2 = $this->actingAs($admin)->postJson('/api/safety-checks', $this->payload($room, $admin, $hygiene));
        $res2->assertOk()->assertJsonPath('code', 0);
        $this->assertDatabaseHas('safety_checks', ['id' => $res2->json('data.id'), 'hygiene_grade' => 'good']);
    }

    public function test_compute_hygiene_grade_rounds_average_of_rated_items(): void
    {
        // 4 项组合：优秀/优秀/良好/合格 → (4+4+3+2)/4 = 3.25 → 良好
        $this->assertSame('good', SafetyCheck::computeHygieneGrade([
            'floor_clean' => 'excellent', 'desk_tidy' => 'excellent',
            'bed_tidy' => 'good', 'trash_clean' => 'pass',
        ]));
        $this->assertSame('pass', SafetyCheck::computeHygieneGrade(['a' => 'pass', 'b' => 'pass', 'c' => 'fail'])); // 1.67 → 合格
        $this->assertSame('fail', SafetyCheck::computeHygieneGrade(['a' => 'fail', 'b' => 'fail', 'c' => 'fail'])); // 1 → 不合格
        $this->assertSame('good', SafetyCheck::computeHygieneGrade(['a' => 'excellent', 'b' => 'fail', 'c' => null])); // (4+1)/2 = 2.5 → 良好
        $this->assertSame('excellent', SafetyCheck::computeHygieneGrade(['a' => 'excellent', 'b' => null])); // 4 → 优秀（空项不参与）
        $this->assertNull(SafetyCheck::computeHygieneGrade(['a' => null, 'b' => '']));
        $this->assertNull(SafetyCheck::computeHygieneGrade(null));
    }

    public function test_hygiene_items_are_optional_and_invalid_grade_rejected(): void
    {
        $admin = $this->adminUser();
        $room = $this->room();

        // 选填：不传 hygiene_items 也应成功，hygiene_grade 为 null
        $res = $this->actingAs($admin)->postJson('/api/safety-checks', [
            'category' => 'dorm_fire', 'check_date' => '2026-12-25', 'room_id' => $room->id,
            'inspector_ids' => [$admin->id], 'result' => 'normal',
        ]);
        $res->assertOk()->assertJsonPath('code', 0);
        $this->assertDatabaseHas('safety_checks', ['id' => $res->json('data.id'), 'hygiene_grade' => null]);

        // 非法等级被拒
        $bad = $this->actingAs($admin)->postJson('/api/safety-checks',
            $this->payload($room, $admin, ['floor_clean' => 'perfect']));
        $bad->assertStatus(422)->assertJsonPath('code', 2001);
    }

    public function test_room_safety_grid_shows_latest_hygiene_grade_label(): void
    {
        $admin = $this->adminUser();
        $room = $this->room();

        // 旧一次：优秀；新一次：良好 → 卡片应显示最新的「良好」
        $this->actingAs($admin)->postJson('/api/safety-checks', $this->payload($room, $admin, [
            'floor_clean' => 'excellent', 'desk_tidy' => 'excellent',
        ], '2026-12-20'));
        $this->actingAs($admin)->postJson('/api/safety-checks', $this->payload($room, $admin, [
            'floor_clean' => 'good', 'desk_tidy' => 'good', 'bed_tidy' => 'good', 'trash_clean' => 'excellent',
        ], '2026-12-25'));

        $res = $this->actingAs($admin)->getJson('/api/room-safety/grid');
        $res->assertOk()->assertJsonPath('code', 0);
        $target = collect($res->json('data.rooms'))->firstWhere('id', $room->id);
        $this->assertNotNull($target);
        $this->assertSame('good', $target['hygiene_grade']);
        $this->assertSame('良好', $target['hygiene_grade_label']);
    }

    public function test_hygiene_grade_label_exported_in_room_checks(): void
    {
        $admin = $this->adminUser();
        $room = $this->room();
        $this->actingAs($admin)->postJson('/api/safety-checks', $this->payload($room, $admin, [
            'floor_clean' => 'fail', 'trash_clean' => 'fail',
        ]));

        $res = $this->actingAs($admin)->get("/api/room-safety/checks/export?room_id={$room->id}");
        $res->assertOk();
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx').'.xlsx';
        file_put_contents($tmp, $res->getContent());
        $rows = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp)->getActiveSheet()->toArray(null, true, true, true);
        $this->assertSame('房间卫生等级', $rows[1]['F']);
        $this->assertSame('不合格', $rows[2]['F']);
    }

    public function test_confiscated_items_saved_only_when_measure_is_yes(): void
    {
        $admin = $this->adminUser();
        $room = $this->room();
        $base = [
            'category' => 'dorm_fire', 'check_date' => '2026-12-29',
            'room_id' => $room->id, 'inspector_ids' => [$admin->id],
            'result' => 'abnormal', 'rectify' => 'pending',
        ];

        $id = $this->actingAs($admin)->postJson('/api/safety-checks', $base + [
            'rectify_measure' => '是', 'confiscated_items' => '电煮锅、插线板',
        ])->assertOk()->assertJsonPath('code', 0)->json('data.id');
        $this->assertDatabaseHas('safety_checks', ['id' => $id, 'confiscated_items' => '电煮锅、插线板']);
        $this->actingAs($admin)->getJson("/api/room-safety/checks/{$id}")
            ->assertOk()->assertJsonPath('data.confiscated_items', '电煮锅、插线板');

        // 改为「否」时后端清空物品说明
        $this->actingAs($admin)->putJson("/api/safety-checks/{$id}", $base + [
            'rectify_measure' => '否', 'confiscated_items' => '电煮锅、插线板',
        ])->assertOk()->assertJsonPath('data.confiscated_items', null);
    }

    /** 历史 5 项评分记录按语义映射到新 4 项回显，不改库数据、不重算综合等级 */
    public function test_legacy_five_hygiene_items_map_to_new_four_on_read(): void
    {
        $admin = $this->adminUser();
        $room = $this->room();
        $check = SafetyCheck::create([
            'category' => 'dorm_fire',
            'check_date' => '2026-12-20',
            'room_id' => $room->id,
            'inspector_ids' => [$admin->id],
            'result' => 'normal',
            'created_by' => $admin->id,
            'hygiene_items' => [
                'desk_floor_clean' => 'excellent',
                'garbage_sort' => 'excellent',
                'no_bed_move' => 'good',
                'bed_tidy' => 'good',
                'bathroom_clean' => 'pass',
            ],
            'hygiene_grade' => 'good',
        ]);

        $this->actingAs($admin)->getJson("/api/room-safety/checks/{$check->id}")
            ->assertOk()
            ->assertJsonPath('data.hygiene_grade', 'good')
            ->assertJsonPath('data.hygiene_items.floor_clean', 'pass')
            ->assertJsonPath('data.hygiene_items.desk_tidy', 'excellent')
            ->assertJsonPath('data.hygiene_items.bed_tidy', 'good')
            ->assertJsonPath('data.hygiene_items.trash_clean', 'excellent')
            ->assertJsonCount(4, 'data.hygiene_items');

        $this->actingAs($admin)->getJson('/api/safety-checks/options')
            ->assertOk()
            ->assertJsonCount(4, 'data.hygiene_items')
            ->assertJsonPath('data.hygiene_items.0.label', '室内及卫生间地面干净无痕');
    }
}
