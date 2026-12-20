<?php

namespace App\Enums;

/** 失物招领物品类别 */
enum LostFoundCategory: string
{
    case CERT = 'cert';
    case KEY = 'key';
    case DIGITAL = 'digital';
    case WALLET = 'wallet';
    case CLOTHING = 'clothing';
    case OTHER = 'other';

    public function label(): string
    {
        return match ($this) {
            self::CERT => '证件卡片',
            self::KEY => '钥匙',
            self::DIGITAL => '数码电子',
            self::WALLET => '钱包现金',
            self::CLOTHING => '衣物箱包',
            self::OTHER => '其他',
        };
    }

    /** @return array<array{value:string,label:string}> */
    public static function options(): array
    {
        return array_map(fn (self $c) => ['value' => $c->value, 'label' => $c->label()], self::cases());
    }
}
