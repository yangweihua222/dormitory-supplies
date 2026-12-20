<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lost_founds', function (Blueprint $table) {
            $table->id();
            $table->date('item_date')->comment('拾获/丢失日期');
            $table->enum('type', ['found', 'lost'])->comment('类型：拾获/挂失');
            $table->string('item_name', 100)->comment('物品名称');
            $table->enum('category', ['cert', 'key', 'digital', 'wallet', 'clothing', 'other'])->comment('物品类别');
            $table->string('location', 200)->nullable()->comment('拾获地点/丢失地点');
            $table->string('description', 1000)->nullable()->comment('物品特征描述');
            $table->foreignId('reporter_id')->nullable()->constrained('users')->nullOnDelete()->comment('登记人');
            $table->string('contact', 50)->nullable()->comment('联系方式');
            $table->enum('status', ['pending', 'claimed', 'returned'])->default('pending')->comment('状态：待认领/已认领/已归还');
            $table->string('claimant', 50)->nullable()->comment('认领人');
            $table->date('claimed_at')->nullable()->comment('认领日期');
            $table->string('remark', 1000)->nullable()->comment('备注');
            $table->timestamps();
            $table->softDeletes();

            $table->index('type');
            $table->index('status');
            $table->index('category');
            $table->index('item_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lost_founds');
    }
};
