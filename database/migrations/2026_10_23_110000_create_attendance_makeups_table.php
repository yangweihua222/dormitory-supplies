<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_makeups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->comment('申请人');
            $table->foreignId('shift_id')->comment('班次');
            $table->date('date')->comment('排班日期（考勤归属日）');
            $table->dateTime('check_in_at')->nullable()->comment('补卡签到时间');
            $table->dateTime('check_out_at')->nullable()->comment('补卡签退时间');
            $table->text('reason')->comment('补卡原因');
            $table->string('status', 20)->default('pending')->comment('pending/approved/rejected');
            $table->foreignId('approver_id')->nullable()->comment('审批人');
            $table->dateTime('decided_at')->nullable()->comment('审批时间');
            $table->text('reject_reason')->nullable()->comment('驳回原因');
            $table->timestamps();

            $table->index(['status']);
            // 同一人对同一天的排班只允许有一条待审批申请
            $table->unique(['user_id', 'date', 'shift_id'], 'mk_user_date_shift');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_makeups');
    }
};
