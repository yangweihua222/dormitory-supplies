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
        'install_at', 'floor', 'cleaning_company', 'cleaning_count', 'amount',
        'disinfection_area', 'disinfection_content', 'status', 'reporter_id', 'remark',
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
            'cleaning_count' => 'integer',
            'amount' => 'decimal:2',
            'disinfection_area' => 'decimal:2',
        ];
    }

    public function reporter()
    {
        return $this->belongsTo(User::class, 'reporter_id');
    }
}
