<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Holiday extends Model
{
    protected $fillable = ['name', 'start_date', 'end_date', 'created_by'];

    protected $casts = [
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
    ];

    /** 与给定日期区间有交集的假期（供日历展示与后续自动排班过滤复用） */
    public function scopeOverlapping(Builder $query, string $start, string $end): Builder
    {
        return $query->where('start_date', '<=', $end)
            ->where('end_date', '>=', $start);
    }

    /** 指定日期（Y-m-d）是否落在该假期内 */
    public function containsDate(string $date): bool
    {
        return $date >= $this->start_date?->format('Y-m-d')
            && $date <= $this->end_date?->format('Y-m-d');
    }
}
