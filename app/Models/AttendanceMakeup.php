<?php

namespace App\Models;

use App\Enums\MakeupStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceMakeup extends Model
{
    protected $fillable = [
        'user_id', 'shift_id', 'date', 'check_in_at', 'check_out_at',
        'reason', 'status', 'approver_id', 'decided_at', 'reject_reason',
    ];

    protected $casts = [
        'date' => 'date',
        'check_in_at' => 'datetime',
        'check_out_at' => 'datetime',
        'decided_at' => 'datetime',
        'status' => MakeupStatus::class,
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_id');
    }

    public function isPending(): bool
    {
        return $this->status === MakeupStatus::PENDING;
    }
}
