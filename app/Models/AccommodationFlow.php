<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 住宿流水账单：入住 / 调宿 / 退宿操作留痕。
 * 暂不展示，只做数据记录。
 */
class AccommodationFlow extends Model
{
    protected $fillable = [
        'accommodation_id', 'student_no', 'name', 'action', 'stage', 'action_label',
        'request_id', 'source_flow_id',
        'room_id', 'room_no', 'from_room_no', 'bed_no', 'action_at', 'operator',
        'is_belongings_cleared', 'furniture_state', 'has_transfer_application',
        'has_checkout_order', 'card_returned', 'card_transferred', 'remark',
    ];

    protected $casts = [
        'action_at' => 'datetime',
        'is_belongings_cleared' => 'boolean',
        'has_transfer_application' => 'boolean',
        'has_checkout_order' => 'boolean',
        'card_returned' => 'boolean',
        'card_transferred' => 'boolean',
    ];

    public function accommodation(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Accommodation::class);
    }
}
