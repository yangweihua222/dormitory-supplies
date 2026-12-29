<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('holidays')) {
            return;
        }
        Schema::create('holidays', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->comment('假期名称，如寒假、暑假');
            $table->date('start_date')->comment('假期开始日期');
            $table->date('end_date')->comment('假期结束日期');
            $table->unsignedBigInteger('created_by')->nullable()->comment('创建人ID');
            $table->timestamps();
            $table->index(['start_date', 'end_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('holidays');
    }
};
