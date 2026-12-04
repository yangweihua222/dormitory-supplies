<?php

namespace Tests\Feature;

use App\Models\Repair;
use App\Models\RoomCard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 工作管理 §9 扩展统计：报修按大类次数 + 房卡借卡次数/售卡张数/退卡张数。
 * 两项均跟随页面「统计年度」，分别按 report_date / happened_at 过滤。
 */
class WorkStatsExtraTest extends TestCase
{
    use RefreshDatabase;

    private function repair(string $date, string $category): void
    {
        Repair::create([
            'report_date' => $date,
            'location' => '测试地点',
            'category' => $category,
            'sub_category' => '其他',
        ]);
    }

    private function card(string $date, string $type, ?int $qty = null): void
    {
        RoomCard::create([
            'type' => $type,
            'happened_at' => $date,
            'student_no' => '20260001',
            'quantity' => $qty,
        ]);
    }

    public function test_repair_by_category_counts_only_selected_year_and_keeps_zero_rows(): void
    {
        $admin = $this->adminUser();
        $y = (int) now()->format('Y');

        $this->repair("{$y}-01-10", 'water');
        $this->repair("{$y}-03-05", 'water');
        $this->repair("{$y}-03-06", 'electric');
        $this->repair(($y - 1).'-12-31', 'wood'); // 上一年，不计入

        $res = $this->actingAs($admin)->getJson('/api/work/stats', ['year' => $y]);
        $res->assertOk()->assertJsonPath('code', 0);

        $rows = collect($res->json('data.repair_by_category'))->keyBy('category');
        $this->assertSame('水工', $rows['water']['label']);
        $this->assertSame(2, $rows['water']['count']);
        $this->assertSame(1, $rows['electric']['count']);
        $this->assertSame(0, $rows['wood']['count'], '无数据的类别也要返回 0');
        $this->assertSame(0, $rows['ac']['count']);
        $this->assertSame(0, $rows['other']['count']);
    }

    public function test_room_card_stats_use_count_for_borrow_and_quantity_sum_for_resell_checkout(): void
    {
        $admin = $this->adminUser();
        $y = (int) now()->format('Y');

        $this->card("{$y}-01-01", 'borrow');
        $this->card("{$y}-02-01", 'borrow');
        $this->card("{$y}-02-02", 'resell', 3);
        $this->card("{$y}-03-01", 'resell', 2);
        $this->card("{$y}-03-02", 'checkout', 4);
        $this->card(($y - 1).'-12-30', 'borrow'); // 上一年，不计入
        $this->card("{$y}-04-01", 'checkout');   // 张数空，按 0 计

        $res = $this->actingAs($admin)->getJson('/api/work/stats', ['year' => $y]);
        $res->assertOk()->assertJsonPath('code', 0);

        $this->assertSame(2, $res->json('data.room_cards.borrow_count'), '借卡按登记次数，不按 quantity');
        $this->assertSame(5, $res->json('data.room_cards.resell_qty'), '售卡按 quantity 求和');
        $this->assertSame(4, $res->json('data.room_cards.checkout_qty'), '退卡按 quantity 求和');
    }

    public function test_empty_year_returns_zero_stats(): void
    {
        $admin = $this->adminUser();

        $res = $this->actingAs($admin)->getJson('/api/work/stats', ['year' => 2001]);
        $res->assertOk()->assertJsonPath('code', 0);

        $this->assertSame(0, collect($res->json('data.repair_by_category'))->sum('count'));
        $this->assertSame(0, $res->json('data.room_cards.borrow_count'));
        $this->assertSame(0, $res->json('data.room_cards.resell_qty'));
        $this->assertSame(0, $res->json('data.room_cards.checkout_qty'));
    }
}
