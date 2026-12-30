<?php

namespace App\Enums;

enum LeaveType: string
{
    case ANNUAL = 'annual';
    case PERSONAL = 'personal';
    case SICK = 'sick';

    public function label(): string
    {
        return match ($this) {
            self::ANNUAL => '年假',
            self::PERSONAL => '事假',
            self::SICK => '病假',
        };
    }

    /** 可选请假类型：年假已下线，仅保留事假、病假；枚举值保留用于历史记录兼容。 */
    public static function options(): array
    {
        return array_map(
            fn (self $t) => ['value' => $t->value, 'label' => $t->label()],
            [self::PERSONAL, self::SICK]
        );
    }
}
