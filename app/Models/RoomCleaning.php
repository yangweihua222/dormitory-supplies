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
    ];

    protected function casts(): array
    {
        return [
            'cleaned_at' => 'datetime:Y-m-d H:i:s',
            'acceptance' => RoomCleaningAcceptance::class,
            'status' => EnvCleaningStatus::class,
        ];
    }

    public function reporter()
    {
        return $this->belongsTo(User::class, 'reporter_id');
    }
}
