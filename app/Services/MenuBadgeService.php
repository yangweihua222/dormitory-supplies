<?php

namespace App\Services;

use App\Enums\TodoStatus;
use App\Enums\TodoType;
use App\Models\Accommodation;
use App\Models\Todo;
use App\Models\User;

/**
 * 侧边栏菜单数字角标（快捷入口迁移到导航后共用）。
 *
 * 口径与待办流一致（Todo::visibleTo）：staff 只看本人，管理员/主管看全部。
 * 仅三类挂角标：住宿办理（住宿交接待办）、房卡借售（房卡归还）、设施报修（报修）。
 * 只统计未完成；交接按来源模块归类（source_type=Accommodation）。
 *
 * ⚠️ 物资管理菜单开放时，需在此补「物资列表」的报废提醒(scrap)+数量不符(qty_mismatch)角标。
 */
class MenuBadgeService
{
    /** @return array<string,int> key => 未完成待办数 */
    public static function counts(User $user): array
    {
        $counts = Todo::query()
            ->visibleTo($user)
            ->where('status', TodoStatus::PENDING)
            ->where(function ($q) {
                $q->where(function ($repair) {
                    $repair->where('type', TodoType::REPAIR)
                        ->orWhere('type', TodoType::CARD_RETURN);
                })
                    ->orWhere(function ($handover) {
                        $handover->where('type', TodoType::HANDOVER)
                            ->where('source_type', Accommodation::class);
                    });
            })
            ->selectRaw('type, COUNT(*) as aggregate')
            ->groupBy('type')
            ->pluck('aggregate', 'type');

        return [
            'accommodation' => (int) $counts->get(TodoType::HANDOVER->value, 0),
            'card' => (int) $counts->get(TodoType::CARD_RETURN->value, 0),
            'repair' => (int) $counts->get(TodoType::REPAIR->value, 0),
        ];
    }
}
