<?php

namespace App\Enums;

/** 房间保洁验收情况：合格 / 不合格 */
enum RoomCleaningAcceptance: string
{
    case PASS = 'pass';
    case FAIL = 'fail';

    public function label(): string
    {
        return match ($this) {
            self::PASS => '合格',
            self::FAIL => '不合格',
        };
    }

    public function tagType(): string
    {
        return match ($this) {
            self::PASS => 'success',
            self::FAIL => 'danger',
        };
    }

    /** @return array<array{value:string,label:string}> */
    public static function options(): array
    {
        return array_map(fn (self $c) => ['value' => $c->value, 'label' => $c->label()], self::cases());
    }
}
