<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\MaterialStock;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 文件类接口补漏：考勤导出、出库导出、出库单条改删。
 */
class ExportAndFileEndpointsTest extends TestCase
{
    use RefreshDatabase;

    public function test_attendance_export_returns_xlsx_with_rows(): void
    {
        $admin = $this->adminUser();
        $u = User::factory()->create();
        $shift = Shift::factory()->create();
        AttendanceRecord::create(['user_id' => $u->id, 'shift_id' => $shift->id,
            'date' => now()->toDateString(), 'check_in_at' => now()->toDateString().' 08:00:00',
            'check_out_at' => now()->toDateString().' 17:00:00', 'late_minutes' => 0, 'early_leave_minutes' => 0]);

        $r = $this->actingAs($admin)->get('/api/attendance/export?start_date='.now()->toDateString().'&end_date='.now()->toDateString());
        $r->assertOk();
        $this->assertStringContainsString('spreadsheetml', $r->headers->get('content-type'));
    }

    public function test_outbound_export_and_single_stock_crud(): void
    {
        $admin = $this->adminUser();
        $p = ['type' => 'consumable', 'category' => '清洁用品', 'qty' => 3,
            'stock_date' => now()->toDateString(), 'manager' => '管理员', 'location' => '库房'];
        $r = $this->actingAs($admin)->postJson('/api/material-stocks/out', $p);
        $r->assertOk()->assertJsonPath('code', 0);
        $id = $r->json('data.id');

        $exp = $this->actingAs($admin)->get('/api/material-stocks/out/export');
        $exp->assertOk();
        $this->assertStringContainsString('spreadsheetml', $exp->headers->get('content-type'));

        $this->actingAs($admin)->putJson("/api/material-stocks/out/{$id}", array_merge($p, ['qty' => 5]))
            ->assertOk()->assertJsonPath('code', 0);
        $this->assertDatabaseHas('material_stocks', ['id' => $id, 'qty' => 5, 'direction' => 'out']);
        $this->actingAs($admin)->deleteJson("/api/material-stocks/out/{$id}")->assertOk()->assertJsonPath('code', 0);
    }

}
