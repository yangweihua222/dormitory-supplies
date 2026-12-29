<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 入室安全检查补「房间卫生」5 项评分等级及综合等级。
 * - hygiene_items：5 项各自的等级（优秀/良好/合格/不合格），JSON 映射
 * - hygiene_grade：5 项综合等级（按分值求平均后四舍五入），供房间网图卡片直接展示
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('safety_checks', function (Blueprint $table) {
            if (! Schema::hasColumn('safety_checks', 'hygiene_items')) {
                $table->json('hygiene_items')->nullable()->after('rectify_measure')
                    ->comment('房间卫生5项评分等级（key=>excellent/good/pass/fail）');
            }
            if (! Schema::hasColumn('safety_checks', 'hygiene_grade')) {
                $table->string('hygiene_grade', 20)->nullable()->after('hygiene_items')
                    ->comment('房间卫生综合等级（5项分值平均后四舍五入）');
            }
        });
    }

    public function down(): void
    {
        Schema::table('safety_checks', function (Blueprint $table) {
            $table->dropColumn(['hygiene_items', 'hygiene_grade']);
        });
    }
};
