<?php

namespace Tests\Feature;

use App\Enums\Identity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/**
 * 时间维度数据权限回归：
 * - 房卡借售 / 人员来访 / 工作日志：工作人员、内保仅看当日；主管、管理员看全部历史
 * - 设施报修：工作人员、内保仅看含今天近 3 天；主管、管理员看全部历史
 * - 列表与导出同一口径，且不限人员（可见范围内所有人记录都能看到）
 */
class DataScopeByDateTest extends TestCase
{
    use RefreshDatabase;

    private function userOf(Identity $identity): User
    {
        $state = match ($identity) {
            Identity::Admin => User::factory()->admin(),
            Identity::Supervisor => User::factory()->supervisor(),
            Identity::Staff => User::factory(),
            Identity::Security => User::factory()->state(['identity' => Identity::Security->value]),
        };

        return $this->grantMenus($state->create(), self::MENU_KEYS);
    }

    /** 造 4 张表的跨日数据，用唯一标记串便于列表/导出断言 */
    private function seedRows(): array
    {
        $today = now()->toDateString();
        $d1 = now()->subDay()->toDateString();
        $d2 = now()->subDays(2)->toDateString();
        $d3 = now()->subDays(3)->toDateString();
        $old = now()->subDays(10)->toDateString();

        DB::table('room_cards')->insert([
            ['type' => 'borrow', 'happened_at' => $today, 'student_no' => 'CARD-TODAY', 'created_at' => now(), 'updated_at' => now()],
            ['type' => 'borrow', 'happened_at' => $d1, 'student_no' => 'CARD-YESTERDAY', 'created_at' => now(), 'updated_at' => now()],
            ['type' => 'borrow', 'happened_at' => $old, 'student_no' => 'CARD-OLD', 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('visitor_records')->insert([
            ['visit_date' => $today, 'visit_time' => '09:00', 'visitor_name' => 'VIS-TODAY', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()],
            ['visit_date' => $d1, 'visit_time' => '09:00', 'visitor_name' => 'VIS-YESTERDAY', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()],
            ['visit_date' => $old, 'visit_time' => '09:00', 'visitor_name' => 'VIS-OLD', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('work_records')->insert([
            ['record_date' => $today, 'type' => 'inspection', 'description' => 'WORK-TODAY', 'created_at' => now(), 'updated_at' => now()],
            ['record_date' => $d1, 'type' => 'inspection', 'description' => 'WORK-YESTERDAY', 'created_at' => now(), 'updated_at' => now()],
            ['record_date' => $old, 'type' => 'inspection', 'description' => 'WORK-OLD', 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('repairs')->insert([
            ['report_date' => $today, 'location' => 'REP-TODAY', 'category' => 'water', 'created_at' => now(), 'updated_at' => now()],
            ['report_date' => $d1, 'location' => 'REP-D1', 'category' => 'water', 'created_at' => now(), 'updated_at' => now()],
            ['report_date' => $d2, 'location' => 'REP-D2', 'category' => 'water', 'created_at' => now(), 'updated_at' => now()],
            ['report_date' => $d3, 'location' => 'REP-D3', 'category' => 'water', 'created_at' => now(), 'updated_at' => now()],
            ['report_date' => $old, 'location' => 'REP-OLD', 'category' => 'water', 'created_at' => now(), 'updated_at' => now()],
        ]);

        return compact('today', 'd1', 'd2', 'd3', 'old');
    }

    /** 列出某接口当前页/全部页的标记串集合 */
    private function listMarkers(User $user, string $uri, string $field): array
    {
        $sep = str_contains($uri, '?') ? '&' : '?';
        $res = $this->actingAs($user)->getJson($uri.$sep.'pageSize=100')->assertOk()->assertJsonPath('code', 0);

        return collect($res->json('data.list'))->pluck($field)->all();
    }

    private function xlsxText($response): string
    {
        $base = $response->baseResponse ?? $response;
        if ($base instanceof StreamedResponse) {
            ob_start();
            $base->sendContent();
            $bytes = (string) ob_get_clean();
        } else {
            $bytes = (string) $base->getContent();
        }
        $tmp = tempnam(sys_get_temp_dir(), 'scope-xlsx').'.xlsx';
        file_put_contents($tmp, $bytes);

        return collect(IOFactory::load($tmp)->getActiveSheet()->toArray())->flatten()->implode(' | ');
    }

    public function test_staff_and_security_see_only_today_and_last_3_days(): void
    {
        $this->seedRows();

        foreach ([Identity::Staff, Identity::Security] as $identity) {
            $user = $this->userOf($identity);
            // 工作日志 2026-12-31 起工作人员/内保仅看「本人当日」：把种子日志归属到当前身份用户
            DB::table('work_records')->update(['created_by' => $user->id]);

            $cards = $this->listMarkers($user, '/api/room-cards?type=borrow', 'student_no');
            $this->assertEquals(['CARD-TODAY'], $cards, $identity->value.' 房卡仅看当日');

            $visitors = $this->listMarkers($user, '/api/visitor-records', 'visitor_name');
            $this->assertEquals(['VIS-TODAY'], $visitors, $identity->value.' 来访仅看当日');

            $works = $this->listMarkers($user, '/api/work-records', 'description');
            $this->assertEquals(['WORK-TODAY'], $works, $identity->value.' 工作日志仅看当日');

            $repairs = $this->listMarkers($user, '/api/repairs', 'location');
            $this->assertEqualsCanonicalizing(['REP-TODAY', 'REP-D1', 'REP-D2'], $repairs, $identity->value.' 报修仅看含今天近 3 天');
        }
    }

    public function test_supervisor_and_admin_see_full_history(): void
    {
        $this->seedRows();

        foreach ([Identity::Supervisor, Identity::Admin] as $identity) {
            $user = $this->userOf($identity);

            $this->assertEqualsCanonicalizing(['CARD-TODAY', 'CARD-YESTERDAY', 'CARD-OLD'],
                $this->listMarkers($user, '/api/room-cards?type=borrow', 'student_no'));
            $this->assertEqualsCanonicalizing(['VIS-TODAY', 'VIS-YESTERDAY', 'VIS-OLD'],
                $this->listMarkers($user, '/api/visitor-records', 'visitor_name'));
            $this->assertEqualsCanonicalizing(['WORK-TODAY', 'WORK-YESTERDAY', 'WORK-OLD'],
                $this->listMarkers($user, '/api/work-records', 'description'));
            $this->assertEqualsCanonicalizing(['REP-TODAY', 'REP-D1', 'REP-D2', 'REP-D3', 'REP-OLD'],
                $this->listMarkers($user, '/api/repairs', 'location'));
        }
    }

    public function test_exports_follow_same_date_scope(): void
    {
        $this->seedRows();
        $staff = $this->userOf(Identity::Staff);
        $admin = $this->userOf(Identity::Admin);
        // 工作日志 staff 口径含「仅本人」：种子日志归属到 staff 用户
        DB::table('work_records')->update(['created_by' => $staff->id]);

        $visText = $this->xlsxText($this->actingAs($staff)->get('/api/visitor-records/export'));
        $this->assertStringContainsString('VIS-TODAY', $visText);
        $this->assertStringNotContainsString('VIS-YESTERDAY', $visText);
        $this->assertStringNotContainsString('VIS-OLD', $visText);

        $workText = $this->xlsxText($this->actingAs($staff)->get('/api/work-records/export'));
        $this->assertStringContainsString('WORK-TODAY', $workText);
        $this->assertStringNotContainsString('WORK-YESTERDAY', $workText);
        $this->assertStringNotContainsString('WORK-OLD', $workText);

        $repText = $this->xlsxText($this->actingAs($staff)->get('/api/repairs/export'));
        $this->assertStringContainsString('REP-TODAY', $repText);
        $this->assertStringContainsString('REP-D2', $repText);
        $this->assertStringNotContainsString('REP-D3', $repText);
        $this->assertStringNotContainsString('REP-OLD', $repText);

        // PDF 表单数据源（export-rows）同样受限
        $exportRows = $this->actingAs($staff)->getJson('/api/repairs/export-rows')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['REP-TODAY', 'REP-D1', 'REP-D2'], array_column($exportRows, 'location'));

        // 管理员导出含全部历史
        $adminVisText = $this->xlsxText($this->actingAs($admin)->get('/api/visitor-records/export'));
        $this->assertStringContainsString('VIS-OLD', $adminVisText);
        $adminRepText = $this->xlsxText($this->actingAs($admin)->get('/api/repairs/export'));
        $this->assertStringContainsString('REP-OLD', $adminRepText);
    }

    public function test_scope_limits_time_not_person(): void
    {
        $this->seedRows();
        // 由他人（不同 created_by）创建的当日记录，工作人员仍应可见
        $other = $this->userOf(Identity::Admin);
        DB::table('visitor_records')->where('visitor_name', 'VIS-TODAY')->update(['created_by' => $other->id]);

        $staff = $this->userOf(Identity::Staff);
        $this->assertEquals(['VIS-TODAY'], $this->listMarkers($staff, '/api/visitor-records', 'visitor_name'));
    }
}
