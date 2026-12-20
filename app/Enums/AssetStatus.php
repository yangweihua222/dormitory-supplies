<?php

namespace App\Enums;

/** 资产状态：库存 / 在用 / 报废（同一件资产的三个状态，不是三类资产） */
enum AssetStatus: string
{
    case STOCK = 'stock';
    case IN_USE = 'in_use';
    case SCRAPPED = 'scrapped';

    public function label(): string
    {
        return match ($this) {
            self::STOCK => '库存',
            self::IN_USE => '在用',
            self::SCRAPPED => '报废',
        };
    }

    public function tagType(): string
    {
        return match ($this) {
            self::STOCK => 'info',
            self::IN_USE => 'success',
            self::SCRAPPED => 'danger',
        };
    }

    /** @return array<array{value:string,label:string}> */
    public static function options(): array
    {
        return array_map(fn (self $c) => ['value' => $c->value, 'label' => $c->label()], self::cases());
    }
}
