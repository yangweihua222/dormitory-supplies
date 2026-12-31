<?php

namespace Tests\Feature;

use App\Enums\TodoStatus;
use App\Enums\TodoType;
use App\Models\AttendanceRecord;
use App\Models\LeaveBalance;
use App\Models\Repair;
use App\Models\PersonalMemo;
use App\Models\PersonalSummary;
use App\Models\Schedule;
use App\Models\Shift;
use App\Models\Todo;
use App\Models\TodoAssignee;
use App\Models\User;
use App\Models\Notice;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PersonalCenterTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_center_only_counts_my_assignment_and_my_completion(): void
    {
        Carbon::setTestNow('2026-12-10 18:00:00');
        $me = $this->staffUser();
        $other = $this->staffUser();
        $done = Todo::create(['type' => TodoType::REPAIR, 'title' => '我的已完成', 'status' => TodoStatus::COMPLETED, 'source_type' => Repair::class, 'source_id' => 0, 'created_by' => $me->id, 'completed_at' => now()]);
        TodoAssignee::create(['todo_id' => $done->id, 'user_id' => $me->id, 'completed_at' => now()]);
        TodoAssignee::create(['todo_id' => $done->id, 'user_id' => $other->id, 'completed_at' => null]);
        $pending = Todo::create(['type' => TodoType::CARD_RETURN, 'title' => '我的待办', 'status' => TodoStatus::PENDING, 'source_type' => Repair::class, 'source_id' => 0, 'created_by' => $me->id]);
        TodoAssignee::create(['todo_id' => $pending->id, 'user_id' => $me->id]);
        $foreign = Todo::create(['type' => TodoType::REPAIR, 'title' => '别人的待办', 'status' => TodoStatus::PENDING, 'source_type' => Repair::class, 'source_id' => 0, 'created_by' => $other->id]);
        TodoAssignee::create(['todo_id' => $foreign->id, 'user_id' => $other->id]);

        $this->actingAs($me)->getJson('/api/me/center')->assertOk()
            ->assertJsonPath('data.work.month_total', 2)
            ->assertJsonPath('data.work.month_done', 1)
            ->assertJsonPath('data.work.pending', 1)
            ->assertJsonPath('data.work.rate', 50)
            ->assertJsonCount(2, 'data.work.by_type');
    }

    public function test_workload_modules_follow_permissions_and_count_only_my_current_month(): void
    {
        Carbon::setTestNow('2026-12-10 18:00:00');
        $me = $this->grantMenus($this->staffUser(), ['room', 'card', 'repair']);
        $other = $this->staffUser();
        $room = \App\Models\Room::create(['room_code' => '101', 'room_no' => '101', 'type' => 'dorm', 'beds' => 4]);
        $acc = \App\Models\Accommodation::create(['room_id' => $room->id, 'student_no' => 'S1', 'name' => '张三', 'gender' => 'male', 'biz_type' => 'checkin', 'status' => 'living']);
        foreach (['arrange_checkin', 'arrange_checkin', 'checkin_complete', 'handover'] as $action) {
            \App\Models\AccommodationEvent::create(['accommodation_id' => $acc->id, 'action' => $action, 'operator_id' => $me->id, 'student_no' => 'S1', 'student_name' => '张三', 'occurred_at' => now()]);
        }
        \App\Models\AccommodationEvent::create(['accommodation_id' => $acc->id, 'action' => 'checkout', 'operator_id' => $other->id, 'student_no' => 'S2', 'occurred_at' => now()]);
        \App\Models\AccommodationEvent::create(['accommodation_id' => $acc->id, 'action' => 'checkout', 'operator_id' => $me->id, 'student_no' => 'S3', 'occurred_at' => '2026-11-30 23:59:59']);
        foreach (['borrow', 'resell', 'checkout'] as $type) {
            \App\Models\RoomCard::create(['type' => $type, 'happened_at' => today(), 'quantity' => 1, 'is_returned' => false, 'pay_method' => 'wechat', 'card_status' => 'active', 'created_by' => $me->id]);
        }
        \App\Models\RoomCard::create(['type' => 'borrow', 'happened_at' => today(), 'quantity' => 1, 'is_returned' => false, 'created_by' => $other->id]);
        Repair::create(['report_date' => today(), 'location' => '101', 'category' => 'water', 'sub_category' => '漏水', 'description' => '维修', 'reporter_id' => $me->id, 'follower_id' => $me->id, 'repair_status' => 'done', 'completed_at' => now(), 'completed_by' => $me->id]);
        Repair::create(['report_date' => today(), 'location' => '102', 'category' => 'water', 'sub_category' => '漏水', 'description' => '维修', 'reporter_id' => $me->id, 'follower_id' => $other->id, 'repair_status' => 'pending']);

        $response = $this->actingAs($me)->getJson('/api/me/center')->assertOk()
            ->assertJsonCount(3, 'data.work.modules')
            ->assertJsonPath('data.work.modules.0.key', 'accommodation');
        $modules = collect($response->json('data.work.modules'))->keyBy('key');
        $this->assertSame([1, 1, 0, 0, 1], collect($modules['accommodation']['metrics'])->pluck('count')->all());
        $this->assertSame([1, 1], collect($modules['card']['metrics'])->pluck('count')->all());
        $this->assertSame([1, 1], collect($modules['repair']['metrics'])->pluck('count')->all());
        $this->assertNotEmpty($response->json('data.work.recent_activity'));
    }

    /** 个人中心五项固定统计：口径与权限无关，失物招领占位计 0；出勤 normal 为有打卡且未迟到未早退 */
    public function test_center_statistics_five_items_and_normal_attendance(): void
    {
        Carbon::setTestNow('2026-12-10 18:00:00');
        $me = $this->staffUser();
        $other = $this->staffUser();

        // 工作日志：我 2 条、他人 1 条
        \App\Models\WorkRecord::create(['record_date' => today(), 'type' => 'other', 'description' => '我的记录1', 'created_by' => $me->id]);
        \App\Models\WorkRecord::create(['record_date' => today(), 'type' => 'other', 'description' => '我的记录2', 'created_by' => $me->id]);
        \App\Models\WorkRecord::create(['record_date' => today(), 'type' => 'other', 'description' => '他人记录', 'created_by' => $other->id]);

        // 住宿办理：我操作 3 次事件、他人 1 次
        $room = \App\Models\Room::create(['room_code' => '201', 'room_no' => '201', 'type' => 'dorm', 'beds' => 4]);
        $acc = \App\Models\Accommodation::create(['room_id' => $room->id, 'student_no' => 'S9', 'name' => '李四', 'gender' => 'male', 'biz_type' => 'checkin', 'status' => 'living']);
        foreach (['arrange_checkin', 'checkin_complete', 'handover'] as $action) {
            \App\Models\AccommodationEvent::create(['accommodation_id' => $acc->id, 'action' => $action, 'operator_id' => $me->id, 'student_no' => 'S9', 'student_name' => '李四', 'occurred_at' => now()]);
        }
        \App\Models\AccommodationEvent::create(['accommodation_id' => $acc->id, 'action' => 'checkout', 'operator_id' => $other->id, 'student_no' => 'S9', 'student_name' => '李四', 'occurred_at' => now()]);

        // 房卡借售：我 1 条、他人 1 条
        \App\Models\RoomCard::create(['type' => 'borrow', 'happened_at' => today(), 'quantity' => 1, 'is_returned' => false, 'pay_method' => 'wechat', 'card_status' => 'active', 'created_by' => $me->id]);
        \App\Models\RoomCard::create(['type' => 'borrow', 'happened_at' => today(), 'quantity' => 1, 'is_returned' => false, 'pay_method' => 'wechat', 'card_status' => 'active', 'created_by' => $other->id]);

        // 设施报修按「我完成的」：completed_by=我 1 条；我报修但未由我完成 1 条（不计）
        Repair::create(['report_date' => today(), 'location' => '201', 'category' => 'water', 'sub_category' => '漏水', 'description' => '完成', 'reporter_id' => $me->id, 'completed_at' => now(), 'completed_by' => $me->id]);
        Repair::create(['report_date' => today(), 'location' => '202', 'category' => 'water', 'sub_category' => '漏水', 'description' => '未完成', 'reporter_id' => $me->id, 'repair_status' => 'pending']);

        // 出勤：一个正常班（有打卡、未迟到未早退）、一个迟到班、一个早退班、一个缺勤班
        $shift = Shift::factory()->create(['check_in_time' => '08:00:00', 'check_out_time' => '17:00:00']);
        foreach (['2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04'] as $date) {
            Schedule::create(['user_id' => $me->id, 'shift_id' => $shift->id, 'date' => $date, 'status' => 'normal']);
        }
        AttendanceRecord::create(['user_id' => $me->id, 'shift_id' => $shift->id, 'date' => '2026-12-01', 'check_in_at' => '2026-12-01 08:00:00', 'late_minutes' => 0, 'early_leave_minutes' => 0]);
        AttendanceRecord::create(['user_id' => $me->id, 'shift_id' => $shift->id, 'date' => '2026-12-02', 'check_in_at' => '2026-12-02 08:10:00', 'late_minutes' => 10]);
        AttendanceRecord::create(['user_id' => $me->id, 'shift_id' => $shift->id, 'date' => '2026-12-03', 'check_in_at' => '2026-12-03 08:00:00', 'early_leave_minutes' => 10]);

        $response = $this->actingAs($me)->getJson('/api/me/center')->assertOk();
        $stats = collect($response->json('data.work.statistics'))->keyBy('key');
        $this->assertSame([2, 3, 1, 1, 0], $stats->pluck('count')->all());
        $this->assertSame('工作日志', $stats['work-record']['label']);
        $this->assertSame('失物招领', $stats['lost-found']['label']);
        $response->assertJsonPath('data.attendance.normal', 1)
            ->assertJsonPath('data.attendance.late', 1)
            ->assertJsonPath('data.attendance.early', 1)
            ->assertJsonPath('data.attendance.absent', 1);
    }

    public function test_center_attendance_excludes_leave_and_ongoing_and_week_is_seven_days(): void
    {
        Carbon::setTestNow('2026-12-10 16:00:00');
        $me = $this->staffUser();
        $shift = Shift::factory()->create(['check_in_time' => '08:00:00', 'check_out_time' => '17:00:00']);
        foreach (['2026-12-01', '2026-12-02', '2026-12-03', '2026-12-10', '2026-12-11'] as $date) {
            Schedule::create(['user_id' => $me->id, 'shift_id' => $shift->id, 'date' => $date, 'status' => 'normal']);
        }
        AttendanceRecord::create(['user_id' => $me->id, 'shift_id' => $shift->id, 'date' => '2026-12-01', 'check_in_at' => '2026-12-01 08:00:00', 'late_minutes' => 5]);
        Schedule::whereDate('date', '2026-12-02')->update(['status' => 'leave']);
        Schedule::whereDate('date', '2026-12-11')->update(['status' => 'leave']);
        LeaveBalance::create(['user_id' => $me->id, 'total_days' => 10, 'remain_days' => 7.5]);

        $this->actingAs($me)->getJson('/api/me/center')->assertOk()
            ->assertJsonPath('data.attendance.expected', 2)
            ->assertJsonPath('data.attendance.actual', 1)
            ->assertJsonPath('data.attendance.late', 1)
            ->assertJsonPath('data.attendance.early', 0)
            ->assertJsonPath('data.attendance.late_early_rate', 50)
            ->assertJsonPath('data.attendance.absent', 1)
            ->assertJsonPath('data.attendance.leave', 1)
            ->assertJsonPath('data.attendance.ongoing', 1)
            ->assertJsonPath('data.leave_balance.remain_days', 7.5)
            ->assertJsonCount(7, 'data.week_schedules');
    }

    public function test_late_early_rate_counts_both_same_shift_and_can_exceed_hundred(): void
    {
        Carbon::setTestNow('2026-12-10 16:00:00');
        $me = $this->staffUser();
        $shift = Shift::factory()->create(['check_in_time' => '08:00:00', 'check_out_time' => '17:00:00']);
        Schedule::create(['user_id' => $me->id, 'shift_id' => $shift->id, 'date' => '2026-12-01', 'status' => 'normal']);
        // 同一班次既迟到又早退：late=1、early=1，分母 expected=1 → 200%
        AttendanceRecord::create([
            'user_id' => $me->id, 'shift_id' => $shift->id, 'date' => '2026-12-01',
            'check_in_at' => '2026-12-01 08:10:00', 'late_minutes' => 10, 'early_leave_minutes' => 15,
        ]);

        $this->actingAs($me)->getJson('/api/me/center')->assertOk()
            ->assertJsonPath('data.attendance.expected', 1)
            ->assertJsonPath('data.attendance.late', 1)
            ->assertJsonPath('data.attendance.early', 1)
            ->assertJsonPath('data.attendance.late_early_rate', 200);
    }

    public function test_late_early_rate_is_zero_when_no_expected_shifts(): void
    {
        Carbon::setTestNow('2026-12-10 16:00:00');
        $me = $this->staffUser();

        $this->actingAs($me)->getJson('/api/me/center')->assertOk()
            ->assertJsonPath('data.attendance.expected', 0)
            ->assertJsonPath('data.attendance.late_early_rate', 0);
    }

    public function test_memos_are_private_crud_and_pinned_first(): void
    {
        $me = $this->staffUser();
        $other = $this->staffUser();
        $a = PersonalMemo::create(['user_id' => $me->id, 'title' => '普通', 'content' => '内容']);
        $b = PersonalMemo::create(['user_id' => $me->id, 'title' => '置顶', 'content' => '内容', 'is_pinned' => true]);
        $foreign = PersonalMemo::create(['user_id' => $other->id, 'title' => '别人的', 'content' => '秘密']);

        $this->actingAs($me)->getJson('/api/me/memos')->assertOk()->assertJsonCount(2, 'data.list')
            ->assertJsonPath('data.list.0.id', $b->id);
        $this->actingAs($me)->putJson("/api/me/memos/{$a->id}", ['title' => '修改', 'content' => '新内容', 'is_pinned' => true])->assertJsonPath('code', 0);
        $this->actingAs($me)->putJson("/api/me/memos/{$foreign->id}", ['title' => '越权', 'content' => '越权'])->assertJsonPath('code', 1002);
        $this->actingAs($me)->deleteJson("/api/me/memos/{$foreign->id}")->assertJsonPath('code', 1002);
        $this->actingAs($me)->deleteJson("/api/me/memos/{$a->id}")->assertJsonPath('code', 0);
    }

    public function test_summary_upload_crud_and_attachment_ownership(): void
    {
        Storage::fake('local');
        $me = $this->staffUser();
        $other = $this->staffUser();
        $file = UploadedFile::fake()->createWithContent('总结.pdf', '%PDF-1.4 test');
        $up = $this->actingAs($me)->postJson('/api/me/summaries/upload', ['file' => $file])->assertJsonPath('code', 0);
        $attachmentId = $up->json('data.id');
        $payload = ['title' => '十二月总结', 'period_type' => 'month', 'period_start' => '2026-12-01', 'period_end' => '2026-12-31', 'attachment_id' => $attachmentId, 'photo_type' => 'work'];
        $id = $this->actingAs($me)->postJson('/api/me/summaries', $payload)->assertJsonPath('code', 0)->json('data.id');
        $this->assertDatabaseHas('personal_summaries', ['id' => $id, 'user_id' => $me->id, 'attachment_id' => $attachmentId]);
        $this->actingAs($me)->putJson("/api/me/summaries/{$id}", ['title' => '简化后的总结', 'photo_type' => 'work'])->assertJsonPath('code', 0)
            ->assertJsonPath('data.period_type', 'month')->assertJsonPath('data.period_start', '2026-12-01');
        $this->assertDatabaseHas('personal_summaries', ['id' => $id, 'title' => '简化后的总结']);
        $this->actingAs($other)->getJson("/api/me/summaries/{$id}/download")->assertJsonPath('code', 1002);
        $this->actingAs($other)->deleteJson("/api/me/summaries/{$id}")->assertJsonPath('code', 1002);
        $this->actingAs($me)->get("/api/me/summaries/{$id}/preview")->assertHeader('content-disposition', "inline; filename*=UTF-8''%E6%80%BB%E7%BB%93.pdf");
        $this->actingAs($me)->deleteJson("/api/me/summaries/{$id}")->assertJsonPath('code', 0);
        $this->assertDatabaseMissing('personal_summaries', ['id' => $id]);
        $this->assertDatabaseMissing('attachments', ['id' => $attachmentId]);

        $up2 = $this->actingAs($me)->postJson('/api/me/summaries/upload', ['file' => UploadedFile::fake()->createWithContent('周报.pdf', '%PDF-1.4 test')])->assertJsonPath('code', 0);
        $this->actingAs($me)->postJson('/api/me/summaries', ['title' => '仅标题和附件', 'attachment_id' => $up2->json('data.id')])
            ->assertJsonPath('code', 2001);
        $this->actingAs($me)->postJson('/api/me/summaries', ['title' => '仅标题和附件', 'attachment_id' => $up2->json('data.id'), 'photo_type' => 'meeting'])
            ->assertJsonPath('code', 0)->assertJsonPath('data.period_type', 'custom')
            ->assertJsonPath('data.period_start', now()->toDateString())->assertJsonPath('data.period_end', now()->toDateString());
    }

    public function test_summary_photos_multi_upload_shared_optional_type_and_private_preview(): void
    {
        Storage::fake('local');
        $me = $this->staffUser();
        $other = $this->staffUser();
        $up = $this->actingAs($me)->postJson('/api/me/summaries/photos/upload', [
            'files' => [
                UploadedFile::fake()->image('工作1.jpg'),
                UploadedFile::fake()->image('工作2.jpg'),
            ],
        ])->assertJsonPath('code', 0);
        $this->assertCount(2, $up->json('data'));
        $photoIds = collect($up->json('data'))->pluck('id')->all();
        $this->assertDatabaseCount('attachments', 2);
        $id = $this->actingAs($me)->postJson('/api/me/summaries', [
            'title' => '照片总结', 'photo_type' => 'work', 'photo_attachment_ids' => $photoIds,
        ])->assertJsonPath('code', 0)->assertJsonPath('data.photo_type_label', '工作照片')
            ->assertJsonCount(2, 'data.photos')->json('data.id');

        $this->actingAs($other)->get("/api/me/summaries/{$id}/photos/{$photoIds[0]}/preview")->assertStatus(403);
        $this->actingAs($me)->get("/api/me/summaries/{$id}/photos/{$photoIds[0]}/preview")->assertOk()
            ->assertHeader('content-type', 'image/jpeg');

        // 整组统一改类型，并移除一张照片
        $this->actingAs($me)->putJson("/api/me/summaries/{$id}", [
            'title' => '照片总结', 'photo_type' => 'training', 'photo_attachment_ids' => [$photoIds[1]],
        ])->assertJsonPath('code', 0)->assertJsonPath('data.photo_type_label', '培训照片')->assertJsonCount(1, 'data.photos');
        $this->assertDatabaseMissing('attachments', ['id' => $photoIds[0]]);

        // 照片类型必选：清空/缺省被拒，改回有效值成功；总结文件仍独立保留
        $file = UploadedFile::fake()->createWithContent('总结.pdf', '%PDF-1.4 test');
        $attachmentId = $this->actingAs($me)->postJson('/api/me/summaries/upload', ['file' => $file])->json('data.id');
        $this->actingAs($me)->putJson("/api/me/summaries/{$id}", [
            'title' => '照片总结', 'photo_type' => null, 'attachment_id' => $attachmentId,
        ])->assertJsonPath('code', 2001);
        $this->actingAs($me)->putJson("/api/me/summaries/{$id}", [
            'title' => '照片总结', 'photo_type' => 'meeting', 'attachment_id' => $attachmentId,
        ])->assertJsonPath('code', 0)->assertJsonPath('data.photo_type_label', '参会照片')->assertJsonCount(1, 'data.photos');
        $this->actingAs($me)->deleteJson("/api/me/summaries/{$id}")->assertJsonPath('code', 0);
        $this->assertDatabaseMissing('attachments', ['id' => $photoIds[1]]);
        $this->assertDatabaseMissing('attachments', ['id' => $attachmentId]);
    }

    public function test_notice_reading_is_open_to_all_but_publishing_requires_menu(): void
    {
        $outsider = $this->grantMenus($this->staffUser(), 'dashboard');
        $reader = $this->grantMenus($this->staffUser(), 'notice');
        $manager = $this->grantMenus($this->staffUser(), 'notice');
        $this->actingAs($outsider)->postJson('/api/notices', ['title' => '越权发布', 'content' => '内容'])->assertStatus(403);
        $id = $this->actingAs($manager)->postJson('/api/notices', ['title' => '通知', 'content' => '全员通知'])->assertJsonPath('code', 0)->json('data.id');
        $this->actingAs($manager)->postJson("/api/notices/{$id}/publish")->assertJsonPath('code', 0);
        // 查看公告全员可用，与是否勾选 notice 菜单权限无关（未读标记按人隔离）
        $this->actingAs($outsider)->getJson('/api/notices')->assertOk()->assertJsonCount(1, 'data.list')->assertJsonPath('data.list.0.is_read', false);
        $this->actingAs($outsider)->getJson("/api/notices/{$id}")->assertOk()->assertJsonPath('data.is_read', true);
        $this->actingAs($outsider)->postJson('/api/notices/read-all')->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($reader)->getJson('/api/notices')->assertOk()->assertJsonCount(1, 'data.list')->assertJsonPath('data.list.0.is_read', false);
        $this->actingAs($reader)->getJson("/api/notices/{$id}")->assertOk()->assertJsonPath('data.is_read', true);
        $this->actingAs($manager)->getJson('/api/notices')->assertJsonPath('data.list.0.is_read', false);
        $this->actingAs($reader)->getJson('/api/me/center')
            ->assertJsonPath('data.notices.0.title', '通知')
            ->assertJsonPath('data.notices.0.content_summary', '全员通知');
    }

    public function test_notice_publish_status_filter_and_dashboard_only_published(): void
    {
        $manager = $this->grantMenus($this->staffUser(), 'notice');
        // 无 notice 菜单者：也能查看公告，但只看得到已发布（草稿/撤回不可见）
        $reader = $this->grantMenus($this->staffUser(), 'dashboard');

        // 三条：已发布 A、草稿 B、已发布 C 后撤回
        $a = $this->actingAs($manager)->postJson('/api/notices', ['title' => '已发布A', 'content' => 'x'])->json('data.id');
        $this->actingAs($manager)->postJson("/api/notices/{$a}/publish")->assertJsonPath('code', 0);
        $b = $this->actingAs($manager)->postJson('/api/notices', ['title' => '草稿B', 'content' => 'y'])->json('data.id');
        $c = $this->actingAs($manager)->postJson('/api/notices', ['title' => '撤回C', 'content' => 'z'])->json('data.id');
        $this->actingAs($manager)->postJson("/api/notices/{$c}/publish")->assertJsonPath('code', 0);
        $this->actingAs($manager)->postJson("/api/notices/{$c}/withdraw")->assertJsonPath('code', 0);

        // 管理者看全部 3 条，按发布状态二分
        $this->actingAs($manager)->getJson('/api/notices')->assertJsonCount(3, 'data.list');
        $this->actingAs($manager)->getJson('/api/notices?status=published')
            ->assertJsonCount(1, 'data.list')->assertJsonPath('data.list.0.title', '已发布A');
        $this->actingAs($manager)->getJson('/api/notices?status=unpublished')
            ->assertJsonCount(2, 'data.list');

        // 无 notice 菜单者也能查看公告列表，但仅已发布 A（草稿/撤回不可见）
        $this->actingAs($reader)->getJson('/api/notices')
            ->assertOk()->assertJsonCount(1, 'data.list')->assertJsonPath('data.list.0.title', '已发布A');
        $this->actingAs($reader)->getJson("/api/notices/{$b}")->assertJsonPath('code', 1002);

        // 工作台公告只展示已发布：仅 A，无草稿/撤回（无菜单也能看）
        $this->actingAs($reader)->getJson('/api/me/center')
            ->assertJsonCount(1, 'data.notices')
            ->assertJsonPath('data.notices.0.title', '已发布A');

    }

    /** 工作台通知公告卡未读徽标：notice_unread 按全部已发布公告统计、按人隔离（2026-12-31） */
    public function test_center_notice_unread_counts_published_unread_per_user(): void
    {
        $manager = $this->grantMenus($this->staffUser(), 'notice');
        $reader = $this->grantMenus($this->staffUser(), 'dashboard');

        $ids = [];
        foreach (['公告一', '公告二', '公告三'] as $title) {
            $id = $this->actingAs($manager)->postJson('/api/notices', ['title' => $title, 'content' => 'x'])->json('data.id');
            $this->actingAs($manager)->postJson("/api/notices/{$id}/publish")->assertJsonPath('code', 0);
            $ids[] = $id;
        }
        // 撤回的不计未读
        $this->actingAs($manager)->postJson("/api/notices/{$ids[2]}/withdraw")->assertJsonPath('code', 0);

        // 未读=已发布且本人未读：3 条发布、1 条撤回 → 2
        $this->actingAs($reader)->getJson('/api/me/center')->assertOk()
            ->assertJsonPath('data.notice_unread', 2);

        // 读掉一条 → 1
        $this->actingAs($reader)->getJson("/api/notices/{$ids[0]}")->assertOk();
        $this->actingAs($reader)->getJson('/api/me/center')->assertOk()
            ->assertJsonPath('data.notice_unread', 1);

        // 一键已读 → 0；发布人自己未读仍为 2（按人隔离）
        $this->actingAs($reader)->postJson('/api/notices/read-all')->assertOk();
        $this->actingAs($reader)->getJson('/api/me/center')->assertOk()
            ->assertJsonPath('data.notice_unread', 0);
        $this->actingAs($manager)->getJson('/api/me/center')->assertOk()
            ->assertJsonPath('data.notice_unread', 2);
    }

    public function test_work_notes_admin_sees_edits_deletes_all_and_staff_only_self(): void
    {
        $admin = $this->adminUser();
        $me = $this->staffUser();
        $other = $this->staffUser();

        $mine = PersonalSummary::create([
            'user_id' => $me->id, 'title' => '我的点滴', 'period_type' => 'custom',
            'period_start' => '2026-12-01', 'period_end' => '2026-12-01',
        ]);
        $theirs = PersonalSummary::create([
            'user_id' => $other->id, 'title' => '他人的点滴', 'period_type' => 'custom',
            'period_start' => '2026-12-02', 'period_end' => '2026-12-02',
        ]);

        // 普通用户只看自己，传 user_id 参数无效，且不能改删他人
        $this->actingAs($me)->getJson('/api/me/summaries')
            ->assertJsonPath('code', 0)->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.list.0.id', $mine->id);
        $this->actingAs($me)->getJson("/api/me/summaries?user_id={$other->id}")
            ->assertJsonPath('data.total', 1)->assertJsonPath('data.list.0.id', $mine->id);
        $this->actingAs($me)->putJson("/api/me/summaries/{$theirs->id}", ['title' => '篡改'])
            ->assertJsonPath('code', 1002);
        $this->actingAs($me)->deleteJson("/api/me/summaries/{$theirs->id}")
            ->assertJsonPath('code', 1002);

        // 管理员看全部人、按时间倒序、带所属人姓名
        $this->actingAs($admin)->getJson('/api/me/summaries')
            ->assertJsonPath('code', 0)->assertJsonPath('data.total', 2)
            ->assertJsonCount(2, 'data.list')
            ->assertJsonPath('data.list.0.id', $theirs->id)
            ->assertJsonPath('data.list.0.user_name', $other->username)
            ->assertJsonPath('data.list.1.user_name', $me->username);

        // 管理员可编辑、删除他人的工作照片，但归属 user_id 不变
        $this->actingAs($admin)->putJson("/api/me/summaries/{$theirs->id}", ['title' => '管理员修订', 'photo_type' => 'work'])
            ->assertJsonPath('code', 0)->assertJsonPath('data.title', '管理员修订');
        $this->assertDatabaseHas('personal_summaries', [
            'id' => $theirs->id, 'user_id' => $other->id, 'title' => '管理员修订',
        ]);
        $this->actingAs($admin)->deleteJson("/api/me/summaries/{$theirs->id}")
            ->assertJsonPath('code', 0);
        $this->assertDatabaseMissing('personal_summaries', ['id' => $theirs->id]);
    }

    public function test_duty_calendar_is_readable_by_all_without_schedule_menu(): void
    {
        Carbon::setTestNow('2026-12-10 10:00:00');
        $me = $this->staffUser(); // 无 menu:schedule 权限
        $colleague = $this->staffUser();
        $shift = Shift::factory()->create();
        $schedule = Schedule::factory()->create([
            'user_id' => $colleague->id,
            'shift_id' => $shift->id,
            'date' => '2026-12-15',
        ]);

        $res = $this->actingAs($me)->getJson('/api/me/duty-calendar?year=2026&month=12');
        $res->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.year', 2026)
            ->assertJsonPath('data.month', 12)
            ->assertJsonCount(31, 'data.days');

        $day = collect($res->json('data.days'))->firstWhere('date', '2026-12-15');
        $this->assertNotNull($day);
        $this->assertSame($schedule->id, $day['cells'][0]['id']);
        $this->assertSame($colleague->id, $day['cells'][0]['user_id']);
        $this->assertSame($shift->name, $day['cells'][0]['shift_name']);

        // 无效月份返回校验失败
        $this->actingAs($me)->getJson('/api/me/duty-calendar?year=2026&month=13')
            ->assertJsonPath('code', 422);
    }

    /** 待办流只展示未完成：已完成事项不进 list 与分页，但 done/rate 字段保留兼容 */
    public function test_todo_feed_lists_only_pending(): void
    {
        Carbon::setTestNow('2026-12-10 10:00:00');
        $me = $this->staffUser();

        $pending = Todo::create(['type' => TodoType::REPAIR, 'title' => '待办甲', 'status' => TodoStatus::PENDING,
            'source_type' => Repair::class, 'source_id' => 1, 'created_by' => $me->id]);
        TodoAssignee::create(['todo_id' => $pending->id, 'user_id' => $me->id]);
        $done = Todo::create(['type' => TodoType::REPAIR, 'title' => '已完成乙', 'status' => TodoStatus::COMPLETED,
            'completed_at' => now(), 'source_type' => Repair::class, 'source_id' => 2, 'created_by' => $me->id]);
        TodoAssignee::create(['todo_id' => $done->id, 'user_id' => $me->id, 'completed_at' => now()]);
        $doneYesterday = Todo::create(['type' => TodoType::REPAIR, 'title' => '昨日已完成丙', 'status' => TodoStatus::COMPLETED,
            'completed_at' => now()->subDay(), 'source_type' => Repair::class, 'source_id' => 3, 'created_by' => $me->id]);
        TodoAssignee::create(['todo_id' => $doneYesterday->id, 'user_id' => $me->id, 'completed_at' => now()->subDay()]);

        $res = $this->actingAs($me)->getJson('/api/todos')->assertOk()->assertJsonPath('code', 0);
        $this->assertSame([$pending->id], collect($res->json('data.list'))->pluck('id')->all());
        $this->assertSame(1, $res->json('data.pending'));
        $this->assertSame(1, $res->json('data.total'));
        $this->assertSame(2, $res->json('data.done'), 'done 字段保留历史累计口径但不进列表');
        $this->assertSame(1, $res->json('data.done_today'), 'done_today 只统计当日完成的待办');
    }

    /** 当日工作汇总只收「点击完成」的待办：房卡归还 / 来访离开按待办完成进入，登记类记录不再直接进入 */
    public function test_today_activity_appends_completed_actions_without_duplicates(): void
    {
        Carbon::setTestNow('2026-12-10 15:00:00');
        $me = $this->staffUser();
        $this->grantMenus($me, ['card', 'visitor']);

        // 房卡归还：当天借出且当天归还也只出「房卡归还」一条（借出登记本身不进汇总）
        $card = \App\Models\RoomCard::create(['type' => 'borrow', 'happened_at' => today(),
            'quantity' => 1, 'is_returned' => true, 'student_no' => 'S88', 'name' => '赵六',
            'created_by' => $me->id]);
        $cardTodo = Todo::create(['type' => TodoType::CARD_RETURN, 'title' => '房卡归还提醒', 'status' => TodoStatus::COMPLETED,
            'completed_at' => now(), 'source_type' => \App\Models\RoomCard::class, 'source_id' => $card->id, 'created_by' => $me->id]);
        TodoAssignee::create(['todo_id' => $cardTodo->id, 'user_id' => $me->id, 'completed_at' => now()]);

        // 当日来访「王五」：登记不进汇总，点击完成离开待办 → 来访离开：王五
        $visitor = \App\Models\VisitorRecord::create(['visit_date' => today(), 'visit_time' => '10:00', 'visitor_name' => '王五',
            'created_by' => $me->id, 'status' => \App\Models\VisitorRecord::STATUS_COMPLETED]);
        $visitorTodo = Todo::create(['type' => TodoType::VISITOR, 'title' => '人员来访待离开：王五', 'status' => TodoStatus::COMPLETED,
            'completed_at' => now(), 'source_type' => \App\Models\VisitorRecord::class, 'source_id' => $visitor->id, 'created_by' => $me->id]);
        TodoAssignee::create(['todo_id' => $visitorTodo->id, 'user_id' => $me->id, 'completed_at' => now()]);

        // 昨日登记、今日离开的访客「李四」：同上只出「来访离开：李四」
        $oldVisitor = \App\Models\VisitorRecord::create(['visit_date' => '2026-12-09', 'visit_time' => '10:00', 'visitor_name' => '李四',
            'created_by' => $me->id, 'status' => \App\Models\VisitorRecord::STATUS_COMPLETED]);
        \Illuminate\Support\Facades\DB::table('visitor_records')->where('id', $oldVisitor->id)
            ->update(['created_at' => '2026-12-09 10:00:00']);
        $oldTodo = Todo::create(['type' => TodoType::VISITOR, 'title' => '人员来访待离开：李四', 'status' => TodoStatus::COMPLETED,
            'completed_at' => now(), 'source_type' => \App\Models\VisitorRecord::class, 'source_id' => $oldVisitor->id, 'created_by' => $me->id]);
        TodoAssignee::create(['todo_id' => $oldTodo->id, 'user_id' => $me->id, 'completed_at' => now()]);

        $titles = collect($this->actingAs($me)->getJson('/api/me/center')->assertOk()
            ->json('data.today_activity'))->pluck('title')->all();

        $this->assertContains('房卡归还：S88 赵六', $titles);
        $this->assertContains('来访离开：王五', $titles);
        $this->assertContains('来访离开：李四', $titles);
        $this->assertNotContains('人员来访：王五', $titles, '来访登记不再直接进入汇总');
        $this->assertCount(3, $titles);
    }

    /** 所有当天点击完成的待办都进入当日汇总，即使没有对应业务记录或菜单权限 */
    public function test_today_activity_includes_every_completed_todo(): void
    {
        Carbon::setTestNow('2026-12-10 15:00:00');
        $me = $this->staffUser();
        $todo = Todo::create([
            'type' => TodoType::HANDOVER,
            'title' => '交接：张三 101',
            'content' => '交给下一班继续处理',
            'status' => TodoStatus::PENDING,
            'source_type' => Repair::class,
            'source_id' => 0,
            'created_by' => $me->id,
        ]);
        TodoAssignee::create(['todo_id' => $todo->id, 'user_id' => $me->id]);

        $this->actingAs($me)->postJson("/api/todos/{$todo->id}/complete")->assertOk()->assertJsonPath('code', 0);
        $this->actingAs($me)->getJson('/api/me/center')->assertOk()
            ->assertJsonPath('data.today_activity.0.type', 'handover')
            ->assertJsonPath('data.today_activity.0.type_label', '宿舍交接')
            ->assertJsonPath('data.today_activity.0.title', '交接：张三 101')
            ->assertJsonPath('data.today_activity.0.detail.0.value', '交给下一班继续处理');
    }

    /** 当日汇总已读/未读：完成待办后未读，本人点击详情即已读，按人隔离（2026-12-31） */
    public function test_today_activity_mark_read_on_detail_open(): void
    {
        Carbon::setTestNow('2026-12-10 15:00:00');
        $me = $this->staffUser();
        $other = $this->staffUser();
        $todo = Todo::create([
            'type' => TodoType::HANDOVER, 'title' => '交接：张三 101', 'status' => TodoStatus::PENDING,
            'source_type' => Repair::class, 'source_id' => 0, 'created_by' => $me->id,
        ]);
        TodoAssignee::create(['todo_id' => $todo->id, 'user_id' => $me->id]);
        TodoAssignee::create(['todo_id' => $todo->id, 'user_id' => $other->id]);
        $this->actingAs($me)->postJson("/api/todos/{$todo->id}/complete")->assertOk();
        // 另一接收人视为同时完成（同一待办由完成动作统一落 completed_at）
        TodoAssignee::where('todo_id', $todo->id)->where('user_id', $other->id)->update(['completed_at' => now()]);

        // 完成后未读
        $row = $this->actingAs($me)->getJson('/api/me/center')->assertOk()->json('data.today_activity.0');
        $this->assertSame($todo->id, $row['todo_id']);
        $this->assertFalse($row['is_read']);

        // 点击详情标记已读：接口幂等，本地状态转已读
        $this->actingAs($me)->postJson('/api/me/activity-read', ['todo_id' => $todo->id])
            ->assertOk()->assertJsonPath('data.marked', true);
        $this->actingAs($me)->getJson('/api/me/center')->assertOk()
            ->assertJsonPath('data.today_activity.0.is_read', true);

        // 重复标记不报错
        $this->actingAs($me)->postJson('/api/me/activity-read', ['todo_id' => $todo->id])->assertOk();

        // 按人隔离：另一接收人仍是未读
        $this->actingAs($other)->getJson('/api/me/center')->assertOk()
            ->assertJsonPath('data.today_activity.0.is_read', false);
    }

    /** 同一次维修的报修完成记录与待办完成记录只展示一条 */
    public function test_today_activity_deduplicates_same_repair_by_source_id(): void
    {
        Carbon::setTestNow('2026-12-10 15:00:00');
        $me = $this->grantMenus($this->staffUser(), ['repair']);
        $repair = Repair::create([
            'report_date' => today(), 'location' => '公共区域', 'category' => 'water',
            'sub_category' => '堵塞', 'description' => '洗手池堵塞', 'reporter_id' => $me->id,
            'follower_id' => $me->id, 'repair_status' => 'done', 'completed_at' => now(), 'completed_by' => $me->id,
        ]);
        $todo = Todo::create([
            'type' => TodoType::REPAIR, 'title' => '维修待办：公共区域 堵塞', 'status' => TodoStatus::COMPLETED,
            'source_type' => Repair::class, 'source_id' => $repair->id, 'created_by' => $me->id, 'completed_at' => now(),
        ]);
        TodoAssignee::create(['todo_id' => $todo->id, 'user_id' => $me->id, 'completed_at' => now()]);

        $rows = $this->actingAs($me)->getJson('/api/me/center')->assertOk()->json('data.today_activity');
        $repairRows = collect($rows)->filter(fn ($row) => $row['type'] === 'repair')->values();
        $this->assertCount(1, $repairRows, '同一次维修不能同时从报修表和待办各展示一次');
        $this->assertSame('报修完成：公共区域', $repairRows[0]['title']);
    }

    /** 不同维修即使标题相同也各自保留，不能按标题误去重 */
    public function test_today_activity_keeps_distinct_repairs_with_same_title(): void
    {
        Carbon::setTestNow('2026-12-10 15:00:00');
        $me = $this->staffUser();
        foreach (['第一条维修', '第二条维修'] as $description) {
            $repair = Repair::create([
                'report_date' => today(), 'location' => '办公区', 'category' => 'water',
                'sub_category' => '堵塞', 'description' => $description, 'reporter_id' => $me->id,
                'follower_id' => $me->id, 'repair_status' => 'done', 'completed_at' => now(), 'completed_by' => $me->id,
            ]);
            $todo = Todo::create([
                'type' => TodoType::REPAIR, 'title' => '维修待办：办公区 堵塞', 'status' => TodoStatus::COMPLETED,
                'source_type' => Repair::class, 'source_id' => $repair->id, 'created_by' => $me->id, 'completed_at' => now(),
            ]);
            TodoAssignee::create(['todo_id' => $todo->id, 'user_id' => $me->id, 'completed_at' => now()]);
        }

        $rows = $this->actingAs($me)->getJson('/api/me/center')->assertOk()->json('data.today_activity');
        $this->assertCount(2, $rows);
        $this->assertSame(['报修完成：办公区', '报修完成：办公区'], array_column($rows, 'title'));
    }

    /** 当日汇总只收待办完成：住宿直接办理（入住/调宿/退宿）与发起移交均不进入，交接待办点击完成才计入 */
    public function test_today_activity_only_contains_completed_todos(): void
    {
        Carbon::setTestNow('2026-12-10 15:00:00');
        $me = $this->grantMenus($this->staffUser(), ['room']);
        $room = \App\Models\Room::create(['room_code' => '101', 'room_no' => '101', 'type' => 'dorm', 'beds' => 4]);
        $acc = \App\Models\Accommodation::create(['room_id' => $room->id, 'student_no' => 'S1', 'name' => '张三',
            'gender' => 'male', 'biz_type' => 'checkin', 'status' => 'living']);

        foreach (['handover', 'checkin_complete', 'transfer', 'checkout'] as $action) {
            \App\Models\AccommodationEvent::create(['accommodation_id' => $acc->id, 'action' => $action,
                'operator_id' => $me->id, 'student_no' => 'S1', 'student_name' => '张三',
                'room_no' => '101', 'occurred_at' => now()]);
        }

        // 交接待办由接收人点击完成 → 进入汇总
        $todo = Todo::create(['type' => TodoType::HANDOVER, 'title' => '交接：张三 101', 'status' => TodoStatus::PENDING,
            'source_type' => \App\Models\Accommodation::class, 'source_id' => $acc->id, 'created_by' => $me->id]);
        TodoAssignee::create(['todo_id' => $todo->id, 'user_id' => $me->id]);
        $this->actingAs($me)->postJson("/api/todos/{$todo->id}/complete")->assertOk()->assertJsonPath('code', 0);

        $rows = $this->actingAs($me)->getJson('/api/me/center')->assertOk()->json('data.today_activity');
        $this->assertSame(['宿舍交接'], array_column($rows, 'type_label'), '住宿直接办理与发起移交不进入当日汇总');
        $this->assertSame('交接：张三 101', $rows[0]['title']);
        $detail = collect($rows[0]['detail'])->keyBy('label')->map(fn ($d) => $d['value']);
        $this->assertSame('张三', $detail['学生姓名']);
        $this->assertSame('101', $detail['房间号']);
    }

    /** 房卡借售登记不直接进入汇总；只有归还待办点击完成才出现「房卡归还」 */
    public function test_today_activity_card_return_only_via_todo(): void
    {
        Carbon::setTestNow('2026-12-24 12:10:00');
        $me = $this->grantMenus($this->staffUser(), ['card']);

        // 1) 借用未还：无待办，不进入汇总
        \App\Models\RoomCard::create(['type' => 'borrow', 'happened_at' => today(),
            'quantity' => 1, 'is_returned' => false, 'student_no' => 'S1', 'name' => '甲', 'created_by' => $me->id]);
        // 2) 当天借出且当天点完成归还：出「房卡归还」一条
        $closed = \App\Models\RoomCard::create(['type' => 'borrow', 'happened_at' => today(),
            'quantity' => 1, 'is_returned' => true, 'student_no' => '2511561', 'name' => 'CHAITRA', 'created_by' => $me->id]);
        $done = Todo::create(['type' => TodoType::CARD_RETURN, 'title' => '房卡归还提醒', 'status' => TodoStatus::COMPLETED,
            'completed_at' => now(), 'source_type' => \App\Models\RoomCard::class, 'source_id' => $closed->id, 'created_by' => $me->id]);
        TodoAssignee::create(['todo_id' => $done->id, 'user_id' => $me->id, 'completed_at' => now()]);
        // 3) 代售：无待办，不进入汇总
        \App\Models\RoomCard::create(['type' => 'resell', 'happened_at' => today(),
            'quantity' => 2, 'is_returned' => null, 'created_by' => $me->id]);

        $titles = collect($this->actingAs($me)->getJson('/api/me/center')->assertOk()
            ->json('data.today_activity'))->pluck('title')->all();

        $this->assertSame(['房卡归还：2511561 CHAITRA'], $titles);
    }

    /** 当日汇总按完成时间精确到秒倒序：同分钟内跨模块也不依赖拼接顺序；返回仍为 Y-m-d H:i */
    public function test_today_activity_sorts_by_second_within_same_minute(): void
    {
        Carbon::setTestNow('2026-12-24 12:20:00');
        $me = $this->staffUser();

        // 两个待办同一分钟完成，秒不同：晚的在前
        foreach ([['早完成', '2026-12-24 12:10:05'], ['晚完成', '2026-12-24 12:10:50']] as [$title, $at]) {
            $todo = Todo::create(['type' => TodoType::HANDOVER, 'title' => $title, 'status' => TodoStatus::COMPLETED,
                'completed_at' => $at, 'source_type' => Repair::class, 'source_id' => 0, 'created_by' => $me->id]);
            TodoAssignee::create(['todo_id' => $todo->id, 'user_id' => $me->id, 'completed_at' => $at]);
        }

        $rows = $this->actingAs($me)->getJson('/api/me/center')->assertOk()->json('data.today_activity');
        $this->assertSame('晚完成', $rows[0]['title'], '同分钟内按秒倒序，晚的在前');
        $this->assertSame('早完成', $rows[1]['title']);
        $this->assertSame('2026-12-24 12:10', $rows[0]['occurred_at'], '返回格式保持 Y-m-d H:i');
    }

    /** 当日工作汇总点击弹框所需字段：事项类型 + 标题 + 来源业务详情（不改库） */
    public function test_today_activity_returns_full_business_detail(): void
    {
        Carbon::setTestNow('2026-12-24 12:20:00');
        $me = $this->grantMenus($this->staffUser(), ['repair', 'card', 'visitor']);

        // 报修完成：维修待办点击完成，来源报修补全详情
        $repair = Repair::create(['report_date' => today(), 'location' => '3楼东侧水房', 'category' => 'water',
            'sub_category' => '漏水', 'description' => '水管爆裂需更换阀门', 'reporter_id' => $me->id,
            'follower_id' => $me->id, 'repair_status' => 'done', 'completed_at' => now(), 'completed_by' => $me->id]);
        $repairTodo = Todo::create(['type' => TodoType::REPAIR, 'title' => '维修待办：3楼东侧水房 漏水', 'status' => TodoStatus::COMPLETED,
            'completed_at' => now(), 'source_type' => Repair::class, 'source_id' => $repair->id, 'created_by' => $me->id]);
        TodoAssignee::create(['todo_id' => $repairTodo->id, 'user_id' => $me->id, 'completed_at' => now()]);

        // 来访离开：离开待办点击完成
        $visitor = \App\Models\VisitorRecord::create(['visit_date' => today(), 'visit_time' => '12:00', 'visitor_name' => '王五',
            'id_number' => '22018219940828701X', 'purpose' => '维修检查', 'leave_time' => '13:30', 'created_by' => $me->id]);
        $visitorTodo = Todo::create(['type' => TodoType::VISITOR, 'title' => '人员来访待离开：王五', 'status' => TodoStatus::COMPLETED,
            'completed_at' => now(), 'source_type' => \App\Models\VisitorRecord::class, 'source_id' => $visitor->id, 'created_by' => $me->id]);
        TodoAssignee::create(['todo_id' => $visitorTodo->id, 'user_id' => $me->id, 'completed_at' => now()]);

        // 房卡归还：归还待办点击完成
        $card = \App\Models\RoomCard::create(['type' => 'borrow', 'happened_at' => today(), 'quantity' => 2,
            'student_no' => '2026001', 'name' => '张三', 'is_returned' => true,
            'pay_method' => 'wechat', 'card_status' => 'active', 'created_by' => $me->id]);
        $cardTodo = Todo::create(['type' => TodoType::CARD_RETURN, 'title' => '房卡归还提醒', 'status' => TodoStatus::COMPLETED,
            'completed_at' => now(), 'source_type' => \App\Models\RoomCard::class, 'source_id' => $card->id, 'created_by' => $me->id]);
        TodoAssignee::create(['todo_id' => $cardTodo->id, 'user_id' => $me->id, 'completed_at' => now()]);

        $rows = $this->actingAs($me)->getJson('/api/me/center')->assertOk()->json('data.today_activity');
        $this->assertCount(3, $rows);
        $byType = collect($rows)->keyBy('type');

        $repairRow = $byType['repair'];
        $this->assertSame('报修完成', $repairRow['type_label']);
        $this->assertSame('报修完成：3楼东侧水房', $repairRow['title']);
        $detail = collect($repairRow['detail'])->keyBy('label')->map(fn ($d) => $d['value']);
        $this->assertSame('3楼东侧水房', $detail['报修地点']);
        $this->assertSame('水管爆裂需更换阀门', $detail['故障描述']);
        $this->assertSame('水工 漏水', $detail['报修类别']);

        $visitorRow = $byType['visitor'];
        $this->assertSame('来访离开', $visitorRow['type_label']);
        $vDetail = collect($visitorRow['detail'])->keyBy('label')->map(fn ($d) => $d['value']);
        $this->assertSame('王五', $vDetail['来访人']);
        $this->assertSame('22018219940828701X', $vDetail['证件号']);
        $this->assertSame('维修检查', $vDetail['来访事由']);

        $cardRow = $byType['card_return'];
        $this->assertSame('房卡归还', $cardRow['type_label']);
        $cDetail = collect($cardRow['detail'])->keyBy('label')->map(fn ($d) => $d['value']);
        $this->assertSame('2026001', $cDetail['学号']);
        $this->assertSame('张三', $cDetail['姓名']);
    }
}
