<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AutoScheduleRuleMember extends Model
{
    protected $fillable = ['rule_id', 'user_id', 'sort_no', 'cycle'];

    protected $casts = [
        'cycle' => 'array',
        'sort_no' => 'integer',
    ];

    public function rule(): BelongsTo
    {
        return $this->belongsTo(AutoScheduleRule::class, 'rule_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
