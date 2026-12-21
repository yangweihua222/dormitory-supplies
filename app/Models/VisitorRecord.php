<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class VisitorRecord extends Model
{
    use HasFactory, SoftDeletes;

    public const STATUS_PENDING = 'pending';
    public const STATUS_COMPLETED = 'completed';

    protected $fillable = [
        'visit_date', 'visit_time', 'visitor_name', 'id_card_photo', 'id_number', 'phone',
        'purpose', 'leave_time', 'remark', 'created_by', 'status', 'leave_time_locked',
    ];

    protected $hidden = ['remark'];

    protected $casts = [
        'visit_date' => 'date:Y-m-d',
        'leave_time_locked' => 'boolean',
    ];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function getStatusLabelAttribute(): string
    {
        return $this->status === self::STATUS_COMPLETED ? '已完成' : '未完成';
    }

    /**
     * 完成动作里的离开时间裁决口（待办完成 / 编辑改状态 都走这里）。
     *
     * 规则：
     * - 已锁定（过 22:00 由定时任务填的 22:00）→ 离开时间保持 22:00，绝不动；
     * - 未锁定但已有手动填写的离开时间 → 尊重手动值，不动；
     * - 未锁定且离开时间为空 → 用完成时刻（now 的 H:i）作为离开时间。
     */
    public function applyCompletionLeaveTime(): void
    {
        if (! $this->leave_time_locked && empty($this->leave_time)) {
            $this->leave_time = now()->format('H:i');
        }
    }

    /**
     * 由待办点完成时反写：置已完成 + 离开时间裁决。
     */
    public function markCompleted(): void
    {
        $this->status = self::STATUS_COMPLETED;
        $this->applyCompletionLeaveTime();
        $this->save();
    }
}
