<?php

namespace Tests\Feature;

use App\Models\Holiday;
use App\Models\Schedule;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AutoScheduleRuleTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_save_rule_and_staff_cannot_manage_it(): void
    {
        $admin = $this->adminUser();
        $staff = $this->grantMenus($this->staffUser(), 'schedule');
        $early = Shift::factory()->create(['name' => '早班']);
        $long = Shift::factory()->create(['name' => '长白班']);
        $user = User::factory()->create();

        $payload = $this->payload($long->id, [
            ['user_id' => $user->id, 'cycle' => [$early->id, null]],
        ]);

        $this->actingAs($admin)->postJson('/api/auto-schedule-rules', $payload)
            ->assertStatus(200)
            ->assertJsonPath('data.members.0.cycle.0', $early->id)
            ->assertJsonPath('data.members.0.cycle.1', null);

        $this->assertDatabaseHas('auto_schedule_rules', [
            'long_white_shift_id' => $long->id,
            'start_date' => '2027-01-15',
            'end_date' => '2027-03-31',
        ]);

        $this->actingAs($staff)->postJson('/api/auto-schedule-rules', $payload)
            ->assertStatus(403);
        $this->actingAs($staff)->getJson('/api/auto-schedule-rules')
            ->assertStatus(403);
    }

    public function test_generate_rotates_long_white_shift_by_natural_month_and_runs_independent_cycles(): void
    {
        $admin = $this->adminUser();
        $early = Shift::factory()->create(['name' => '早班']);
        $late = Shift::factory()->create(['name' => '晚班']);
        $long = Shift::factory()->create(['name' => '长白班']);
        $users = User::factory()->count(4)->create();
        [$a, $b, $c, $d] = $users;

        $ruleId = $this->createRule($admin, $long->id, [
            ['user_id' => $a->id, 'cycle' => [$early->id, $late->id, null]],
            ['user_id' => $b->id, 'cycle' => [$late->id, null]],
            ['user_id' => $c->id, 'cycle' => [$early->id]],
            ['user_id' => $d->id, 'cycle' => [null]],
        ], '2027-01-15', '2027-02-28');

        $this->actingAs($admin)->postJson("/api/auto-schedule-rules/{$ruleId}/generate", [
            'generate_until' => '2027-02-05',
        ])->assertStatus(200)->assertJsonPath('message', '排班生成完成');

        $this->assertScheduleExists($a->id, '2027-01-15', $long->id);
        $this->assertScheduleMissing($a->id, '2027-01-16');
        $this->assertScheduleExists($b->id, '2027-01-15', $late->id);
        $this->assertScheduleExists($c->id, '2027-01-16', $early->id);
        $this->assertScheduleMissing($d->id, '2027-01-15');

        $this->assertScheduleExists($b->id, '2027-02-01', $long->id);
        $this->assertScheduleMissing($a->id, '2027-02-01');
        $this->assertScheduleExists($a->id, '2027-02-02', $early->id);
    }

    public function test_generate_records_cycle_and_long_white_weekend_rest_for_calendar(): void
    {
        $admin = $this->adminUser();
        $early = Shift::factory()->create(['name' => '早班']);
        $late = Shift::factory()->create(['name' => '晚班']);
        $long = Shift::factory()->create(['name' => '长白班']);
        $longWhiteUser = User::factory()->create();
        $cycleUser = User::factory()->create();
        $workingUser = User::factory()->create();

        $ruleId = $this->createRule($admin, $long->id, [
            ['user_id' => $longWhiteUser->id, 'cycle' => [null]],
            ['user_id' => $cycleUser->id, 'cycle' => [$late->id, null]],
            ['user_id' => $workingUser->id, 'cycle' => [$early->id]],
        ], '2027-01-01', '2027-01-31');

        $this->actingAs($admin)->postJson("/api/auto-schedule-rules/{$ruleId}/generate", [
            'generate_until' => '2027-01-02',
        ])->assertStatus(200);

        $this->assertDatabaseHas('auto_schedule_rest_days', [
            'rule_id' => $ruleId,
            'user_id' => $longWhiteUser->id,
            'date' => '2027-01-02',
        ]);
        $this->assertDatabaseHas('auto_schedule_rest_days', [
            'rule_id' => $ruleId,
            'user_id' => $cycleUser->id,
            'date' => '2027-01-02',
        ]);
        $this->assertDatabaseMissing('auto_schedule_rest_days', [
            'rule_id' => $ruleId,
            'user_id' => $cycleUser->id,
            'date' => '2027-01-01',
        ]);

        $response = $this->actingAs($admin)->getJson('/api/schedules/calendar?year=2027&month=1')
            ->assertOk();
        $day = collect($response->json('data.days'))->firstWhere('date', '2027-01-02');
        $this->assertEqualsCanonicalizing(
            [$longWhiteUser->id, $cycleUser->id],
            array_column($day['rest_members'], 'user_id'),
        );
        $this->assertSame([$workingUser->id], array_column($day['cells'], 'user_id'));
    }

    public function test_manual_schedule_takes_precedence_over_generated_rest(): void
    {
        $admin = $this->adminUser();
        $early = Shift::factory()->create(['name' => '早班']);
        $long = Shift::factory()->create(['name' => '长白班']);
        $longWhiteUser = User::factory()->create();
        $cycleUser = User::factory()->create();
        $manual = Schedule::create([
            'user_id' => $cycleUser->id,
            'date' => '2027-01-01',
            'shift_id' => $early->id,
            'status' => 'normal',
        ]);

        $ruleId = $this->createRule($admin, $long->id, [
            ['user_id' => $longWhiteUser->id, 'cycle' => [null]],
            ['user_id' => $cycleUser->id, 'cycle' => [null]],
        ], '2027-01-01', '2027-01-31');

        $this->actingAs($admin)->postJson("/api/auto-schedule-rules/{$ruleId}/generate", [
            'generate_until' => '2027-01-01',
        ])->assertStatus(200);

        $this->assertDatabaseMissing('auto_schedule_rest_days', [
            'rule_id' => $ruleId,
            'user_id' => $cycleUser->id,
            'date' => '2027-01-01',
        ]);
        $response = $this->actingAs($admin)->getJson('/api/schedules/calendar?year=2027&month=1')
            ->assertOk();
        $day = collect($response->json('data.days'))->firstWhere('date', '2027-01-01');
        $this->assertSame([], $day['rest_members']);
        $this->assertContains($manual->id, array_column($day['cells'], 'id'));
        $this->assertCount(2, $day['cells']);
    }

    public function test_regenerate_replaces_previous_rest_results(): void
    {
        $admin = $this->adminUser();
        $early = Shift::factory()->create(['name' => '早班']);
        $long = Shift::factory()->create(['name' => '长白班']);
        $longWhiteUser = User::factory()->create();
        $cycleUser = User::factory()->create();
        $ruleId = $this->createRule($admin, $long->id, [
            ['user_id' => $longWhiteUser->id, 'cycle' => [null]],
            ['user_id' => $cycleUser->id, 'cycle' => [null]],
        ], '2027-01-01', '2027-01-31');

        $this->actingAs($admin)->postJson("/api/auto-schedule-rules/{$ruleId}/generate", [
            'generate_until' => '2027-01-01',
        ])->assertStatus(200);
        $this->assertDatabaseHas('auto_schedule_rest_days', [
            'rule_id' => $ruleId,
            'user_id' => $cycleUser->id,
            'date' => '2027-01-01',
        ]);

        $this->actingAs($admin)->putJson("/api/auto-schedule-rules/{$ruleId}", [
            'long_white_shift_id' => $long->id,
            'start_date' => '2027-01-01',
            'end_date' => '2027-01-31',
            'members' => [
                ['user_id' => $longWhiteUser->id, 'cycle' => [null]],
                ['user_id' => $cycleUser->id, 'cycle' => [$early->id]],
            ],
        ])->assertStatus(200);
        $this->actingAs($admin)->postJson("/api/auto-schedule-rules/{$ruleId}/generate", [
            'generate_until' => '2027-01-01',
        ])->assertStatus(200);

        $this->assertDatabaseMissing('auto_schedule_rest_days', [
            'rule_id' => $ruleId,
            'user_id' => $cycleUser->id,
            'date' => '2027-01-01',
        ]);
        $this->assertScheduleExists($cycleUser->id, '2027-01-01', $early->id, $ruleId);
    }

    public function test_holiday_pauses_cycle_and_resumes_after_holiday(): void
    {
        $admin = $this->adminUser();
        $early = Shift::factory()->create(['name' => '早班']);
        $late = Shift::factory()->create(['name' => '晚班']);
        $long = Shift::factory()->create(['name' => '长白班']);
        $a = User::factory()->create();
        $b = User::factory()->create();
        Holiday::create(['name' => '寒假', 'start_date' => '2027-01-03', 'end_date' => '2027-01-05']);

        $ruleId = $this->createRule($admin, $long->id, [
            ['user_id' => $a->id, 'cycle' => [$early->id]],
            ['user_id' => $b->id, 'cycle' => [$early->id, $late->id, null]],
        ], '2027-01-01', '2027-01-31');

        $this->actingAs($admin)->postJson("/api/auto-schedule-rules/{$ruleId}/generate", [
            'generate_until' => '2027-01-08',
        ])->assertStatus(200);

        $this->assertScheduleExists($b->id, '2027-01-01', $early->id);
        $this->assertScheduleExists($b->id, '2027-01-02', $late->id);
        $this->assertScheduleMissing($b->id, '2027-01-03');
        $this->assertScheduleMissing($b->id, '2027-01-06');
        $this->assertDatabaseMissing('auto_schedule_rest_days', [
            'user_id' => $b->id,
            'date' => '2027-01-03',
        ]);
        $this->assertDatabaseHas('auto_schedule_rest_days', [
            'user_id' => $b->id,
            'date' => '2027-01-06',
        ]);
        $this->assertScheduleExists($b->id, '2027-01-07', $early->id);
        $this->assertScheduleExists($b->id, '2027-01-08', $late->id);

        $response = $this->actingAs($admin)->getJson('/api/schedules/calendar?year=2027&month=1')
            ->assertOk();
        $holidayDay = collect($response->json('data.days'))->firstWhere('date', '2027-01-03');
        $this->assertSame([], $holidayDay['rest_members']);
    }

    public function test_regenerate_replaces_only_rule_data_and_keeps_manual_schedule(): void
    {
        $admin = $this->adminUser();
        $early = Shift::factory()->create(['name' => '早班']);
        $late = Shift::factory()->create(['name' => '晚班']);
        $long = Shift::factory()->create(['name' => '长白班']);
        $longWhiteUser = User::factory()->create();
        $cycleUser = User::factory()->create();
        $manual = Schedule::create([
            'user_id' => $cycleUser->id,
            'date' => '2027-01-02',
            'shift_id' => $late->id,
            'status' => 'normal',
        ]);

        $ruleId = $this->createRule($admin, $long->id, [
            ['user_id' => $longWhiteUser->id, 'cycle' => [$early->id]],
            ['user_id' => $cycleUser->id, 'cycle' => [$early->id]],
        ], '2027-01-01', '2027-01-10');

        $this->actingAs($admin)->postJson("/api/auto-schedule-rules/{$ruleId}/generate", [
            'generate_until' => '2027-01-03',
        ])->assertStatus(200);

        $this->assertScheduleExists($cycleUser->id, '2027-01-01', $early->id, $ruleId);
        $this->assertDatabaseHas('schedules', ['id' => $manual->id, 'shift_id' => $late->id, 'auto_rule_id' => null]);

        $this->actingAs($admin)->putJson("/api/auto-schedule-rules/{$ruleId}", [
            'long_white_shift_id' => $long->id,
            'start_date' => '2027-01-01',
            'end_date' => '2027-01-10',
            'members' => [
                ['user_id' => $longWhiteUser->id, 'cycle' => [$early->id]],
                ['user_id' => $cycleUser->id, 'cycle' => [$late->id]],
            ],
        ])->assertStatus(200);

        $this->actingAs($admin)->postJson("/api/auto-schedule-rules/{$ruleId}/generate", [
            'generate_until' => '2027-01-03',
        ])->assertStatus(200);

        $this->assertScheduleExists($cycleUser->id, '2027-01-01', $late->id, $ruleId);
        $this->assertScheduleExists($cycleUser->id, '2027-01-03', $late->id, $ruleId);
        $this->assertDatabaseHas('schedules', ['id' => $manual->id, 'shift_id' => $late->id, 'auto_rule_id' => null]);
        $this->assertSame(1, Schedule::withTrashed()->where('user_id', $cycleUser->id)->whereDate('date', '2027-01-01')->whereNull('deleted_at')->count());
    }

    public function test_cycles_continue_after_long_white_period_ends(): void
    {
        $admin = $this->adminUser();
        $early = Shift::factory()->create(['name' => '早班']);
        $late = Shift::factory()->create(['name' => '晚班']);
        $long = Shift::factory()->create(['name' => '长白班']);
        $a = User::factory()->create();
        $b = User::factory()->create();

        $ruleId = $this->createRule($admin, $long->id, [
            ['user_id' => $a->id, 'cycle' => [$early->id]],
            ['user_id' => $b->id, 'cycle' => [$late->id]],
        ], '2027-01-01', '2027-01-05');

        $this->actingAs($admin)->postJson("/api/auto-schedule-rules/{$ruleId}/generate", [
            'generate_until' => '2027-01-07',
        ])->assertStatus(200);

        $this->assertScheduleExists($a->id, '2027-01-06', $early->id);
        $this->assertScheduleExists($a->id, '2027-01-07', $early->id);
        $this->assertScheduleExists($b->id, '2027-01-06', $late->id);
    }

    public function test_rule_validation_rejects_end_date_before_start_date(): void
    {
        $admin = $this->adminUser();
        $long = Shift::factory()->create(['name' => '长白班']);
        $user = User::factory()->create();

        $this->actingAs($admin)->postJson('/api/auto-schedule-rules', $this->payload($long->id, [
            ['user_id' => $user->id, 'cycle' => [null]],
        ], '2027-03-31', '2027-01-01'))->assertStatus(422);
    }

    private function createRule(User $admin, int $longShiftId, array $members, string $start, string $end): int
    {
        $response = $this->actingAs($admin)->postJson('/api/auto-schedule-rules', $this->payload(
            $longShiftId,
            $members,
            $start,
            $end
        ));
        $response->assertStatus(200);

        return $response->json('data.id');
    }

    private function payload(int $longShiftId, array $members, string $start = '2027-01-15', string $end = '2027-03-31'): array
    {
        return [
            'long_white_shift_id' => $longShiftId,
            'start_date' => $start,
            'end_date' => $end,
            'members' => $members,
        ];
    }

    private function assertScheduleExists(int $userId, string $date, int $shiftId, ?int $ruleId = null): void
    {
        $query = Schedule::where('user_id', $userId)->whereDate('date', $date)->where('shift_id', $shiftId);
        if ($ruleId !== null) {
            $query->where('auto_rule_id', $ruleId);
        }
        $this->assertTrue($query->exists(), "未找到排班：user={$userId}, date={$date}, shift={$shiftId}");
    }

    private function assertScheduleMissing(int $userId, string $date, ?int $shiftId = null): void
    {
        $query = Schedule::where('user_id', $userId)->whereDate('date', $date);
        if ($shiftId !== null) {
            $query->where('shift_id', $shiftId);
        }
        $this->assertFalse($query->exists(), "不应存在排班：user={$userId}, date={$date}");
    }
}
