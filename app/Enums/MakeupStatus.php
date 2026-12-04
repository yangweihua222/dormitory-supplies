<?php

namespace App\Enums;

/**
 * 补卡申请状态
 */
enum MakeupStatus: string
{
    case PENDING = 'pending';
    case APPROVED = 'approved';
    case REJECTED = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => '待审批',
            self::APPROVED => '已通过',
            self::REJECTED => '已驳回',
        };
    }
}
