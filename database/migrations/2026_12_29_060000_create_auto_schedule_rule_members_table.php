<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('auto_schedule_rule_members')) {
            return;
        }
        Schema::create('auto_schedule_rule_members', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('rule_id')->comment('自动排班规则ID');
            $table->unsignedBigInteger('user_id')->comment('人员ID');
            $table->unsignedInteger('sort_no')->default(0)->comment('长白班轮换顺序');
            $table->json('cycle')->comment('循环班周期，shift_id为null表示休息');
            $table->timestamps();
            $table->unique(['rule_id', 'user_id'], 'auto_rule_member_unique');
            $table->index(['rule_id', 'sort_no'], 'auto_rule_member_order_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auto_schedule_rule_members');
    }
};
