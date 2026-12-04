<?php

namespace Tests\Feature;

use App\Models\Leave;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 请假列表「请假人」改为手动输入姓名（关键词模糊匹配），不再是人员下拉。
 */
class LeaveKeywordSearchTest extends TestCase
{
    use RefreshDatabase;

    private function leave(User $user, string $status = 'pending'): Leave
    {
        return Leave::create([
            'user_id' => $user->id,
            'applied_at' => now(),
            'type' => 'personal',
            'reason' => '家中有事',
            'start_date' => '2026-09-20',
            'end_date' => '2026-09-21',
            'approve_status' => $status,
        ]);
    }

    public function test_keyword_filters_by_username(): void
    {
        $admin = $this->adminUser();
        $zhangsan = User::factory()->create(['username' => '张三']);
        $lisi = User::factory()->create(['username' => '李四']);

        $hit = $this->leave($zhangsan);
        $miss = $this->leave($lisi);

        $res = $this->actingAs($admin)->getJson('/api/leaves?keyword='.urlencode('张'));

        $res->assertOk()->assertJsonPath('code', 0);
        $ids = collect($res->json('data.list'))->pluck('id')->all();
        $this->assertContains($hit->id, $ids);
        $this->assertNotContains($miss->id, $ids);
    }

    public function test_keyword_empty_returns_all(): void
    {
        $admin = $this->adminUser();
        $a = $this->leave(User::factory()->create(['username' => '张三']));
        $b = $this->leave(User::factory()->create(['username' => '李四']));

        $res = $this->actingAs($admin)->getJson('/api/leaves');

        $res->assertOk();
        $ids = collect($res->json('data.list'))->pluck('id')->all();
        $this->assertContains($a->id, $ids);
        $this->assertContains($b->id, $ids);
    }
}
