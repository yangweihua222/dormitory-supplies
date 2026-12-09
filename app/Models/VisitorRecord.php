<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class VisitorRecord extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'visit_date', 'visit_time', 'visitor_name', 'id_number', 'phone',
        'purpose', 'leave_time', 'remark', 'created_by',
    ];

    protected $casts = ['visit_date' => 'date:Y-m-d'];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
