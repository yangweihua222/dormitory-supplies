<?php

namespace App\Enums;

/** 工作总结周期类型 */
enum SummaryPeriod: string
{
    case WEEK = 'week';
    case MONTH = 'month';
    case CUSTOM = 'custom';

    public function label(): string
    {
        return match ($this) {
            self::WEEK => '周报',
            self::MONTH => '月报',
            self::CUSTOM => '自定义',
        };
    }

    /** @return array<array{value:string,label:string}> */
    public static function options(): array
    {
        return array_map(
            fn (self $p) => ['value' => $p->value, 'label' => $p->label()],
            self::cases()
        );
    }
}
