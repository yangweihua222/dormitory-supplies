<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 住宿办理的房卡处理结果：退宿=已退/未退，调宿=已调/未调。
 * 仅记录办理结果，不联动房卡借售业务表；历史数据默认 NULL。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accommodations', function (Blueprint $table) {
            $table->boolean('card_returned')->nullable()->comment('退宿房卡：1 已退 / 0 未退');
            $table->boolean('card_transferred')->nullable()->comment('调宿房卡：1 已调 / 0 未调');
        });

        Schema::table('accommodation_flows', function (Blueprint $table) {
            $table->boolean('card_returned')->nullable()->comment('退宿房卡：1 已退 / 0 未退');
            $table->boolean('card_transferred')->nullable()->comment('调宿房卡：1 已调 / 0 未调');
        });
    }

    public function down(): void
    {
        Schema::table('accommodation_flows', function (Blueprint $table) {
            $table->dropColumn(['card_returned', 'card_transferred']);
        });

        Schema::table('accommodations', function (Blueprint $table) {
            $table->dropColumn(['card_returned', 'card_transferred']);
        });
    }
};
