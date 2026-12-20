<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 人员来访：新增状态（未完成/已完成）与离开时间锁定标记。
     * - status=pending 创建即未完成；completed 由待办完成或编辑触发。
     * - leave_time_locked=1 表示过 22:00 由定时任务填入的 22:00，之后完成不再改写。
     */
    public function up(): void
    {
        Schema::table('visitor_records', function (Blueprint $table) {
            $table->string('status', 10)->default('pending')->comment('状态 pending/completed')->after('leave_time');
            $table->boolean('leave_time_locked')->default(false)->comment('离开时间是否已锁定(超时22:00)')->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('visitor_records', function (Blueprint $table) {
            $table->dropColumn(['status', 'leave_time_locked']);
        });
    }
};
