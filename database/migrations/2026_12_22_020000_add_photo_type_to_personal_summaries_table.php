<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personal_summaries', function (Blueprint $table) {
            $table->string('photo_type', 20)->nullable()->after('attachment_id')->comment('选填：work/meeting/training');
        });
    }

    public function down(): void
    {
        Schema::table('personal_summaries', function (Blueprint $table) {
            $table->dropColumn('photo_type');
        });
    }
};
