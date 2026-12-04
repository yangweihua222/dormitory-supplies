<?php

namespace Tests\Feature;

use App\Models\Material;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 物资列表「是否已报废」筛选：前端以查询串传布尔（'true' / 'false'），
 * 后端必须按布尔语义解析，不能让 'false' 被当成 true。
 */
class MaterialScrappedFilterTest extends TestCase
{
    use RefreshDatabase;

    private function make(array $overrides = []): Material
    {
        return Material::create(array_merge([
            'kind' => 'consumable',
            'consumable_sub' => 'other',
            'name' => '测试物资',
            'purchase_year' => 2026,
            'scrapped' => false,
            'location' => '库房',
            'use_type' => 'office',
            'qty' => 10,
        ], $overrides));
    }

    public function test_filter_false_returns_only_not_scrapped(): void
    {
        $ok = $this->make(['name' => '未报废件', 'scrapped' => false]);
        $bad = $this->make(['name' => '已报废件', 'scrapped' => true]);

        $res = $this->actingAs($this->adminUser())->getJson('/api/materials?scrapped=false');

        $res->assertOk();
        $ids = collect($res->json('data.list'))->pluck('id')->all();
        $this->assertContains($ok->id, $ids);
        $this->assertNotContains($bad->id, $ids);
    }

    public function test_filter_true_returns_only_scrapped(): void
    {
        $bad = $this->make(['name' => '未报废件', 'scrapped' => false]);
        $ok = $this->make(['name' => '已报废件', 'scrapped' => true]);

        $res = $this->actingAs($this->adminUser())->getJson('/api/materials?scrapped=true');

        $res->assertOk();
        $ids = collect($res->json('data.list'))->pluck('id')->all();
        $this->assertContains($ok->id, $ids);
        $this->assertNotContains($bad->id, $ids);
    }

    public function test_filter_accepts_numeric_boolean(): void
    {
        $ok = $this->make(['name' => '未报废件', 'scrapped' => false]);
        $bad = $this->make(['name' => '已报废件', 'scrapped' => true]);

        $res = $this->actingAs($this->adminUser())->getJson('/api/materials?scrapped=0');

        $res->assertOk();
        $ids = collect($res->json('data.list'))->pluck('id')->all();
        $this->assertContains($ok->id, $ids);
        $this->assertNotContains($bad->id, $ids);
    }

    public function test_no_filter_returns_both(): void
    {
        $a = $this->make(['name' => '未报废件', 'scrapped' => false]);
        $b = $this->make(['name' => '已报废件', 'scrapped' => true]);

        $res = $this->actingAs($this->adminUser())->getJson('/api/materials');

        $res->assertOk();
        $ids = collect($res->json('data.list'))->pluck('id')->all();
        $this->assertContains($a->id, $ids);
        $this->assertContains($b->id, $ids);
    }
}
