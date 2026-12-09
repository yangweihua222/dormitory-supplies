<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('visitor_records', function (Blueprint $table) {
            $table->id();
            $table->date('visit_date')->comment('来访日期');
            $table->string('visit_time', 5)->comment('来访时间 HH:mm');
            $table->string('visitor_name', 50)->comment('来访客姓名');
            $table->string('id_number', 30)->nullable()->comment('证件号码');
            $table->string('phone', 30)->nullable()->comment('联系电话');
            $table->string('purpose', 500)->nullable()->comment('事由');
            $table->string('leave_time', 5)->nullable()->comment('离开时间 HH:mm');
            $table->string('remark', 500)->nullable()->comment('备注');
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->softDeletes();
            $table->index(['visit_date', 'visitor_name'], 'visitor_records_date_name_index');
        });

        Schema::create('work_records', function (Blueprint $table) {
            $table->id();
            $table->date('record_date')->comment('工作日期');
            $table->string('type', 20)->comment('inspection/emergency/facility/public_health/lost_found/other');
            $table->string('description', 1000)->comment('事件描述');
            $table->boolean('is_reported')->default(false)->comment('是否上报');
            $table->string('handling', 1000)->nullable()->comment('处置情况');
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->softDeletes();
            $table->index(['record_date', 'type'], 'work_records_date_type_index');
        });

        $now = now();
        $ids = [];
        foreach ([
            ['key' => 'visitor', 'label' => '人员来访', 'icon' => 'users', 'sort' => 6],
            ['key' => 'work-record', 'label' => '工作记录', 'icon' => 'list', 'sort' => 7],
        ] as $menu) {
            $existing = DB::table('menus')->where('key', $menu['key'])->first();
            if ($existing) {
                DB::table('menus')->where('id', $existing->id)->update($menu);
                $ids[] = $existing->id;
            } else {
                $ids[] = DB::table('menus')->insertGetId($menu + ['created_at' => $now, 'updated_at' => $now]);
            }
        }
        foreach (DB::table('users')->pluck('id') as $uid) {
            foreach ($ids as $mid) {
                DB::table('user_menu_permissions')->updateOrInsert(
                    ['user_id' => $uid, 'menu_id' => $mid],
                    ['created_at' => $now, 'updated_at' => $now]
                );
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('menus')->whereIn('key', ['visitor', 'work-record'])->pluck('id');
        DB::table('user_menu_permissions')->whereIn('menu_id', $ids)->delete();
        DB::table('menus')->whereIn('id', $ids)->delete();
        Schema::dropIfExists('work_records');
        Schema::dropIfExists('visitor_records');
    }
};
