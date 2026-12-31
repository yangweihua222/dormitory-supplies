<?php

namespace Tests\Feature;

use App\Models\Menu;
use App\Models\Repair;
use App\Models\RepairFollow;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 工作人员不展示已完成的报修/跟修记录；主管/管理员可见（2026-12-31 口径） */
class RepairStaffVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private function staffWithMenu(string $menuKey): User
    {
        $staff = $this->staffUser();
        $menu = Menu::updateOrCreate(['key' => $menuKey], ['label' => $menuKey, 'sort' => 30]);
        $staff->menus()->syncWithoutDetaching([$menu->id]);

        return $staff->refresh();
    }

    private function adminWithMenu(string $menuKey): User
    {
        $admin = $this->adminUser();
        $menu = Menu::updateOrCreate(['key' => $menuKey], ['label' => $menuKey, 'sort' => 30]);
        $admin->menus()->syncWithoutDetaching([$menu->id]);

        return $admin->refresh();
    }

    public function test_staff_list_and_export_hide_done_repairs(): void
    {
        $staff = $this->staffWithMenu('repair');
        $admin = $this->adminWithMenu('repair');

        $pending = Repair::create(['report_date' => now()->toDateString(), 'location' => 'REP-PENDING', 'category' => 'water', 'repair_status' => 'pending']);
        $processing = Repair::create(['report_date' => now()->toDateString(), 'location' => 'REP-PROCESSING', 'category' => 'water', 'repair_status' => 'processing']);
        $done = Repair::create(['report_date' => now()->toDateString(), 'location' => 'REP-DONE', 'category' => 'water', 'repair_status' => 'done']);

        $ids = collect($this->actingAs($staff)->getJson('/api/repairs')->json('data.list'))->pluck('id')->all();
        $this->assertContains($pending->id, $ids);
        $this->assertContains($processing->id, $ids);
        $this->assertNotContains($done->id, $ids, '工作人员列表不展示已完成报修');

        // 导出同样不含已完成
        $export = $this->actingAs($staff)->get('/api/repairs/export');
        $base = $export->baseResponse ?? $export;
        $tmp = tempnam(sys_get_temp_dir(), 'repair-vis-xlsx').'.xlsx';
        file_put_contents($tmp, (string) $base->getContent());
        $text = collect(\PhpOffice\PhpSpreadsheet\IOFactory::load($tmp)
            ->getActiveSheet()->toArray())->flatten()->implode(' | ');
        $this->assertStringContainsString('REP-PENDING', $text);
        $this->assertStringNotContainsString('REP-DONE', $text);

        // 管理员全部可见
        $adminIds = collect($this->actingAs($admin)->getJson('/api/repairs')->json('data.list'))->pluck('id')->all();
        $this->assertContains($done->id, $adminIds, '管理员可见已完成报修');
    }

    public function test_staff_list_hides_done_repair_follows(): void
    {
        $staff = $this->staffWithMenu('repair-follow');
        $admin = $this->adminWithMenu('repair-follow');

        $pending = RepairFollow::create(['type' => 'pole', 'check_at' => now(), 'status' => 'pending', 'remark' => '跟修进行中']);
        $done = RepairFollow::create(['type' => 'pole', 'check_at' => now(), 'status' => 'done', 'remark' => '跟修已完成']);

        $ids = collect($this->actingAs($staff)->getJson('/api/repair-follows')->json('data.list'))->pluck('id')->all();
        $this->assertContains($pending->id, $ids);
        $this->assertNotContains($done->id, $ids, '工作人员列表不展示已完成跟修');

        $adminIds = collect($this->actingAs($admin)->getJson('/api/repair-follows')->json('data.list'))->pluck('id')->all();
        $this->assertContains($done->id, $adminIds, '管理员可见已完成跟修');
    }
}
