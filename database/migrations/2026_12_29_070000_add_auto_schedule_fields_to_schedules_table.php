<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['auto_rule_id', 'auto_batch_id'] as $column) {
            if (! Schema::hasColumn('schedules', $column)) {
                Schema::table('schedules', function (Blueprint $table) use ($column) {
                    if ($column === 'auto_rule_id') {
                        $table->unsignedBigInteger($column)->nullable()->comment('自动排班规则ID');
                        $table->index($column, 'schedules_auto_rule_index');
                    } else {
                        $table->char($column, 36)->nullable()->comment('自动排班生成批次');
                        $table->index($column, 'schedules_auto_batch_index');
                    }
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['auto_rule_id', 'auto_batch_id'] as $column) {
            if (Schema::hasColumn('schedules', $column)) {
                Schema::table('schedules', function (Blueprint $table) use ($column) {
                    $table->dropIndex($column === 'auto_rule_id' ? 'schedules_auto_rule_index' : 'schedules_auto_batch_index');
                    $table->dropColumn($column);
                });
            }
        }
    }
};
