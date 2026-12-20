<?php

namespace App\Models;

use App\Enums\AssetStatus;
use App\Enums\ScrapReason;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** 资产台账：逐件一条，status 区分库存/在用/报废；四份台账统一到这一张表 */
class Asset extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'asset_no', 'asset_name', 'spec_model', 'unit_price', 'purchase_date',
        'status', 'use_status', 'location', 'manager', 'scrap_reason', 'remark',
    ];

    protected function casts(): array
    {
        return [
            'status' => AssetStatus::class,
            'scrap_reason' => ScrapReason::class,
            'unit_price' => 'decimal:2',
        ];
    }

    public function scopeOfStatus($query, string $status)
    {
        return $query->where('status', $status);
    }
}
