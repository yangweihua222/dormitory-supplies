<?php

namespace App\Enums;

/** 环境卫生类型：环境消杀 / 窗帘清洗 / 油烟机清洗 */
enum EnvCleaningType: string
{
    case DISINFECT = 'disinfect';
    case CURTAIN = 'curtain';
    case HOOD = 'hood';

    public function label(): string
    {
        return match ($this) {
            self::DISINFECT => '环境消杀',
            self::CURTAIN => '窗帘清洗',
            self::HOOD => '油烟机清洗',
        };
    }

    public function tagType(): string
    {
        return match ($this) {
            self::DISINFECT => 'success',
            self::CURTAIN => 'primary',
            self::HOOD => 'warning',
        };
    }

    /** @return array<array{value:string,label:string}> */
    public static function options(): array
    {
        return array_map(fn (self $c) => ['value' => $c->value, 'label' => $c->label()], self::cases());
    }
}
