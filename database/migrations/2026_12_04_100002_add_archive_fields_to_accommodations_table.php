<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 住宿档案字段补齐（新版-住宿信息20261026.xlsx 的档案列）。
 * 房源网格/住宿管理的「详情」与导入导出会用到这些字段。
 * 保持 accommodations 现有协议字段、状态机不变。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accommodations', function (Blueprint $table) {
            $table->string('student_category', 50)->nullable()->comment('学生类别（本科/硕士/博士/非学历）');
            $table->string('student_status', 50)->nullable()->comment('学生状态（在读/复学）');
            $table->string('grade', 20)->nullable()->comment('年级');
            $table->smallInteger('leave_year')->nullable()->comment('离校年度');
            $table->string('contact', 50)->nullable()->comment('联系方式');
            $table->string('college', 100)->nullable()->comment('学院');
            $table->string('major', 100)->nullable()->comment('专业');
            $table->string('schooling', 10)->nullable()->comment('学制');
            $table->string('class_name', 50)->nullable()->comment('班级');
            $table->decimal('bed_standard', 10, 2)->nullable()->comment('床位标准');
            $table->string('funding_source', 50)->nullable()->comment('经费来源');
            $table->string('room_type', 50)->nullable()->comment('房间类型');
            $table->string('created_by_name', 50)->nullable()->comment('操作人（xlsx 人名）');
        });
    }

    public function down(): void
    {
        Schema::table('accommodations', function (Blueprint $table) {
            $table->dropColumn([
                'student_category', 'student_status', 'grade', 'leave_year', 'contact',
                'college', 'major', 'schooling', 'class_name', 'bed_standard',
                'funding_source', 'room_type', 'created_by_name',
            ]);
        });
    }
};
