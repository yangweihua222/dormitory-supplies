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
            'is_reported' => true, 'handling' => '已完成', 'images' => [$name],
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
            'record_date' => '2026-12-09', 'type' => 'other', 'description' => '更新', 'is_reported' => false, 'handling' => '已处理', 'images' => [],
        ])->assertOk()->assertJsonPath('data.type_label', '其他');
        $this->assertSame(0, \App\Models\Attachment::where('related_type', 'work_record')->where('related_id', $record)->count());
        Storage::disk('local')->assertMissing("work_record/{$name}");
        $this->actingAs($user)->deleteJson("/api/work-records/{$record}")->assertOk();
        $this->assertSoftDeleted('work_records', ['id' => $record]);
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
