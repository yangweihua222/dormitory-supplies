<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 入室安全检查（原「检查列表」改造）：在既有 safety_checks 表上补两个字段。
 * - other_appliance：违规电器「其他」勾选项（high_wattage 仍表示「≥1000瓦」）
 * - rectify_measure：整改措施文本
 * 其余字段（6 项用电检查 / images / remark / rectify）复用现有列，不新增表。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('safety_checks', function (Blueprint $table) {
            if (! Schema::hasColumn('safety_checks', 'other_appliance')) {
                $table->boolean('other_appliance')->nullable()->after('high_wattage')
                    ->comment('违规电器-其他（与 high_wattage≥1000瓦 并列）');
            }
            if (! Schema::hasColumn('safety_checks', 'rectify_measure')) {
                $table->text('rectify_measure')->nullable()->after('remark')
                    ->comment('整改措施');
            }
        });
    }

    public function down(): void
    {
        Schema::table('safety_checks', function (Blueprint $table) {
            $table->dropColumn(['other_appliance', 'rectify_measure']);
        });
    }
};
