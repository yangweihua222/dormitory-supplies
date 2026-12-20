<?php

namespace App\Enums;

/** 报废原因：文件4 报废审批表附则「符合以下条件者方可申请报废」四条原文 */
enum ScrapReason: string
{
    case OVER_AGE = 'over_age';
    case UNSAFE = 'unsafe';
    case OBSOLETE = 'obsolete';
    case USELESS = 'useless';

    public function label(): string
    {
        return match ($this) {
            self::OVER_AGE => '超过使用年限、结构陈旧、精度低劣、耗能较大又无法改装利用价值的',
            self::UNSAFE => '已达不到技术安全要求，存在安全隐患',
            self::OBSOLETE => '虽能使用，但已属于国家规定淘汰产品',
            self::USELESS => '确已丧失效能且无法修复或修复费用过高',
        };
    }

    /** @return array<array{value:string,label:string}> */
    public static function options(): array
    {
        return array_map(fn (self $c) => ['value' => $c->value, 'label' => $c->label()], self::cases());
    }
}
