<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('auto_schedule_rest_days')) {
            return;
        }
        Schema::create('auto_schedule_rest_days', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('rule_id')->comment('自动排班规则ID');
            $table->unsignedBigInteger('user_id')->comment('人员ID');
            $table->date('date')->comment('休息日期');
            $table->char('batch_id', 36)->comment('自动排班生成批次');
            $table->timestamps();
            $table->unique(['rule_id', 'user_id', 'date'], 'auto_rest_rule_user_date_unique');
            $table->index(['date', 'user_id'], 'auto_rest_date_user_index');
            $table->index('batch_id', 'auto_rest_batch_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auto_schedule_rest_days');
    }
};
