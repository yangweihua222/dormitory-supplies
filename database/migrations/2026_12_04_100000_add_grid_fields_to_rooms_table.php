<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 房源网格化字段（依据 新版-房源信息.xlsx 的 10 列）。
 * room_code / room_no / beds 已有，其余按 xlsx 补列。
 * 房间四态（未住满/已住满/空/禁用）不存字段，实时由 beds + 在住数计算。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rooms', function (Blueprint $table) {
            $table->string('gender', 10)->nullable()->comment('房间性别：男/女（xlsx 房间性别）');
            $table->decimal('lodging_standard', 10, 2)->nullable()->comment('住宿标准（xlsx）');
            $table->string('dorm_type', 50)->nullable()->comment('宿舍类型名称（xlsx）：学生宿舍/留学生2人间等');
            $table->unsignedTinyInteger('floor')->nullable()->comment('楼层（xlsx）');
            $table->decimal('area', 8, 2)->nullable()->comment('房间面积平米（xlsx）');
            $table->boolean('extended_bed')->default(false)->comment('是否加长床位（xlsx）');
            $table->string('updated_by_name', 50)->nullable()->comment('修改人姓名（xlsx，冗余文本，不关联用户表）');

            $table->index('floor');
            $table->index('dorm_type');
        });
    }

    public function down(): void
    {
        Schema::table('rooms', function (Blueprint $table) {
            $table->dropIndex(['floor']);
            $table->dropIndex(['dorm_type']);
            $table->dropColumn([
                'gender', 'lodging_standard', 'dorm_type', 'floor',
                'area', 'extended_bed', 'updated_by_name',
            ]);
        });
    }
};
