<?php

namespace Tests\Feature;

use App\Models\SharedFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SharedFileTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        \Carbon\Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_guest_cannot_access_shared_files(): void
    {
        $this->getJson('/api/shared-files')->assertStatus(401);
    }

    public function test_everyone_sees_all_uploads_but_only_owner_or_admin_can_edit_delete(): void
    {
        $alice = $this->staffUser();
        $bob = $this->staffUser();
        $admin = $this->adminUser();

        $img = UploadedFile::fake()->image('photo.jpg', 20, 20);
        $res = $this->actingAs($alice)->postJson('/api/shared-files', ['file' => $img, 'title' => '现场照片'])
            ->assertJsonPath('code', 0);
        $id = $res->json('data.id');
        $this->assertSame('image', $res->json('data.file_type'));
        $this->assertSame('现场照片', $res->json('data.title'));

        // Bob（普通用户）也能看到 Alice 的文件，但不能编辑/删除
        $this->actingAs($bob)->getJson('/api/shared-files')
            ->assertJsonPath('code', 0)->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.list.0.uploader_name', $alice->username);
        $this->actingAs($bob)->putJson("/api/shared-files/{$id}", ['title' => '篡改'])
            ->assertJsonPath('code', 1002);
        $this->actingAs($bob)->deleteJson("/api/shared-files/{$id}")
            ->assertJsonPath('code', 1002);

        // 本人可编辑
        $this->actingAs($alice)->putJson("/api/shared-files/{$id}", ['title' => '现场照片-修订', 'description' => '备注'])
            ->assertJsonPath('code', 0)->assertJsonPath('data.title', '现场照片-修订');
        $this->assertDatabaseHas('shared_files', ['id' => $id, 'title' => '现场照片-修订']);

        // 管理员可编辑与删除他人文件
        $this->actingAs($admin)->putJson("/api/shared-files/{$id}", ['title' => '管理员修订'])
            ->assertJsonPath('code', 0)->assertJsonPath('data.title', '管理员修订');
        $this->actingAs($admin)->deleteJson("/api/shared-files/{$id}")->assertJsonPath('code', 0);
        $this->assertDatabaseMissing('shared_files', ['id' => $id]);
    }

    public function test_upload_rejects_unsupported_extension_and_oversize(): void
    {
        $user = $this->staffUser();

        // 可执行文件被拒
        $this->actingAs($user)->postJson('/api/shared-files', [
            'file' => UploadedFile::fake()->create('shell.php', 1, 'application/x-php'),
        ])->assertJsonPath('code', 3001);

        // 超出图片 10MB 上限
        $this->actingAs($user)->postJson('/api/shared-files', [
            'file' => UploadedFile::fake()->create('big.jpg', 10241, 'image/jpeg'),
        ])->assertStatus(422);
    }

    public function test_preview_inline_and_range_and_download_attachment(): void
    {
        $user = $this->staffUser();
        $pdf = UploadedFile::fake()->createWithContent('说明.pdf', '%PDF-1.4 hello world');
        $id = $this->actingAs($user)->postJson('/api/shared-files', ['file' => $pdf])
            ->assertJsonPath('code', 0)->json('data.id');

        $this->actingAs($user)->get("/api/shared-files/{$id}/preview")
            ->assertOk()
            ->assertHeader('content-disposition', "inline; filename*=UTF-8''".rawurlencode('说明.pdf'));

        $this->actingAs($user)->get("/api/shared-files/{$id}/download")
            ->assertOk()
            ->assertHeader('content-disposition', "attachment; filename*=UTF-8''".rawurlencode('说明.pdf'));

        // 视频 Range 断点播放
        $mp4 = UploadedFile::fake()->createWithContent('clip.mp4', str_repeat('x', 100));
        $vid = $this->actingAs($user)->postJson('/api/shared-files', ['file' => $mp4])
            ->assertJsonPath('code', 0)->json('data.id');
        $this->actingAs($user)->get("/api/shared-files/{$vid}/preview", ['Range' => 'bytes=0-9'])
            ->assertStatus(206)->assertHeader('content-range', 'bytes 0-9/100');
    }

    public function test_today_activity_only_includes_my_records_of_today(): void
    {
        \Carbon\Carbon::setTestNow('2026-12-10 12:00:00');
        $me = $this->grantMenus($this->staffUser(), 'work-record');
        $other = $this->staffUser();

        \App\Models\WorkRecord::create([
            'record_date' => today(), 'type' => 'other', 'description' => '今日我的日志', 'created_by' => $me->id,
        ]);
        \App\Models\WorkRecord::create([
            'record_date' => today(), 'type' => 'other', 'description' => '今日他人日志', 'created_by' => $other->id,
        ]);
        \Carbon\Carbon::setTestNow('2026-12-09 12:00:00');
        \App\Models\WorkRecord::create([
            'record_date' => today(), 'type' => 'other', 'description' => '昨日我的日志', 'created_by' => $me->id,
        ]);
        \Carbon\Carbon::setTestNow('2026-12-10 18:00:00');

        $data = $this->actingAs($me)->getJson('/api/me/center')->assertOk()->json('data');
        $titles = collect($data['today_activity'])->pluck('title')->all();
        $this->assertCount(1, $titles);
        $this->assertStringContainsString('今日我的日志', $titles[0]);
    }
}
