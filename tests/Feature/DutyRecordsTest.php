<?php

namespace Tests\Feature;

use App\Enums\WorkRecordType;
use App\Models\User;
use App\Models\VisitorRecord;
use App\Models\WorkRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DutyRecordsTest extends TestCase
{
    use RefreshDatabase;

    public function test_visitor_crud_filters_pagination_and_export(): void
    {
        // 用主管身份测历史日期的 CRUD/筛选/导出（时间范围限制由 DataScopeByDateTest 单独覆盖）
        $user = $this->grantMenus(User::factory()->supervisor()->create(), 'visitor');
        $first = VisitorRecord::create(['visit_date' => '2026-12-09', 'visit_time' => '09:00', 'visitor_name' => '张三', 'remark' => '历史备注保留', 'created_by' => $user->id]);
        VisitorRecord::create(['visit_date' => '2026-12-08', 'visit_time' => '10:00', 'visitor_name' => '李四', 'created_by' => $user->id]);

        $this->actingAs($user)->getJson('/api/visitor-records?pageSize=1')->assertOk()
            ->assertJsonPath('data.total', 2)->assertJsonPath('data.list.0.visitor_name', '张三');
        $this->actingAs($user)->getJson('/api/visitor-records?date=2026-12-08&visitor_name=李')->assertOk()
            ->assertJsonPath('data.total', 1)->assertJsonPath('data.list.0.visitor_name', '李四');
        $export = $this->actingAs($user)->get('/api/visitor-records/export?date=2026-12-09')->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $tmp = tempnam(sys_get_temp_dir(), 'visitor-export').'.xlsx';
        file_put_contents($tmp, $export->getContent());
        $headers = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp)->getActiveSheet()->rangeToArray('A1:J1')[0];
        unlink($tmp);
        $this->assertContains('来访事由', $headers);
        $this->assertNotContains('事由', $headers);
        $this->assertNotContains('备注', $headers);

        $id = $first->id;
        $this->actingAs($user)->putJson("/api/visitor-records/{$id}", [
            'visit_date' => '2026-12-09', 'visit_time' => '09:30', 'visitor_name' => '张三改',
            'id_number' => '110101199001011234', 'phone' => '13800138000', 'purpose' => '访问', 'leave_time' => '10:30', 'remark' => '已离开',
        ])->assertOk()->assertJsonPath('data.visitor_name', '张三改')
            ->assertJsonMissingPath('data.remark');
        $this->assertSame('历史备注保留', $first->fresh()->remark);
        $this->assertStringContainsString('来访事由：访问', \App\Models\Todo::where('source_id', $id)->value('content'));
        $this->actingAs($user)->deleteJson("/api/visitor-records/{$id}")->assertOk();
        $this->assertSoftDeleted('visitor_records', ['id' => $id]);
    }

    public function test_work_record_crud_type_filter_export_and_images(): void
    {
        Storage::fake('local');
        $user = $this->grantMenus(User::factory()->supervisor()->create(), 'work-record');
        $upload = UploadedFile::fake()->image('work.jpg');
        $name = $this->actingAs($user)->postJson('/api/work-records/upload', ['file' => $upload])->assertOk()->json('data.name');

        $record = $this->actingAs($user)->postJson('/api/work-records', [
            'record_date' => '2026-12-09', 'type' => 'emergency', 'description' => '消防演练',
            'is_reported' => true, 'images' => [$name],
        ])->assertOk()->assertJsonPath('data.type_label', '应急处置')->assertJsonPath('data.is_reported_label', '是')
            // 填写人=创建人：系统按当前登录人自动录入，客户端传值无效
            ->assertJsonPath('data.creator_name', $user->username)
            ->assertJsonCount(1, 'data.images')->json('data.id');

        $this->actingAs($user)->getJson('/api/work-records?type=emergency')->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.list.0.creator_name', $user->username);
        $this->actingAs($user)->getJson('/api/work-records?type=inspection')->assertOk()->assertJsonPath('data.total', 0);
        $this->actingAs($user)->getJson('/api/work-records/export')->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->actingAs($user)->getJson('/api/work-records/image?name='.$name)->assertOk();
        $this->actingAs($user)->putJson("/api/work-records/{$record}", [
            'record_date' => '2026-12-09', 'type' => 'other', 'description' => '更新', 'is_reported' => false, 'images' => [],
        ])->assertOk()->assertJsonPath('data.type_label', '其他');
        $this->assertSame(0, \App\Models\Attachment::where('related_type', 'work_record')->where('related_id', $record)->count());
        Storage::disk('local')->assertMissing("work_record/{$name}");
        $this->actingAs($user)->deleteJson("/api/work-records/{$record}")->assertOk();
        $this->assertSoftDeleted('work_records', ['id' => $record]);
    }

    /** 工作日志数据权限（2026-12-31）：工作人员仅看本人当日，只能编辑自己的，不可删除 */
    public function test_work_record_staff_sees_only_own_today_and_cannot_delete(): void
    {
        Storage::fake('local');
        $staff = $this->grantMenus(User::factory()->create(), 'work-record'); // 默认 identity=staff
        $other = $this->grantMenus(User::factory()->create(), 'work-record');
        $mine = WorkRecord::create(['record_date' => now()->toDateString(), 'type' => 'emergency', 'description' => '我的日志', 'is_reported' => false, 'created_by' => $staff->id]);
        $others = WorkRecord::create(['record_date' => now()->toDateString(), 'type' => 'emergency', 'description' => '别人的日志', 'is_reported' => false, 'created_by' => $other->id]);
        WorkRecord::create(['record_date' => now()->subDay()->toDateString(), 'type' => 'other', 'description' => '我昨天的日志', 'is_reported' => false, 'created_by' => $staff->id]);

        // 仅本人当日：别人的 + 自己历史的都不可见
        $this->actingAs($staff)->getJson('/api/work-records')->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.list.0.id', $mine->id)
            ->assertJsonPath('data.list.0.is_read', false);
        // 编辑自己的可以，别人的不行；删除一律 403
        $this->actingAs($staff)->putJson("/api/work-records/{$mine->id}", [
            'record_date' => now()->toDateString(), 'type' => 'other', 'description' => '改自己的', 'is_reported' => false,
        ])->assertOk();
        $this->actingAs($staff)->putJson("/api/work-records/{$others->id}", [
            'record_date' => now()->toDateString(), 'type' => 'other', 'description' => '改别人的', 'is_reported' => false,
        ])->assertStatus(403);
        $this->actingAs($staff)->deleteJson("/api/work-records/{$mine->id}")->assertStatus(403);
        // 标记已阅也仅主管/管理员
        $this->actingAs($staff)->postJson("/api/work-records/{$mine->id}/read")->assertStatus(403);
        // 导出同样只有本人当日
        $export = $this->actingAs($staff)->get('/api/work-records/export')->assertOk();
        $tmp = tempnam(sys_get_temp_dir(), 'work-export').'.xlsx';
        file_put_contents($tmp, $export->getContent());
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp)->getActiveSheet();
        $headers = $sheet->rangeToArray('A1:G1')[0];
        $this->assertSame(['序号', '日期', '填写人', '类型', '事件描述', '图片', '是否上报'], $headers, '导出不含处置情况列');
        $this->assertSame(1, $sheet->getHighestRow() - 1, '导出仅本人当日 1 条');
        unlink($tmp);
    }

    /** 已阅（2026-12-31）：主管/管理员标记整条已阅并记录阅毕人，可按已阅/未阅筛选 */
    public function test_work_record_supervisor_marks_read_and_filters(): void
    {
        $supervisor = $this->grantMenus(User::factory()->supervisor()->create(), 'work-record');
        $creator = User::factory()->create();
        $unread = WorkRecord::create(['record_date' => now()->toDateString(), 'type' => 'emergency', 'description' => '未阅', 'is_reported' => false, 'created_by' => $creator->id]);
        $read = WorkRecord::create(['record_date' => now()->toDateString(), 'type' => 'other', 'description' => '已阅', 'is_reported' => false, 'created_by' => $creator->id]);
        // 先把其中一条标记已阅，再验证筛选
        $this->actingAs($supervisor)->postJson("/api/work-records/{$read->id}/read")->assertOk()->assertJsonPath('data.is_read', true);

        // 管理员/主管可见全部人员的记录（不按 created_by 过滤）
        $this->actingAs($supervisor)->getJson('/api/work-records')->assertOk()->assertJsonPath('data.total', 2);
        $this->actingAs($supervisor)->getJson('/api/work-records?read_status=unread')->assertOk()
            ->assertJsonPath('data.total', 1)->assertJsonPath('data.list.0.id', $unread->id);
        $this->actingAs($supervisor)->getJson('/api/work-records?read_status=read')->assertOk()
            ->assertJsonPath('data.total', 1)->assertJsonPath('data.list.0.id', $read->id);

        // 标记已阅 → 记录阅毕人；重复标记幂等不覆盖首次阅毕人
        $this->actingAs($supervisor)->postJson("/api/work-records/{$unread->id}/read")->assertOk()
            ->assertJsonPath('data.is_read', true)->assertJsonPath('data.read_by_name', $supervisor->username);
        $firstReadAt = $unread->fresh()->read_at;
        $this->actingAs($supervisor)->postJson("/api/work-records/{$unread->id}/read")->assertOk();
        $this->assertSame($supervisor->id, $unread->fresh()->read_by);
        $this->assertSame($firstReadAt?->format('Y-m-d H:i'), $unread->fresh()->read_at?->format('Y-m-d H:i'));
    }

    public function test_visitor_ocr_extracts_name_and_id_number(): void
    {
        config()->set('services.ocr.url', 'http://ocr.test');
        config()->set('services.ocr.key', 'test-key');
        Http::fake([
            'ocr.test/ocr*' => Http::response([
                'text' => "姓名:张三  性别:男  公民身份号码:110101199001011234",
                'words' => [],
            ]),
        ]);

        $user = $this->grantMenus(User::factory()->create(), 'visitor');
        $res = $this->actingAs($user)->post('/api/visitor-records/ocr', [
            'file' => UploadedFile::fake()->image('id-card.png'),
        ])->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.visitor_name', '张三')
            ->assertJsonPath('data.id_number', '110101199001011234');

        $this->assertStringContainsString('110101199001011234', $res->json('data.text'));
        Http::assertSent(fn ($request) => $request->hasHeader('X-API-Key', 'test-key'));
    }

    public function test_visitor_upload_saves_photo_and_requires_it_on_create(): void
    {
        Storage::fake('local');
        config()->set('services.ocr.url', 'http://ocr.test');
        config()->set('services.ocr.key', 'test-key');
        Http::fake([
            'ocr.test/ocr*' => Http::response([
                'text' => "姓名:张三  公民身份号码:110101199001011234",
                'words' => [],
            ]),
        ]);

        $user = $this->grantMenus(User::factory()->create(), 'visitor');

        $upload = $this->actingAs($user)->post('/api/visitor-records/upload', [
            'file' => UploadedFile::fake()->image('id-card.png'),
        ])->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.visitor_name', '张三')
            ->assertJsonPath('data.id_number', '110101199001011234');
        $photoName = $upload->json('data.name');
        Storage::disk('local')->assertExists("visitor_id_card/{$photoName}");
        $this->actingAs($user)->getJson('/api/visitor-records/image?name='.$photoName)->assertOk();

        $base = [
            'visit_date' => '2026-12-22', 'visit_time' => '09:00',
            'visitor_name' => '张三', 'id_number' => '110101199001011234',
        ];
        // 身份证照片为选填：不传照片也能新增
        $createdWithoutPhoto = $this->actingAs($user)->postJson('/api/visitor-records', $base)
            ->assertOk()->assertJsonPath('code', 0)->json('data.id');
        $this->assertNull(VisitorRecord::find($createdWithoutPhoto)->id_card_photo);
        $this->actingAs($user)->deleteJson("/api/visitor-records/{$createdWithoutPhoto}")->assertOk();

        $created = $this->actingAs($user)->postJson('/api/visitor-records', $base + ['id_card_photo' => $photoName])
            ->assertOk()->assertJsonPath('code', 0)->json('data.id');
        $this->assertSame($photoName, VisitorRecord::find($created)->id_card_photo);

        $this->actingAs($user)->deleteJson("/api/visitor-records/{$created}")->assertOk();
        Storage::disk('local')->assertMissing("visitor_id_card/{$photoName}");
    }

    public function test_visitor_update_photo_is_optional(): void
    {
        Storage::fake('local');
        $user = $this->grantMenus(User::factory()->create(), 'visitor');
        $record = VisitorRecord::create([
            'visit_date' => '2026-12-22', 'visit_time' => '09:00', 'visitor_name' => '老记录',
            'id_card_photo' => null, 'created_by' => $user->id,
        ]);

        $this->actingAs($user)->putJson("/api/visitor-records/{$record->id}", [
            'visit_date' => '2026-12-22', 'visit_time' => '10:00', 'visitor_name' => '老记录改',
            'id_number' => '110101199001011234',
        ])->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.visitor_name', '老记录改');
    }

    public function test_new_menus_require_permission(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->getJson('/api/visitor-records')->assertJsonPath('code', 1002);
        $this->actingAs($user)->getJson('/api/work-records')->assertJsonPath('code', 1002);
    }

    public function test_work_record_types_match_requirement(): void
    {
        $this->assertSame([
            '上级视察', '应急处置', '设施保障', '公共卫生', '失物招领', '其他',
        ], array_map(fn ($t) => $t->label(), WorkRecordType::cases()));
    }
}
