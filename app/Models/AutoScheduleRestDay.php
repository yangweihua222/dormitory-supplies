<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AutoScheduleRestDay extends Model
{
    protected $fillable = ['rule_id', 'batch_id', 'user_id', 'date'];

    protected $casts = [
        'date' => 'date:Y-m-d',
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
