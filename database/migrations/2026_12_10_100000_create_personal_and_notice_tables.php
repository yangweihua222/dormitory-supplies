<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 个人备忘 / 工作总结 + 公告通知。
 * 同时注册 notice 菜单（快捷入口）并授权已有用户；notice-publish 建为子菜单但不自动授权，
 * 发布权限走「用户管理」现有菜单勾选机制分配（超管恒可）。
 */
return new class extends Migration
{
    public function up(): void
    {
        // 个人备忘：本人隔离，置顶优先
        Schema::create('personal_memos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('title', 100);
            $table->text('content');
            $table->boolean('is_pinned')->default(false);
            $table->timestamps();
            $table->index(['user_id', 'is_pinned']);
        });

        // 个人工作总结：附件通过 attachments(related_type='personal_summary', related_id=id) 复用
        Schema::create('personal_summaries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('title', 100);
            $table->string('period_type', 20)->comment('week / month / custom');
            $table->date('period_start');
            $table->date('period_end');
            $table->text('description')->nullable();
            $table->unsignedBigInteger('attachment_id')->nullable()->comment('当前附件 id（attachments）');
            $table->timestamps();
            $table->index(['user_id', 'period_start']);
        });

        // 公告通知：draft / published / withdrawn
        Schema::create('notices', function (Blueprint $table) {
            $table->id();
            $table->string('title', 150);
            $table->text('content');
            $table->string('status', 20)->default('draft')->comment('draft / published / withdrawn');
            $table->boolean('is_pinned')->default(false);
            $table->timestamp('published_at')->nullable();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'is_pinned']);
        });

        // 公告已读回执：一人一条
        Schema::create('notice_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('notice_id')->constrained('notices')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('read_at')->useCurrent();
            $table->unique(['notice_id', 'user_id']);
        });

        // —— 菜单注册 ——
        $now = now();

        $noticeId = $this->upsertMenu([
            'key' => 'notice',
            'label' => '通知公告',
            'icon' => 'bell',
            'sort' => 24,
            'is_quick_entry' => true,
        ], $now);

        // 发布权限子菜单：默认不授权，由用户管理勾选分配
        $this->upsertMenu([
            'key' => 'notice-publish',
            'label' => '发布公告',
            'parent_id' => $noticeId,
            'icon' => null,
            'sort' => 0,
            'is_quick_entry' => false,
        ], $now);

        // 仅授权普通可见菜单给全部现有用户；notice-publish 不在此授权
        foreach (DB::table('users')->pluck('id') as $uid) {
            DB::table('user_menu_permissions')->updateOrInsert(
                ['user_id' => $uid, 'menu_id' => $noticeId],
                ['created_at' => $now, 'updated_at' => $now]
            );
        }
    }

    /** 按 key 新增或更新菜单，返回菜单 id */
    private function upsertMenu(array $menu, $now): int
    {
        $existing = DB::table('menus')->where('key', $menu['key'])->first();
        if ($existing) {
            DB::table('menus')->where('id', $existing->id)->update($menu + ['updated_at' => $now]);

            return (int) $existing->id;
        }

        return (int) DB::table('menus')->insertGetId($menu + ['created_at' => $now, 'updated_at' => $now]);
    }

    public function down(): void
    {
        $ids = DB::table('menus')->whereIn('key', ['notice', 'notice-publish'])->pluck('id');
        DB::table('user_menu_permissions')->whereIn('menu_id', $ids)->delete();
        DB::table('menus')->whereIn('id', $ids)->delete();

        Schema::dropIfExists('notice_reads');
        Schema::dropIfExists('notices');
        Schema::dropIfExists('personal_summaries');
        Schema::dropIfExists('personal_memos');
    }
};
