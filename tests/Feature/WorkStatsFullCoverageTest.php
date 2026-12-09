<?php

namespace Tests\Feature;

use App\Enums\ApproveStatus;
use App\Enums\TodoStatus;
use App\Enums\TodoType;
use App\Models\AttendanceRecord;
use App\Models\FireTraining;
use App\Models\FireVolunteer;
use App\Models\Material;
use App\Models\MaterialStock;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\Shift;
use App\Models\Todo;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/**
 * 工作管理 §9 统计全覆盖：三大块卡片 + §9.1 八项运营统计 + 月度考核 + 两个图表导出。
 * 每项均构造「目标年 / 其他年」数据验证年度隔离，并核对精确口径。
 */
class WorkStatsFullCoverageTest extends TestCase
{
    use RefreshDatabase;

    private int $y;
    private int $prev;

    protected function setUp(): void
    {
        parent::setUp();
        // 到岗率用例固定造「当月 1-3 日」数据，须让这三天都已过去（月初跑避免被“截至今天”截断）
        Carbon::setTestNow(Carbon::now()->startOfMonth()->addDays(19)->setTime(10, 0));
        $this->y = (int) now()->format('Y');
        $this->prev = $this->y - 1;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function stats(int $year = null)
    {
        return $this->actingAs($this->adminUser())
            ->getJson('/api/work/stats'.($year ? '?year='.$year : ''))
            ->assertOk()->assertJsonPath('code', 0);
    }

    // ===== 1 志愿服务 =====

    public function test_volunteer_stats_students_count_hours_and_months(): void
    {
        FireVolunteer::create(['student_name' => 'A', 'student_no' => 'S1', 'service_date' => "{$this->y}-01-05", 'service_content' => 'x', 'service_hours' => 2]);
        FireVolunteer::create(['student_name' => 'B', 'student_no' => 'S1', 'service_date' => "{$this->y}-01-06", 'service_content' => 'x', 'service_hours' => 3]); // 同一学生
        FireVolunteer::create(['student_name' => 'C', 'student_no' => 'S2', 'service_date' => "{$this->y}-03-10", 'service_content' => 'x', 'service_hours' => 1.5]);
        FireVolunteer::create(['student_name' => 'D', 'student_no' => 'S9', 'service_date' => "{$this->prev}-12-31", 'service_content' => 'x', 'service_hours' => 99]); // 其他年

        $j = $this->stats($this->y)->json('data');
        $this->assertSame(2, $j['volunteer']['students'], '去重学生数');
        $this->assertSame(3, $j['volunteer']['count'], '服务次数');
        $this->assertSame(6.5, (float) $j['volunteer']['hours']);
        $this->assertSame(2, $j['svc_by_month'][0], '1月两次');
        $this->assertSame(1, $j['svc_by_month'][2], '3月一次');
        $this->assertSame(0, $j['svc_by_month'][11]);
    }

    // ===== 2 消防培训 =====

    public function test_training_stats_students_count_hours_and_months(): void
    {
        FireTraining::create(['train_date' => "{$this->y}-02-01", 'trainer_name' => 'T', 'student_no' => 'S1', 'train_content' => 'x', 'train_hours' => 2]);
        FireTraining::create(['train_date' => "{$this->y}-02-02", 'trainer_name' => 'T', 'student_no' => 'S2', 'train_content' => 'x', 'train_hours' => 1]);
        FireTraining::create(['train_date' => "{$this->prev}-11-01", 'trainer_name' => 'T', 'train_content' => 'x', 'train_hours' => 50]);

        $j = $this->stats($this->y)->json('data');
        $this->assertSame(2, $j['training']['count']);
        $this->assertSame(2, $j['training']['students']);
        $this->assertSame(3.0, (float) $j['training']['hours']);
        $this->assertSame(2, $j['train_by_month'][1]);
    }

    // ===== 3 安全管理 =====

    public function test_safety_stats_check_room_abnormal_and_rectify(): void
    {
        $dorm = Room::create(['room_code' => 'R1', 'room_no' => '101', 'type' => 'dorm', 'beds' => 4]);
        Room::create(['room_code' => 'R2', 'room_no' => '102', 'type' => 'office', 'beds' => 0]);
        $u = User::factory()->create();

        // dorm_fire normal → 不算异常
        \App\Models\SafetyCheck::create(['category' => 'dorm_fire', 'check_date' => "{$this->y}-01-01", 'room_id' => $dorm->id, 'inspector_ids' => [$u->id], 'result' => 'normal', 'rectify' => 'done']);
        // dorm_fire abnormal → 算异常，未完成整改
        \App\Models\SafetyCheck::create(['category' => 'dorm_fire', 'check_date' => "{$this->y}-02-01", 'room_id' => $dorm->id, 'inspector_ids' => [$u->id], 'result' => 'abnormal', 'rectify' => 'pending']);
        // 事件类（public_order）→ 无论 result 都算异常
        \App\Models\SafetyCheck::create(['category' => 'public_order', 'check_date' => "{$this->y}-03-01", 'event_desc' => 'x', 'event_time' => "{$this->y}-03-01", 'rectify' => 'done']);
        // 其他年
        \App\Models\SafetyCheck::create(['category' => 'dorm_fire', 'check_date' => "{$this->prev}-01-01", 'room_id' => $dorm->id, 'inspector_ids' => [$u->id], 'result' => 'abnormal', 'rectify' => 'pending']);

        $j = $this->stats($this->y)->json('data');
        $this->assertSame(3, $j['safety']['check_count']);
        $this->assertSame(2, $j['safety']['room_count'], '房间总数为实时快照（全部房间）');
        $this->assertSame(2, $j['safety']['abnormal'], 'dorm_fire异常1 + 事件类1');
        $this->assertSame(2, $j['safety']['rect_done'], 'done两次');
        $this->assertSame(1, $j['safety']['rect_undone']);
    }

    // ===== 4/5 采购与报废 =====

    public function test_material_buy_and_scrap_by_kind_and_year(): void
    {
        // 入库：fixed 5+3, consumable 7（目标年）；其他年 fixed 100
        foreach ([['fixed', 5], ['fixed', 3], ['consumable', 7]] as [$type, $qty]) {
            MaterialStock::create(['direction' => 'in', 'type' => $type, 'category' => 'x', 'qty' => $qty,
                'stock_date' => "{$this->y}-05-01", 'manager' => 'm', 'location' => 'loc']);
        }
        MaterialStock::create(['direction' => 'in', 'type' => 'fixed', 'category' => 'x', 'qty' => 100,
            'stock_date' => "{$this->prev}-05-01", 'manager' => 'm', 'location' => 'loc']);

        // 报废：fixed 实际报废年=目标年 4；consumable 无实际年但出库在目标年 2；其他年 fixed 50
        $base = ['purchase_year' => $this->y, 'scrapped' => true, 'location' => 'loc', 'use_type' => 'life'];
        Material::create($base + ['kind' => 'fixed', 'name' => 'f1', 'actual_scrap_year' => $this->y, 'qty' => 4]);
        Material::create($base + ['kind' => 'consumable', 'name' => 'c1', 'stock_out_at' => "{$this->y}-06-01", 'qty' => 2]);
        Material::create($base + ['kind' => 'fixed', 'name' => 'f2', 'actual_scrap_year' => $this->prev, 'qty' => 50]);

        $m = $this->stats($this->y)->json('data.materials');
        $this->assertSame(8, $m['buy_fixed'], '5+3');
        $this->assertSame(7, $m['buy_cons']);
        $this->assertSame(4, $m['scrap_fixed']);
        $this->assertSame(2, $m['scrap_cons'], '无实际年报废年按出库时间兜底');
    }

    // ===== 6 宿舍在用物资 =====

    public function test_material_in_use_only_dorm_rooms_and_three_furniture_kinds(): void
    {
        Room::create(['room_code' => 'D1', 'room_no' => '101', 'type' => 'dorm', 'beds' => 4]);
        Room::create(['room_code' => 'O1', 'room_no' => '201', 'type' => 'office', 'beds' => 0]);
        $mk = fn ($name, $loc, $kind, $qty) => Material::create([
            'kind' => 'fixed', 'name' => $name, 'purchase_year' => $this->y, 'scrapped' => false,
            'location' => $loc, 'use_type' => 'life', 'furniture_kind' => $kind, 'qty' => $qty,
        ]);
        $mk('a', '101', '桌椅类', 4);
        $mk('b', '101', '床类', 8);
        $mk('c', '101', '柜类', 2);
        $mk('d', '201', '桌椅类', 99); // 非宿舍不算
        $mk('e', '101', '其他', 77);   // 非三类不算

        $m = $this->stats()->json('data.materials');
        $this->assertSame(4, $m['in_use']['桌椅类']);
        $this->assertSame(8, $m['in_use']['床类']);
        $this->assertSame(2, $m['in_use']['柜类']);
        $this->assertSame(14, $m['in_use_total']);
    }

    // ===== 7/8 到岗率 / 准点率（当月） =====

    public function test_duty_stats_current_month_exact_and_by_user(): void
    {
        $admin = $this->adminUser();
        $shift = Shift::factory()->create();
        $u = User::factory()->create(['username' => '考勤员']);
        $prefix = now()->format('Y-m-');
        $d = fn ($day) => $prefix.str_pad((string) $day, 2, '0', STR_PAD_LEFT);

        // 3 条排班：完整准点 / 迟到 / 请假
        Schedule::create(['user_id' => $u->id, 'date' => $d(1), 'shift_id' => $shift->id]);
        Schedule::create(['user_id' => $u->id, 'date' => $d(2), 'shift_id' => $shift->id]);
        Schedule::create(['user_id' => $u->id, 'date' => $d(3), 'shift_id' => $shift->id, 'status' => 'leave']);
        AttendanceRecord::create(['user_id' => $u->id, 'shift_id' => $shift->id, 'date' => $d(1),
            'check_in_at' => $d(1).' 08:00:00', 'check_out_at' => $d(1).' 17:00:00', 'late_minutes' => 0, 'early_leave_minutes' => 0]);
        AttendanceRecord::create(['user_id' => $u->id, 'shift_id' => $shift->id, 'date' => $d(2),
            'check_in_at' => $d(2).' 08:30:00', 'check_out_at' => $d(2).' 17:00:00', 'late_minutes' => 30, 'early_leave_minutes' => 0]);

        $duty = $this->stats()->json('data.duty');
        $this->assertSame(3, $duty['total']);
        $this->assertSame(2, $duty['on_duty']);
        $this->assertSame(1, $duty['on_time']);
        $this->assertSame(1, $duty['leave']);
        $this->assertSame(67, $duty['duty_rate'], '2/3 四舍五入');
        $this->assertSame(33, $duty['time_rate'], '1/3');
        $row = collect($duty['by_user'])->firstWhere('user_id', $u->id);
        $this->assertSame('考勤员', $row['name']);
        $this->assertSame(3, $row['total']);
        $this->assertSame(2, $row['on_duty']);
        $this->assertSame(1, $row['on_time']);
    }

    // ===== 9 每日交接完成率 =====

    public function test_handover_days_last_seven_by_created_at(): void
    {
        $admin = $this->adminUser();
        // 造 7 个不同日期的交接待办：其中两天有完成
        for ($i = 6; $i >= 0; $i--) {
            $date = now()->subDays($i)->toDateString();
            $total = 3;
            for ($k = 0; $k < $total; $k++) {
                $t = Todo::create(['type' => TodoType::HANDOVER, 'title' => "h{$i}-{$k}",
                    'status' => ($i === 0 && $k < 2) || ($i === 3 && $k < 3) ? TodoStatus::COMPLETED : TodoStatus::PENDING,
                    'source_type' => \App\Models\Accommodation::class, 'source_id' => $k + 1, 'created_by' => $admin->id]);
                $t->created_at = $date.' 10:00:00';
                $t->updated_at = $date.' 10:00:00';
                $t->save();
            }
        }
        $days = $this->stats()->json('data.handover_days');
        $this->assertCount(7, $days, '最近7个有交接的日期');
        $this->assertSame(now()->toDateString(), $days[6]['date'], '最后一天是今天');
        $this->assertSame(3, $days[6]['total']);
        $this->assertSame(2, $days[6]['done']);
        $this->assertSame(67, $days[6]['pct']);
        $this->assertSame(100, collect($days)->firstWhere('date', now()->subDays(3)->toDateString())['pct']);
    }

    /** 每日交接完成率统计所有交接操作：住宿交接(type=HANDOVER, source=Accommodation)也进图 */
    public function test_handover_days_include_accommodation_source(): void
    {
        $admin = $this->adminUser();
        $t = Todo::create(['type' => TodoType::HANDOVER, 'title' => '住宿交接',
            'status' => TodoStatus::PENDING,
            'source_type' => \App\Models\Accommodation::class, 'source_id' => 1, 'created_by' => $admin->id]);
        $t->created_at = now()->toDateString().' 10:00:00';
        $t->save();

        $days = $this->stats()->json('data.handover_days');
        $this->assertCount(1, $days, '住宿交接也计入每日交接图');
        $this->assertSame(now()->toDateString(), $days[0]['date']);
        $this->assertSame(1, $days[0]['total']);
        $this->assertSame(0, $days[0]['done']);
    }

    // ===== 10/11 报修 / 房卡（已由 WorkStatsExtraTest 精确覆盖，此处验证年度切换联动） =====

    public function test_repair_and_card_stats_switch_with_year(): void
    {
        \App\Models\Repair::create(['report_date' => "{$this->y}-01-01", 'location' => '1', 'category' => 'water', 'sub_category' => 'x', 'description' => 'x', 'appoint_period' => 'am', 'is_agree_proxy' => false, 'contact' => '1', 'is_reported_platform' => false]);
        \App\Models\RoomCard::create(['type' => 'borrow', 'happened_at' => "{$this->y}-01-01", 'student_no' => '1']);
        \App\Models\RoomCard::create(['type' => 'resell', 'happened_at' => "{$this->prev}-01-01", 'student_no' => '1', 'quantity' => 9]);

        $cur = $this->stats($this->y)->json('data');
        $this->assertSame(1, collect($cur['repair_by_category'])->sum('count'));
        $this->assertSame(1, $cur['room_cards']['borrow_count']);
        $this->assertSame(0, $cur['room_cards']['resell_qty'], '其他年的售卡不计入');

        $old = $this->stats($this->prev)->json('data');
        $this->assertSame(0, collect($old['repair_by_category'])->sum('count'));
        $this->assertSame(9, $old['room_cards']['resell_qty']);
    }

    // ===== 12 月度考核统计（按年 / 按月） =====

    public function test_assess_stats_year_average_and_month_mode(): void
    {
        $admin = $this->adminUser();
        $u = User::factory()->create(['username' => '被考核人']);
        foreach ([["{$this->y}-01", 80], ["{$this->y}-02", 90]] as [$month, $score]) {
            \App\Models\Assessment::create(['user_id' => $u->id, 'month' => $month,
                'assess_date' => $month.'-15', 'items' => [], 'total' => $score, 'grade' => '合格', 'created_by' => $admin->id]);
        }
        $r = $this->actingAs($admin)->getJson('/api/work/assess-stats?year='.$this->y.'&mode=year')
            ->assertOk()->assertJsonPath('code', 0);
        $row = collect($r->json('data.rows'))->firstWhere('name', '被考核人');
        $this->assertSame(85.0, (float) $row['score'], '平均分');
        $this->assertSame(2, $row['months']);

        $m = $this->actingAs($admin)->getJson('/api/work/assess-stats?year='.$this->y.'&mode=month&month='.$this->y.'-02')
            ->assertOk()->assertJsonPath('code', 0);
        $this->assertSame($this->y.'-02', $m->json('data.month'));
        $this->assertSame(90.0, (float) collect($m->json('data.rows'))->firstWhere('name', '被考核人')['score']);
    }

    // ===== 13 两个图表导出 =====

    public function test_work_export_endpoints_return_xlsx(): void
    {
        $admin = $this->adminUser();
        foreach (['/api/work/export-buy-scrap?year='.$this->y, '/api/work/export-in-use'] as $url) {
            $r = $this->actingAs($admin)->get($url);
            $r->assertOk();
            $this->assertStringContainsString('spreadsheetml', $r->headers->get('content-type'), $url);
        }
    }

    public function test_stats_empty_database_returns_zero_for_all_items(): void
    {
        $j = $this->stats($this->y)->json('data');
        $this->assertSame(0, $j['volunteer']['count']);
        $this->assertSame(0, $j['training']['count']);
        $this->assertSame(0, $j['safety']['check_count']);
        $this->assertSame(0, $j['materials']['buy_fixed'] + $j['materials']['buy_cons']);
        $this->assertSame(0, $j['materials']['in_use_total']);
        $this->assertSame(0, $j['duty']['total']);
        $this->assertSame([], $j['handover_days']);
        $this->assertSame(0, collect($j['repair_by_category'])->sum('count'));
        $this->assertSame(0, $j['room_cards']['borrow_count']);
    }
}
