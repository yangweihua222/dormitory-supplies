<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 公共秩序巡查记录：每个内保人员每天一条，早/中/晚三次巡查复选框。
 * 状态由三次勾选派生（全勾=完成），不落库冗余字段，避免不一致。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public_order_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete()
                ->comment('内保人员');
            $table->date('record_date')->comment('巡查日期（当天）');
            $table->boolean('morning')->default(false)->comment('早巡');
            $table->boolean('noon')->default(false)->comment('中巡');
            $table->boolean('evening')->default(false)->comment('晚巡');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'record_date']);
            $table->index('record_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('public_order_records');
    }
};
