<?php

namespace App\Enums;

/** 维修跟修类型：旗杆维护 / 设施改造 */
enum RepairFollowType: string
{
    case POLE = 'pole';
    case FACILITY = 'facility';

    public function label(): string
    {
        return match ($this) {
            self::POLE => '旗杆维护',
            self::FACILITY => '设施改造',
        };
    }

    public function tagType(): string
    {
        return match ($this) {
            self::POLE => 'primary',
            self::FACILITY => 'warning',
        };
    }

    /** @return array<array{value:string,label:string}> */
    public static function options(): array
    {
        return array_map(fn (self $c) => ['value' => $c->value, 'label' => $c->label()], self::cases());
    }
}
