<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('env_cleanings', function (Blueprint $table) {
            $table->id();
            $table->enum('type', ['disinfect', 'curtain', 'hood'])->comment('类型：环境消杀/窗帘清洗/油烟机清洗');
            $table->dateTime('start_at')->comment('开始时间（添加时自动取系统时间）');
            $table->string('area', 200)->nullable()->comment('消杀区域（环境消杀）');
            $table->unsignedInteger('room_count')->nullable()->comment('本次清洗房间数（窗帘清洗）');
            $table->unsignedInteger('curtain_count')->nullable()->comment('本次清洗床帘数（窗帘清洗）');
            $table->date('install_at')->nullable()->comment('安装时间（窗帘清洗）');
            $table->string('floor', 50)->nullable()->comment('清洗楼层（油烟机清洗）');
            $table->enum('status', ['pending', 'done'])->default('pending')->comment('状态：未完成/已完成');
            $table->foreignId('reporter_id')->nullable()->constrained('users')->nullOnDelete()->comment('登记人');
            $table->string('remark', 1000)->nullable()->comment('备注');
            $table->timestamps();
            $table->softDeletes();

            $table->index('type');
            $table->index('status');
            $table->index('start_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('env_cleanings');
    }
};
