<?php

namespace App\Models;

use App\Enums\WorkRecordType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class WorkRecord extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'record_date', 'type', 'description', 'is_reported', 'handling', 'created_by',
    ];

    protected $casts = [
        'record_date' => 'date:Y-m-d',
        'type' => WorkRecordType::class,
        'is_reported' => 'boolean',
    ];

    public function attachments()
    {
        return $this->hasMany(Attachment::class, 'related_id')->where('related_type', 'work_record');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
