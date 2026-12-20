<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** 报废审批单：表头+明细(JSON)+签字区，对应文件4打印版；是动作凭证，不是资产状态 */
class ScrapApplication extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'form_unit', 'applicant', 'phone', 'apply_date',
        'items', 'total_count', 'total_price',
        'signer_applicant', 'date_applicant',
        'signer_unit_head', 'date_unit_head',
        'signer_second_unit', 'date_second_unit',
        'signer_logistics', 'date_logistics',
        'signer_asset_office', 'date_asset_office',
        'signer_receiver', 'date_receiver',
    ];

    protected function casts(): array
    {
        return [
            'items' => 'array',
            'apply_date' => 'date:Y-m-d',
            'total_price' => 'decimal:2',
        ];
    }
}
