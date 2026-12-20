<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 删除物资模块两张表（物资台账 / 出入库流水）。
 * 物资模块整体下线：代码、路由、菜单、待办、工作台统计均已移除，此处清理其数据表。
 * 历史建表迁移 2026_09_20_100000_create_materials_tables.php 保留不改动（迁移规范）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('material_stocks');
        Schema::dropIfExists('materials');
    }

    public function down(): void
    {
        // 回滚时重建空表，仅恢复表结构（历史数据不保留）。
        if (! Schema::hasTable('materials')) {
            Schema::create('materials', function (Blueprint $table) {
                $table->id();
                $table->enum('kind', ['fixed', 'consumable']);
                $table->enum('consumable_sub', ['appliance', 'bedding', 'cleaning', 'toiletries', 'prize', 'other'])->nullable();
                $table->string('name', 100);
                $table->unsignedSmallInteger('purchase_year');
                $table->unsignedSmallInteger('scrap_year')->nullable();
                $table->boolean('scrapped')->default(false);
                $table->unsignedSmallInteger('actual_scrap_year')->nullable();
                $table->string('location', 100);
                $table->enum('use_type', ['office', 'life']);
                $table->string('furniture_kind', 50)->nullable();
                $table->string('code', 50)->nullable();
                $table->unsignedInteger('qty')->default(0);
                $table->date('stock_in_at')->nullable();
                $table->string('stock_in_by', 50)->nullable();
                $table->date('stock_out_at')->nullable();
                $table->string('stock_out_by', 50)->nullable();
                $table->integer('stock')->default(0);
                $table->foreignId('created_by')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }
        if (! Schema::hasTable('material_stocks')) {
            Schema::create('material_stocks', function (Blueprint $table) {
                $table->id();
                $table->enum('direction', ['in', 'out']);
                $table->enum('type', ['fixed', 'consumable']);
                $table->string('category', 100);
                $table->unsignedInteger('qty');
                $table->string('code', 50)->nullable();
                $table->date('stock_date');
                $table->string('manager', 50);
                $table->string('location', 100);
                $table->string('remark', 500)->nullable();
                $table->foreignId('created_by')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }
    }
};
