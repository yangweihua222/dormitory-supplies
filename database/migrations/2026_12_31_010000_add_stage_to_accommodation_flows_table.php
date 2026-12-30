<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accommodation_flows', function (Blueprint $table) {
            // 既有 checkin/transfer/checkout 表示业务；stage 区分预安排与正式办理。
            // 旧流水默认 complete，保持原调宿历史口径不变。
            $table->enum('stage', ['pre', 'complete'])->default('complete')->after('action');
            $table->unsignedBigInteger('request_id')->nullable()->after('stage')->comment('预操作单 ID，用于关联预安排与正式办理');
            $table->unsignedBigInteger('source_flow_id')->nullable()->after('request_id')->comment('对应的预安排流水 ID');
            $table->index(['stage']);
            $table->index(['request_id']);
            $table->index(['source_flow_id']);
        });
    }

    public function down(): void
    {
        Schema::table('accommodation_flows', function (Blueprint $table) {
            $table->dropIndex(['stage']);
            $table->dropIndex(['request_id']);
            $table->dropIndex(['source_flow_id']);
            $table->dropColumn(['stage', 'request_id', 'source_flow_id']);
        });
    }
};
