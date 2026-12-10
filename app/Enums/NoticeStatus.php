<?php

namespace App\Enums;

/** 公告状态：仅 published 对普通用户可见 */
enum NoticeStatus: string
{
    case DRAFT = 'draft';
    case PUBLISHED = 'published';
    case WITHDRAWN = 'withdrawn';

    public function label(): string
    {
        return match ($this) {
            self::DRAFT => '草稿',
            self::PUBLISHED => '已发布',
            self::WITHDRAWN => '已撤回',
        };
    }

    /** Element Plus tag 类型 */
    public function tagType(): string
    {
        return match ($this) {
            self::DRAFT => 'info',
            self::PUBLISHED => 'success',
            self::WITHDRAWN => 'danger',
        };
    }

    /** @return array<array{value:string,label:string}> */
    public static function options(): array
    {
        return array_map(
            fn (self $s) => ['value' => $s->value, 'label' => $s->label()],
            self::cases()
        );
    }
}
