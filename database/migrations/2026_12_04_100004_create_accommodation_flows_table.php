<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 住宿流水账单：记录入住 / 调宿 / 退宿每一次操作。
 * 只做记录，暂不展示（无菜单、无前端入口）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accommodation_flows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('accommodation_id')->nullable()->comment('关联住宿记录 id（软删后仍保留流水）');
            $table->string('student_no', 50)->comment('学号');
            $table->string('name', 50)->comment('姓名');
            $table->enum('action', ['checkin', 'transfer', 'checkout'])->comment('业务动作：入住/调宿/退宿');
            $table->string('action_label', 30)->nullable()->comment('动作中文名快照');
            $table->unsignedBigInteger('room_id')->nullable()->comment('房间 id');
            $table->string('room_no', 50)->nullable()->comment('房间号（办理时的目标房间）');
            $table->string('from_room_no', 50)->nullable()->comment('原房间号（调宿时）');
            $table->unsignedTinyInteger('bed_no')->nullable()->comment('床位号（办理时的床位快照）');
            $table->dateTime('action_at')->nullable()->comment('业务发生时间：入住时间/调宿时间/退宿时间');
            $table->string('operator', 50)->nullable()->comment('操作人 username');
            $table->boolean('is_belongings_cleared')->nullable()->comment('物品清理完成');
            $table->enum('furniture_state', ['complete', 'missing', 'damaged'])->nullable()->comment('家具状态');
            $table->boolean('has_transfer_application')->nullable()->comment('调整申请（调宿）');
            $table->boolean('has_checkout_order')->nullable()->comment('退宿转单（退宿）');
            $table->string('remark', 500)->nullable()->comment('备注');
            $table->timestamps();

            $table->index(['student_no']);
            $table->index(['accommodation_id']);
            $table->index(['action']);
            $table->index(['action_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accommodation_flows');
    }
};
