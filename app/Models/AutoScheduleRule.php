<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AutoScheduleRule extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'long_white_shift_id', 'start_date', 'end_date', 'last_generated_at', 'created_by',
    ];

    protected $casts = [
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
        'last_generated_at' => 'datetime',
    ];

    public function members(): HasMany
    {
        return $this->hasMany(AutoScheduleRuleMember::class, 'rule_id')->orderBy('sort_no')->orderBy('id');
    }

    public function longWhiteShift()
    {
        return $this->belongsTo(Shift::class, 'long_white_shift_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
