<?php

namespace App\Services;

use App\Enums\ApproveStatus;
use App\Enums\TodoStatus;
use App\Enums\TodoType;
use App\Models\AccommodationRequest;
use App\Models\Leave;
use App\Models\Todo;
use App\Models\User;

/**
 * 侧边栏菜单数字角标（快捷入口迁移到导航后共用）。
 *
 * 角标按菜单共享：统计该模块全部未完成待办，不按当前用户指派关系过滤。
 * 前端仅在用户拥有对应菜单权限时展示；待办列表仍按各自的指派范围展示。
 * 四类挂角标：住宿办理（未办理的住宿申请单）、房卡借售（房卡归还）、设施报修（报修）、
 * 请假列表（待审批单数，仅主管/管理员挂红点——审批是管理侧职责，工作人员不展示）。
 * 只统计未完成；住宿办理红点=待办理申请数（预安排入住/预调宿/预退宿），
 * 补办入住（办理选「否」）申请保持 pending，补办待办完成后转 processed，红点随之消除。
 */
class MenuBadgeService
{
    /** @return array<string,int> key => 未完成待办数 */
    public static function counts(User $user): array
    {
        $counts = Todo::query()
            ->where('status', TodoStatus::PENDING)
            ->whereIn('type', [TodoType::REPAIR->value, TodoType::CARD_RETURN->value])
            ->selectRaw('type, COUNT(*) as aggregate')
            ->groupBy('type')
            ->pluck('aggregate', 'type');

        return [
            // 住宿办理：未办理申请数（含待补办手续的申请单）
            'accommodation' => AccommodationRequest::where('status', 'pending')->count(),
            'card' => (int) $counts->get(TodoType::CARD_RETURN->value, 0),
            'repair' => (int) $counts->get(TodoType::REPAIR->value, 0),
            // 请假列表：待审批申请单数，仅主管/管理员挂红点
            'leave' => $user->canSeeFullHistory()
                ? Leave::where('approve_status', ApproveStatus::PENDING)->count()
                : 0,
        ];
    }
}
