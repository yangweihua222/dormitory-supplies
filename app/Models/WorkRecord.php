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
        'record_date', 'type', 'description', 'is_reported', 'handling', 'created_by', 'read_by', 'read_at',
    ];

    protected $casts = [
        'record_date' => 'date:Y-m-d',
        'type' => WorkRecordType::class,
        'is_reported' => 'boolean',
        'read_at' => 'datetime:Y-m-d H:i',
    ];

    public function attachments()
    {
        return $this->hasMany(Attachment::class, 'related_id')->where('related_type', 'work_record');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reader()
    {
        return $this->belongsTo(User::class, 'read_by');
    }
}
