<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 入室安全检查：「是否没收违规物品」选「是」时，填写没收了什么违禁物品。
 * - confiscated_items：没收的违禁物品说明（选填），与 rectify_measure（是/否）独立存储
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('safety_checks', function (Blueprint $table) {
            if (! Schema::hasColumn('safety_checks', 'confiscated_items')) {
                $table->string('confiscated_items', 500)->nullable()->after('rectify_measure')
                    ->comment('没收的违禁物品说明（是否没收违规物品选是时填写）');
            }
        });
    }

    public function down(): void
    {
        Schema::table('safety_checks', function (Blueprint $table) {
            $table->dropColumn(['confiscated_items']);
        });
    }
};
