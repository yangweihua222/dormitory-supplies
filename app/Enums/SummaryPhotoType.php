<?php

namespace App\Enums;

/** 个人总结照片类型：选填，整条总结共用 */
enum SummaryPhotoType: string
{
    case WORK = 'work';
    case MEETING = 'meeting';
    case TRAINING = 'training';

    public function label(): string
    {
        return match ($this) {
            self::WORK => '工作照片',
            self::MEETING => '参会照片',
            self::TRAINING => '培训照片',
        };
    }

    public static function options(): array
    {
        return array_map(fn (self $type) => ['value' => $type->value, 'label' => $type->label()], self::cases());
    }
}
