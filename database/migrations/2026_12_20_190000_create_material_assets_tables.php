<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 资产台账 + 报废审批单（物资管理重新设计）。
     * 一张资产表用 status 区分库存/在用/报废；报废审批单是单据，明细存 JSON。
     * 注意：开发期存档供测试用；上线按手动 SQL 清单执行，本迁移不随包上传。
     */
    public function up(): void
    {
        Schema::create('assets', function (Blueprint $table) {
            $table->id();
            $table->string('asset_no', 100)->nullable()->comment('资产编号（台账里很多没填）');
            $table->string('asset_name', 100)->comment('资产名称/家具类型');
            $table->string('spec_model', 100)->nullable()->comment('规格型号');
            $table->decimal('unit_price', 12, 2)->nullable()->comment('单价');
            $table->string('purchase_date', 30)->nullable()->comment('购置年限/年月（字符串兼容 2018 / 2012.8.20）');
            $table->enum('status', ['stock', 'in_use', 'scrapped'])->default('stock')->comment('状态：库存/在用/报废');
            $table->string('use_status', 20)->nullable()->comment('使用状态：在用/存储（仅 status=in_use 有意义）');
            $table->string('location', 100)->nullable()->comment('使用地点/存放地点（房间号）');
            $table->string('manager', 100)->nullable()->comment('管理人');
            $table->string('scrap_reason', 30)->nullable()->comment('报废原因 code（报废时填）');
            $table->string('remark', 1000)->nullable()->comment('备注');
            $table->timestamps();
            $table->softDeletes();

            $table->index('status');
            $table->index('asset_name');
            $table->index('location');
        });

        Schema::create('scrap_applications', function (Blueprint $table) {
            $table->id();
            $table->string('form_unit', 100)->nullable()->comment('填表单位');
            $table->string('applicant', 100)->nullable()->comment('申请人');
            $table->string('phone', 50)->nullable()->comment('电话');
            $table->date('apply_date')->nullable()->comment('申请日期');
            $table->json('items')->nullable()->comment('报废明细JSON数组：序号/资产编号/设备名称/规格型号/单价/购置年月/报废原因/存放地点');
            $table->unsignedInteger('total_count')->default(0)->comment('总件数');
            $table->decimal('total_price', 14, 2)->default(0)->comment('价格合计');
            // 六栏签字区（仅登记，供打印）
            $table->string('signer_applicant', 100)->nullable();
            $table->string('date_applicant', 30)->nullable();
            $table->string('signer_unit_head', 100)->nullable();
            $table->string('date_unit_head', 30)->nullable();
            $table->string('signer_second_unit', 100)->nullable();
            $table->string('date_second_unit', 30)->nullable();
            $table->string('signer_logistics', 100)->nullable();
            $table->string('date_logistics', 30)->nullable();
            $table->string('signer_asset_office', 100)->nullable();
            $table->string('date_asset_office', 30)->nullable();
            $table->string('signer_receiver', 100)->nullable();
            $table->string('date_receiver', 30)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('apply_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scrap_applications');
        Schema::dropIfExists('assets');
    }
};
