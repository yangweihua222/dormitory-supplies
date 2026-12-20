<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 住宿状态改为可选落库字段。
 * 值域：pending_checkin(待入住) / normal(正常入住) / pending_checkout(待退宿) / moved_out(已退宿)。
 * 仅作展示与业务选择，不改动底层 status(living/moved_out) 与房间占用统计。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accommodations', function (Blueprint $table) {
            $table->string('stay_status', 20)->nullable()->after('check_out_at')
                ->comment('住宿状态：pending_checkin待入住/normal正常入住/pending_checkout待退宿/moved_out已退宿');
        });
    }

    public function down(): void
    {
        Schema::table('accommodations', function (Blueprint $table) {
            $table->dropColumn('stay_status');
        });
    }
};
