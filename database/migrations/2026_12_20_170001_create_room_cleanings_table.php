<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('room_cleanings', function (Blueprint $table) {
            $table->id();
            $table->dateTime('cleaned_at')->comment('保洁时间（登记时自动取系统时间）');
            $table->string('room_no', 50)->comment('保洁房间（可输入或选择房源房间号）');
            $table->enum('acceptance', ['pass', 'fail'])->comment('验收情况：合格/不合格');
            $table->enum('status', ['pending', 'done'])->default('pending')->comment('状态：未完成/已完成');
            $table->foreignId('reporter_id')->nullable()->constrained('users')->nullOnDelete()->comment('登记人');
            $table->string('remark', 1000)->nullable()->comment('备注');
            $table->timestamps();
            $table->softDeletes();

            $table->index('acceptance');
            $table->index('status');
            $table->index('cleaned_at');
            $table->index('room_no');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('room_cleanings');
    }
};
