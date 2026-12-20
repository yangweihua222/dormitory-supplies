<?php

namespace App\Enums;

/** 环境卫生状态：未完成 / 已完成 */
enum EnvCleaningStatus: string
{
    case PENDING = 'pending';
    case DONE = 'done';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => '未完成',
            self::DONE => '已完成',
        };
    }

    public function tagType(): string
    {
        return match ($this) {
            self::PENDING => 'warning',
            self::DONE => 'success',
        };
    }

    /** @return array<array{value:string,label:string}> */
    public static function options(): array
    {
        return array_map(fn (self $c) => ['value' => $c->value, 'label' => $c->label()], self::cases());
    }
}
