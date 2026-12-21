<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('env_cleanings', function (Blueprint $table) {
            $table->string('cleaning_company', 200)->nullable()->after('floor')->comment('清洗公司（油烟机/窗帘清洗）');
            $table->unsignedInteger('cleaning_count')->nullable()->after('cleaning_company')->comment('清洗数量（油烟机清洗）');
            $table->decimal('amount', 10, 2)->nullable()->after('cleaning_count')->comment('金额（元）');
            $table->decimal('disinfection_area', 10, 2)->nullable()->after('amount')->comment('消杀面积（平方米）');
            $table->string('disinfection_content', 50)->nullable()->after('disinfection_area')->comment('消杀内容：杀虫灭蟑/其他');
        });
    }

    public function down(): void
    {
        Schema::table('env_cleanings', function (Blueprint $table) {
            $table->dropColumn(['cleaning_company', 'cleaning_count', 'amount', 'disinfection_area', 'disinfection_content']);
        });
    }
};
