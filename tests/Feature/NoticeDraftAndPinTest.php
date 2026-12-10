<?php

namespace Tests\Feature;

use App\Enums\NoticeStatus;
use App\Models\Notice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NoticeDraftAndPinTest extends TestCase
{
    use RefreshDatabase;

    private function notice(User $manager, NoticeStatus $status, bool $pinned = false): Notice
    {
        return Notice::create([
            'title' => '公告标题',
            'content' => '公告内容',
            'status' => $status,
            'is_pinned' => $pinned,
            'published_at' => $status === NoticeStatus::PUBLISHED ? now()->subDay() : null,
            'published_by' => $status === NoticeStatus::PUBLISHED ? $manager->id : null,
            'created_by' => $manager->id,
        ]);
    }

    /** 弹窗「保存」：已发布公告退回草稿，清空发布历史 */
    public function test_save_as_draft_reverts_published_notice(): void
    {
        $manager = $this->grantMenus($this->staffUser(), 'notice');
        $notice = $this->notice($manager, NoticeStatus::PUBLISHED);

        $this->actingAs($manager)->putJson("/api/notices/{$notice->id}", [
            'title' => '改后标题', 'content' => '改后内容', 'is_pinned' => false, 'status' => 'draft',
        ])->assertOk()->assertJsonPath('data.status', 'draft');

        $notice->refresh();
        $this->assertSame('draft', $notice->status->value);
        $this->assertNull($notice->published_at);
        $this->assertNull($notice->published_by);
        $this->assertSame('改后标题', $notice->title);
    }

    /** 弹窗「发布」：草稿公告直接置为发布态并记发布时间 */
    public function test_publish_from_edit_marks_draft_published(): void
    {
        $manager = $this->grantMenus($this->staffUser(), 'notice');
        $notice = $this->notice($manager, NoticeStatus::DRAFT);

        $this->actingAs($manager)->putJson("/api/notices/{$notice->id}", [
            'title' => '发布标题', 'content' => '发布内容', 'is_pinned' => false, 'status' => 'published',
        ])->assertOk()->assertJsonPath('data.status', 'published');

        $notice->refresh();
        $this->assertSame('published', $notice->status->value);
        $this->assertNotNull($notice->published_at);
        $this->assertSame($manager->id, $notice->published_by);
    }

    /** 编辑不带 status 时保持原状态（兼容既有调用） */
    public function test_update_without_status_keeps_existing_status(): void
    {
        $manager = $this->grantMenus($this->staffUser(), 'notice');
        $notice = $this->notice($manager, NoticeStatus::PUBLISHED, true);
        $publishedAt = $notice->published_at;

        $this->actingAs($manager)->putJson("/api/notices/{$notice->id}", [
            'title' => '只改标题', 'content' => '内容', 'is_pinned' => true,
        ])->assertOk()->assertJsonPath('data.status', 'published');

        $notice->refresh();
        $this->assertSame('published', $notice->status->value);
        $this->assertSame($publishedAt?->timestamp, $notice->published_at?->timestamp);
    }

    /** 列表置顶开关：只改 is_pinned，不动发布状态与发布时间 */
    public function test_pin_toggle_does_not_change_status(): void
    {
        $manager = $this->grantMenus($this->staffUser(), 'notice');
        $notice = $this->notice($manager, NoticeStatus::PUBLISHED);
        $publishedAt = $notice->published_at;

        $this->actingAs($manager)->postJson("/api/notices/{$notice->id}/pin", ['is_pinned' => true])
            ->assertOk()->assertJsonPath('data.is_pinned', true)->assertJsonPath('data.status', 'published');
        $notice->refresh();
        $this->assertTrue($notice->is_pinned);
        $this->assertSame('published', $notice->status->value);
        $this->assertSame($publishedAt?->timestamp, $notice->published_at?->timestamp);

        $this->actingAs($manager)->postJson("/api/notices/{$notice->id}/pin", ['is_pinned' => false])
            ->assertOk()->assertJsonPath('data.is_pinned', false);
        $notice->refresh();
        $this->assertFalse($notice->is_pinned);
        $this->assertSame('published', $notice->status->value);
    }

    /** 列表与详情都返回内容摘要：剥离 HTML、压缩空白 */
    public function test_list_and_show_return_content_summary(): void
    {
        $manager = $this->grantMenus($this->staffUser(), 'notice');
        $notice = $this->notice($manager, NoticeStatus::PUBLISHED);
        $notice->update(['content' => "<p>第一行\n第二行  <b>加粗</b></p>"]);

        $this->actingAs($manager)->getJson('/api/notices')
            ->assertOk()->assertJsonPath('data.list.0.content_summary', '第一行 第二行 加粗');
        $this->actingAs($manager)->getJson("/api/notices/{$notice->id}")
            ->assertOk()->assertJsonPath('data.content_summary', '第一行 第二行 加粗');
    }

    /** 置顶开关同样受 notice 菜单保护 */
    public function test_pin_requires_menu_permission(): void
    {
        $manager = $this->grantMenus($this->staffUser(), 'notice');
        $notice = $this->notice($manager, NoticeStatus::PUBLISHED);

        $this->actingAs($this->staffUser())
            ->postJson("/api/notices/{$notice->id}/pin", ['is_pinned' => true])
            ->assertStatus(403);
    }
}
