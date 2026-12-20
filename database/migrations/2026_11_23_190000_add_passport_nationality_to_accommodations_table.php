<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** 住宿登记新增：护照号 / 国籍（选填，外国人住宿登记场景使用） */
    public function up(): void
    {
        Schema::table('accommodations', function (Blueprint $table) {
            $table->string('passport_no', 50)->nullable()->after('name')->comment('护照号');
            $table->string('nationality', 50)->nullable()->after('passport_no')->comment('国籍');
        });
    }

    public function down(): void
    {
        Schema::table('accommodations', function (Blueprint $table) {
            $table->dropColumn(['passport_no', 'nationality']);
        });
    }
};
