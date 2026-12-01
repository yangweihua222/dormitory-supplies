<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 班次打卡窗口：签到可提前分钟数 / 签退可延后分钟数。
     * 默认 15 分钟，存量班次一并回填 15（需求：统一默认 15 分钟）。
     * 0 表示不限制（仍可通过配置关闭窗口）。
     */
    public function up(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->unsignedSmallInteger('check_in_early_minutes')
                ->default(15)
                ->after('check_in_time')
                ->comment('签到可提前分钟数：早于 签到时间-该值 不能签到，0=不限制');
            $table->unsignedSmallInteger('check_out_late_minutes')
                ->default(15)
                ->after('check_out_time')
                ->comment('签退可延后分钟数：晚于 签退时间+该值 不能签退，0=不限制');
        });
    }

    public function down(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->dropColumn(['check_in_early_minutes', 'check_out_late_minutes']);
        });
    }
};
