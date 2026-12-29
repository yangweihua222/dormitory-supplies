<?php

namespace App\Models;

use App\Enums\RoomType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Room extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'room_code', 'room_no', 'type', 'beds', 'remark',
        'gender', 'lodging_standard', 'dorm_type', 'floor', 'area',
        'extended_bed', 'updated_by_name', 'last_vacated_at',
    ];

    protected $casts = [
        'type' => RoomType::class,
        'beds' => 'integer',
        'floor' => 'integer',
        'extended_bed' => 'boolean',
        'lodging_standard' => 'decimal:2',
        'area' => 'decimal:2',
        'last_vacated_at' => 'datetime',
    ];

    public function furnitures(): HasMany
    {
        return $this->hasMany(RoomFurniture::class);
    }

    public function accommodations(): HasMany
    {
        return $this->hasMany(Accommodation::class);
    }

    /** 当前有效在住人数（退宿到期的待退宿记录不再占床） */
    public function livingCount(): int
    {
        return $this->accommodations()->effectiveLiving()->count();
    }

    /** 网格三态：full / partial / empty（按在住人数与床位实时计算） */
    public function gridState(?int $occupied = null): string
    {
        $occupied ??= $this->livingCount();
        $beds = (int) $this->beds;
        if ($beds > 0 && $occupied >= $beds) {
            return 'full';
        }
        return $occupied > 0 ? 'partial' : 'empty';
    }

    public function isFull(): bool
    {
        return $this->livingCount() >= (int) $this->beds;
    }
}
