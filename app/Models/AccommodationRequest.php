<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 住宿预操作单（两段式第一段）。
 * 房源管理里的安排入住/调宿/退宿只创建本表记录，不改动 accommodations；
 * 住宿办理里点办理时执行真操作并把 status 置 processed。
 */
class AccommodationRequest extends Model
{
    public const TYPE_LABELS = [
        'checkin' => '预安排入住',
        'transfer' => '预调宿',
        'checkout' => '预退宿',
    ];

    protected $fillable = [
        'type', 'accommodation_id', 'student_no', 'name', 'gender',
        'from_room_id', 'from_room_no', 'room_id', 'room_no', 'bed_no',
        'status', 'processed_at', 'processed_by', 'created_by', 'created_by_name',
    ];

    protected $casts = [
        'processed_at' => 'datetime',
        'bed_no' => 'integer',
    ];

    public function typeLabel(): string
    {
        return self::TYPE_LABELS[$this->type] ?? $this->type;
    }

    public function accommodation(): BelongsTo
    {
        return $this->belongsTo(Accommodation::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class, 'room_id');
    }

    public function fromRoom(): BelongsTo
    {
        return $this->belongsTo(Room::class, 'from_room_id');
    }

    public function processor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processed_by');
    }
}
