<?php

namespace App\Enums;

/** 失物招领类型：拾获（捡到物品）/ 挂失（丢失物品） */
enum LostFoundType: string
{
    case FOUND = 'found';
    case LOST = 'lost';

    public function label(): string
    {
        return match ($this) {
            self::FOUND => '拾获',
            self::LOST => '挂失',
        };
    }

    public function tagType(): string
    {
        return match ($this) {
            self::FOUND => 'success',
            self::LOST => 'warning',
        };
    }

    /** @return array<array{value:string,label:string}> */
    public static function options(): array
    {
        return array_map(fn (self $c) => ['value' => $c->value, 'label' => $c->label()], self::cases());
    }
}
