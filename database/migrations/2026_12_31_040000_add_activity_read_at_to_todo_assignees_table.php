<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 当日工作汇总条目已读：本人点击「工作办理详情」即视为已读，蓝点转为已读态。
        Schema::table('todo_assignees', function (Blueprint $table) {
            $table->dateTime('activity_read_at')->nullable()->after('completed_at')->comment('当日工作汇总详情已读时间');
        });
    }

    public function down(): void
    {
        Schema::table('todo_assignees', function (Blueprint $table) {
            $table->dropColumn('activity_read_at');
        });
    }
};
