<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('repair_follows', function (Blueprint $table) {
            $table->id();
            $table->enum('type', ['pole', 'facility'])->comment('类型：旗杆维护/设施改造');
            $table->dateTime('check_at')->comment('检修时间（登记时自动取系统时间）');
            // 旗杆维护专属
            $table->string('maintain_content', 500)->nullable()->comment('维护内容（旗杆维护）');
            $table->string('maintain_unit', 100)->nullable()->comment('维护单位（旗杆维护）');
            $table->decimal('maintain_cost', 12, 2)->nullable()->comment('维护费用（旗杆维护）');
            // 设施改造专属
            $table->string('location', 100)->nullable()->comment('改造地点（设施改造，可输入或选择房源房间号）');
            $table->string('problem_desc', 1000)->nullable()->comment('问题描述（设施改造）');
            $table->enum('submitted', ['yes', 'no'])->nullable()->comment('是否提交申请（设施改造）');
            $table->enum('approved', ['yes', 'no'])->nullable()->comment('申请是否已通过（设施改造）');
            // 通用
            $table->enum('status', ['pending', 'done'])->default('pending')->comment('状态：未完成/已完成');
            $table->foreignId('reporter_id')->nullable()->constrained('users')->nullOnDelete()->comment('登记人');
            $table->string('remark', 1000)->nullable()->comment('备注');
            $table->timestamps();
            $table->softDeletes();

            $table->index('type');
            $table->index('status');
            $table->index('check_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('repair_follows');
    }
};
