<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * 公共秩序巡查记录：每个内保人员每天一条，早/中/晚三次巡查。
 * 状态为派生值（三次全勾=完成），不落库，避免与勾选不一致。
 */
class PublicOrderRecord extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id', 'record_date', 'morning', 'noon', 'evening', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'record_date' => 'date:Y-m-d',
            'morning' => 'boolean',
            'noon' => 'boolean',
            'evening' => 'boolean',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** 三次全勾=完成 */
    public function isDone(): bool
    {
        return $this->morning && $this->noon && $this->evening;
    }

    public function statusLabel(): string
    {
        return $this->isDone() ? '完成' : '未完成';
    }
}
