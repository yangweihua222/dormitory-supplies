<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 住宿床位号（房源网格「床位窗」显示每个床位住谁，依据 新版-住宿信息.xlsx 床位号列）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accommodations', function (Blueprint $table) {
            $table->unsignedTinyInteger('bed_no')->nullable()->comment('床位号 1~8（xlsx 床位号）');

            $table->index(['room_id', 'bed_no']);
        });
    }

    public function down(): void
    {
        Schema::table('accommodations', function (Blueprint $table) {
            $table->dropIndex(['room_id', 'bed_no']);
            $table->dropColumn('bed_no');
        });
    }
};
