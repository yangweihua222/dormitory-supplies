<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rooms', function (Blueprint $table) {
            $table->id();
            // 房间号判重按「楼层 + room_no」，不同楼层可同号，故 room_code 不作唯一约束（仅普通索引）
            $table->string('room_code', 50)->comment('房间编码');
            $table->string('room_no', 50)->comment('房间号');
            $table->enum('type', ['dorm', 'kitchen', 'warehouse', 'drying', 'office', 'public'])
                ->comment('类型：宿舍/公共厨房/库房/晾衣间/办公室/公共区域');
            $table->unsignedInteger('beds')->default(0)->comment('床位数');
            $table->string('remark', 500)->nullable()->comment('备注（原型表单有此字段）');
            $table->timestamps();
            $table->softDeletes();

            $table->index('room_no');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rooms');
    }
};
