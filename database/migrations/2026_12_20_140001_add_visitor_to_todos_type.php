<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 人员来访待办（todos.type 为 enum，必须同步扩容，避免漏值冲掉现有类型）。
     */
    public function up(): void
    {
        Schema::table('todos', function (Blueprint $table) {
            $table->enum('type', [
                'handover', 'repair', 'scrap', 'handover_overdue', 'qty_mismatch', 'card_return', 'consult_transfer', 'visitor',
            ])->comment('类型')->change();
        });
    }

    public function down(): void
    {
        Schema::table('todos', function (Blueprint $table) {
            $table->enum('type', [
                'handover', 'repair', 'scrap', 'handover_overdue', 'qty_mismatch', 'card_return', 'consult_transfer',
            ])->comment('类型')->change();
        });
    }
};
