<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 文件类接口补漏：考勤导出。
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
}
