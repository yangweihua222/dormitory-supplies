<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 住宿业务办理留痕：安排入住、入住办理、调宿、退宿、交接。 */
class AccommodationEvent extends Model
{
    protected $fillable = [
        'accommodation_id', 'action', 'operator_id', 'student_no', 'student_name',
        'room_no', 'detail', 'occurred_at',
    ];

    protected $casts = ['occurred_at' => 'datetime'];

    public function accommodation()
    {
        return $this->belongsTo(Accommodation::class);
    }

    public function operator()
    {
        return $this->belongsTo(User::class, 'operator_id');
    }
}
