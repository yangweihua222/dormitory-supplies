<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 值班日志「前台接待 → 移交其他部门」待办类型（todos.type 为 enum，必须同步扩容）
     */
    public function up(): void
    {
        Schema::table('todos', function (Blueprint $table) {
            $table->enum('type', [
                'handover', 'repair', 'scrap', 'handover_overdue', 'qty_mismatch', 'card_return', 'consult_transfer',
            ])->comment('类型')->change();
        });
    }

    public function down(): void
    {
        Schema::table('todos', function (Blueprint $table) {
            $table->enum('type', [
                'handover', 'repair', 'scrap', 'handover_overdue', 'qty_mismatch', 'card_return',
            ])->comment('类型')->change();
        });
    }
};
