<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('auto_schedule_rules')) {
            return;
        }
        Schema::create('auto_schedule_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('long_white_shift_id')->comment('长白班班次ID');
            $table->date('start_date')->comment('规则开始日期');
            $table->date('end_date')->comment('长白班结束日期；循环班无结束时间');
            $table->timestamp('last_generated_at')->nullable()->comment('最近生成时间');
            $table->unsignedBigInteger('created_by')->nullable()->comment('创建人ID');
            $table->timestamps();
            $table->softDeletes();
            $table->index(['start_date', 'end_date'], 'auto_rules_date_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auto_schedule_rules');
    }
};
