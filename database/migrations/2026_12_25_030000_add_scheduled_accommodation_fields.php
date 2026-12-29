<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 退宿/调宿计划任务化 + 房间保洁拍照闭环所需字段。
 * 所有新字段默认 NULL，不回填历史数据（历史已退宿房间不触发待保洁图标）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accommodations', function (Blueprint $table) {
            // 定时任务/人工办理退宿的「办结」时刻（幂等标记 + 保洁判定的退宿时间基准）
            $table->dateTime('checkout_finalized_at')->nullable()->comment('退宿办结时间（定时任务或人工办理，幂等标记）');
            // 计划调宿：到期由定时任务执行真换房
            $table->date('planned_transfer_at')->nullable()->comment('计划调宿日期');
            $table->unsignedBigInteger('planned_room_id')->nullable()->comment('计划调宿目标房间');
            $table->unsignedInteger('planned_bed_no')->nullable()->comment('计划调宿目标床位');
            $table->dateTime('transfer_finalized_at')->nullable()->comment('计划调宿办结时间（幂等标记）');
            $table->index('checkout_finalized_at');
            $table->index('planned_transfer_at');
        });

        Schema::table('rooms', function (Blueprint $table) {
            // 最近一次「人员全部退宿/腾空」的时间；NULL 表示从未发生过新口径退宿（含一直空房/历史空房）
            $table->dateTime('last_vacated_at')->nullable()->comment('最近一次全员退宿腾空时间（触发待保洁）');
        });

        Schema::table('room_cleanings', function (Blueprint $table) {
            $table->unsignedBigInteger('room_id')->nullable()->comment('关联房源 id（拍照网图保洁）');
            $table->json('photos')->nullable()->comment('保洁拍照文件名列表');
            $table->index('room_id');
        });
    }

    public function down(): void
    {
        Schema::table('room_cleanings', function (Blueprint $table) {
            $table->dropIndex(['room_id']);
            $table->dropColumn(['room_id', 'photos']);
        });
        Schema::table('rooms', function (Blueprint $table) {
            $table->dropColumn(['last_vacated_at']);
        });
        Schema::table('accommodations', function (Blueprint $table) {
            $table->dropIndex(['checkout_finalized_at']);
            $table->dropIndex(['planned_transfer_at']);
            $table->dropColumn([
                'checkout_finalized_at', 'planned_transfer_at', 'planned_room_id',
                'planned_bed_no', 'transfer_finalized_at',
            ]);
        });
    }
};
