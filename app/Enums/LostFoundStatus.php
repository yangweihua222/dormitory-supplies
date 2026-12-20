<?php

namespace App\Enums;

/** 失物招领状态流转：待认领 → 已认领 → 已归还 */
enum LostFoundStatus: string
{
    case PENDING = 'pending';
    case CLAIMED = 'claimed';
    case RETURNED = 'returned';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => '待认领',
            self::CLAIMED => '已认领',
            self::RETURNED => '已归还',
        };
    }

    public function tagType(): string
    {
        return match ($this) {
            self::PENDING => 'warning',
            self::CLAIMED => 'primary',
            self::RETURNED => 'success',
        };
    }

    /** @return array<array{value:string,label:string}> */
    public static function options(): array
    {
        return array_map(fn (self $c) => ['value' => $c->value, 'label' => $c->label()], self::cases());
    }
}
