<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DutyLog extends Model
{
    /** 分类标签（与控制器的 CATEGORIES 保持同步） */
    public const CATEGORY_LABELS = [
        'reception' => '前台接待',
        'exception' => '异常情况',
        'service' => '服务保障',
    ];

    public function categoryLabel(): string
    {
        return self::CATEGORY_LABELS[$this->category] ?? (string) $this->category;
    }

    protected $fillable = [
        'log_date',
        'category',
        'detail',
        'creator_id',
        'status',
        'handoff_done',
        'handed_over_at',
    ];

    protected $casts = [
        'log_date' => 'date',
        'detail' => 'array',
        'handoff_done' => 'boolean',
        'handed_over_at' => 'datetime',
    ];

    public function creator()
    {
        return $this->belongsTo(User::class, 'creator_id');
    }
}
