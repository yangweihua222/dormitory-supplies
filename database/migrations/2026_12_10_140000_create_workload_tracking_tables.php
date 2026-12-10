<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accommodation_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('accommodation_id')->constrained()->cascadeOnDelete();
            $table->string('action', 30)->comment('arrange_checkin/checkin_complete/transfer/checkout/handover');
            $table->foreignId('operator_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('student_no', 50)->nullable();
            $table->string('student_name', 100)->nullable();
            $table->string('room_no', 50)->nullable();
            $table->string('detail', 500)->nullable();
            $table->dateTime('occurred_at');
            $table->timestamps();
            $table->index(['operator_id', 'action', 'occurred_at'], 'acc_events_workload_index');
        });

        Schema::table('repairs', function (Blueprint $table) {
            $table->dateTime('completed_at')->nullable()->after('repair_status');
            $table->foreignId('completed_by')->nullable()->after('completed_at')->constrained('users')->nullOnDelete();
            $table->index(['completed_by', 'completed_at'], 'repairs_completed_workload_index');
        });

        foreach (['visitor_records', 'work_records', 'room_cards'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->index(['created_by', 'created_at'], $table->getTable().'_workload_index');
            });
        }
    }

    public function down(): void
    {
        foreach (['visitor_records', 'work_records', 'room_cards'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropIndex($table->getTable().'_workload_index');
            });
        }
        Schema::table('repairs', function (Blueprint $table) {
            $table->dropIndex('repairs_completed_workload_index');
            $table->dropConstrainedForeignId('completed_by');
            $table->dropColumn('completed_at');
        });
        Schema::dropIfExists('accommodation_events');
    }
};
