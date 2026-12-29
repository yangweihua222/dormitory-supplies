<?php

namespace App\Models;

use App\Enums\EnvCleaningStatus;
use App\Enums\RoomCleaningAcceptance;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class RoomCleaning extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'cleaned_at', 'room_no', 'acceptance', 'status', 'reporter_id', 'remark',
        'room_id', 'photos',
    ];

    protected function casts(): array
    {
        return [
            'cleaned_at' => 'datetime:Y-m-d H:i:s',
            'acceptance' => RoomCleaningAcceptance::class,
            'status' => EnvCleaningStatus::class,
            'photos' => 'array',
        ];
    }

    public function room()
    {
        return $this->belongsTo(Room::class, 'room_id');
    }

    public function reporter()
    {
        return $this->belongsTo(User::class, 'reporter_id');
    }
}
