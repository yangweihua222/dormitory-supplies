<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 已阅=整条一个状态：任一主管/管理员标记后记录阅毕（阅毕人+阅毕时间）。
        Schema::table('work_records', function (Blueprint $table) {
            $table->unsignedBigInteger('read_by')->nullable()->after('created_by')->comment('阅毕人用户 ID（主管/管理员）');
            $table->dateTime('read_at')->nullable()->after('read_by')->comment('阅毕时间');
            $table->index(['read_at']);
        });
    }

    public function down(): void
    {
        Schema::table('work_records', function (Blueprint $table) {
            $table->dropIndex(['read_at']);
            $table->dropColumn(['read_by', 'read_at']);
        });
    }
};
