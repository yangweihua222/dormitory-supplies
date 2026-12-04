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
        'extended_bed', 'updated_by_name',
    ];

    protected $casts = [
        'type' => RoomType::class,
        'beds' => 'integer',
        'floor' => 'integer',
        'extended_bed' => 'boolean',
        'lodging_standard' => 'decimal:2',
        'area' => 'decimal:2',
    ];

    public function furnitures(): HasMany
    {
        return $this->hasMany(RoomFurniture::class);
    }

    public function accommodations(): HasMany
    {
        return $this->hasMany(Accommodation::class);
    }

    /** 当前在住人数 */
    public function livingCount(): int
    {
        return $this->accommodations()->where('status', 'living')->count();
    }

    /** 网格四态：disabled（dorm_type=不可用 或 0 床）/ full / partial / empty */
    public function gridState(?int $occupied = null): string
    {
        if ($this->dorm_type === '不可用' || (int) $this->beds <= 0) {
            return 'disabled';
        }
        $occupied ??= $this->livingCount();
        if ($occupied >= (int) $this->beds) {
            return 'full';
        }
        return $occupied > 0 ? 'partial' : 'empty';
    }

    public function isFull(): bool
    {
        return $this->livingCount() >= (int) $this->beds;
    }
}
