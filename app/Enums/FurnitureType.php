<?php

namespace App\Enums;

/** 家具类型：文件2/3 库存与报废统计表第5行列出的五种 */
enum FurnitureType: string
{
    case SINGLE_BED = '单人铁床';
    case BUNK_BED = '上下铁床';
    case DESK = '写字桌';
    case CHAIR = '椅子';
    case WARDROBE = '衣柜';

    public function label(): string
    {
        return $this->value;
    }

    /** @return array<array{value:string,label:string}> */
    public static function options(): array
    {
        return array_map(fn (self $c) => ['value' => $c->value, 'label' => $c->label()], self::cases());
    }
}
