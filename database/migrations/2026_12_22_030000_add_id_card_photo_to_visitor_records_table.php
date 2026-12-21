<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('visitor_records', function (Blueprint $table) {
            $table->string('id_card_photo', 255)->nullable()->after('visitor_name')->comment('身份证照片文件名');
        });
    }

    public function down(): void
    {
        Schema::table('visitor_records', function (Blueprint $table) {
            $table->dropColumn('id_card_photo');
        });
    }
};
