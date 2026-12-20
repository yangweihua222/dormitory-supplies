<?php

namespace App\Models;

use App\Enums\EnvCleaningStatus;
use App\Enums\EnvCleaningType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class EnvCleaning extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'type', 'start_at', 'area', 'room_count', 'curtain_count',
        'install_at', 'floor', 'status', 'reporter_id', 'remark',
    ];

    protected function casts(): array
    {
        return [
            'start_at' => 'datetime:Y-m-d H:i:s',
            'install_at' => 'date:Y-m-d',
            'type' => EnvCleaningType::class,
            'status' => EnvCleaningStatus::class,
            'room_count' => 'integer',
            'curtain_count' => 'integer',
        ];
    }

    public function reporter()
    {
        return $this->belongsTo(User::class, 'reporter_id');
    }
}
