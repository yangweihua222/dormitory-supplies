<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 住宿两段式：房源管理只创建「预操作单」，住宿办理里才真正办理。
 * - type：checkin=预安排入住 / transfer=预调宿 / checkout=预退宿
 * - status：pending=待办理 / processed=已办理（办理后从住宿办理列表消失）
 * - 不写 accommodations、不写 todos、不写 accommodation_events（工作量仅在真办理时记录）
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('accommodation_requests')) {
            return;
        }

        Schema::create('accommodation_requests', function (Blueprint $table) {
            $table->id();
            $table->enum('type', ['checkin', 'transfer', 'checkout'])->comment('预操作类型');
            $table->unsignedBigInteger('accommodation_id')->nullable()->comment('关联在住记录（预调宿/预退宿）');
            $table->string('student_no', 50);
            $table->string('name', 50);
            $table->enum('gender', ['male', 'female'])->nullable();
            $table->unsignedBigInteger('from_room_id')->nullable()->comment('原房间（预调宿/预退宿）');
            $table->string('from_room_no', 50)->nullable();
            $table->unsignedBigInteger('room_id')->nullable()->comment('目标房间（预入住/预调宿）；预退宿时为原房间');
            $table->string('room_no', 50)->nullable();
            $table->unsignedTinyInteger('bed_no')->nullable()->comment('目标床位号');
            $table->enum('status', ['pending', 'processed'])->default('pending');
            $table->timestamp('processed_at')->nullable();
            $table->unsignedBigInteger('processed_by')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('created_by_name', 50)->nullable();
            $table->timestamps();
            $table->index(['status', 'type']);
            $table->index('student_no');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accommodation_requests');
    }
};
