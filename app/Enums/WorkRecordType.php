<?php

namespace App\Enums;

enum WorkRecordType: string
{
    case INSPECTION = 'inspection';
    case EMERGENCY = 'emergency';
    case FACILITY = 'facility';
    case PUBLIC_HEALTH = 'public_health';
    case LOST_FOUND = 'lost_found';
    case OTHER = 'other';

    public function label(): string
    {
        return match ($this) {
            self::INSPECTION => '上级视察',
            self::EMERGENCY => '应急处置',
            self::FACILITY => '设施保障',
            self::PUBLIC_HEALTH => '公共卫生',
            self::LOST_FOUND => '失物招领',
            self::OTHER => '其他',
        };
    }

    public static function options(): array
    {
        // 设施保障已停用，不再出现在新增/编辑下拉；保留枚举值以兼容历史记录与导出。
        return array_map(
            fn ($case) => ['value' => $case->value, 'label' => $case->label()],
            array_values(array_filter(self::cases(), fn ($case) => $case !== self::FACILITY)),
        );
    }
}
