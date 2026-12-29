<?php

namespace App\Services;

use App\Enums\EnvCleaningStatus;
use App\Models\Room;
use App\Models\RoomCleaning;
use Carbon\CarbonInterface;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * 房间「全员退宿腾空 → 待保洁」状态同步与判定。
 *
 * 口径：
 * - last_vacated_at 只在「退宿/调宿办结后房间有效在住变为 0」时写入 now()，
 *   历史数据与一直空着的房间都不会写入（迁移不回填），因此不出待保洁图标。
 * - 房间重新有人入住时清空 last_vacated_at（撤销待保洁）。
 * - 需要保洁 = 空房 && last_vacated_at 非空 && 之后没有保洁完成记录。
 */
class RoomVacancyService
{
    /** 退宿/调宿办结后调用：若房间已无有效在住，记录本次全员退宿腾空时刻 */
    public static function markVacatedIfEmpty(?int $roomId): void
    {
        if (! $roomId || ! Schema::hasColumn('rooms', 'last_vacated_at')) {
            return;
        }
        $room = Room::find($roomId);
        if ($room && $room->livingCount() === 0) {
            $room->update(['last_vacated_at' => now()]);
        }
    }

    /** 清空腾空标记 */
    public static function clearIfOccupied(?int $roomId): void
    {
        if (! $roomId || ! Schema::hasColumn('rooms', 'last_vacated_at')) {
            return;
        }
        $room = Room::find($roomId);
        if ($room && $room->last_vacated_at && $room->livingCount() > 0) {
            $room->update(['last_vacated_at' => null]);
        }
    }

    /**
     * 每日全量同步房间腾空标记（定时任务调用）。
     * - 有有效在住 → 清空 last_vacated_at（重新入住撤销待保洁）
     * - 空房且存在新口径退宿办结记录 → 写 last_vacated_at
     * 用于覆盖「人工登记未来退宿时间，到期日自动释放床位」这类没有定时任务办结动作的场景。
     */
    public static function syncAll(): void
    {
        if (! Schema::hasColumn('rooms', 'last_vacated_at') || ! Schema::hasColumn('accommodations', 'checkout_finalized_at')) {
            return;
        }
        $vacatedRooms = \App\Models\Accommodation::whereNotNull('checkout_finalized_at')
            ->whereNotNull('room_id')
            ->distinct()
            ->pluck('room_id')
            ->all();
        foreach ($vacatedRooms as $roomId) {
            self::markVacatedIfEmpty($roomId);
        }
        // 重新入住的房间清空标记
        foreach (Room::whereNotNull('last_vacated_at')->pluck('id') as $roomId) {
            self::clearIfOccupied($roomId);
        }
    }

    /** 房间是否需要保洁（供房间保洁网图判定） */
    public static function needsCleaning(Room $room, ?CarbonInterface $lastCleanedAt = null, ?int $occupied = null): bool
    {
        $occupied ??= $room->livingCount();
        if (! $room->last_vacated_at || $occupied > 0) {
            return false;
        }
        if ($lastCleanedAt === null && func_num_args() < 2) {
            $ts = RoomCleaning::where('room_id', $room->id)
                ->where('status', EnvCleaningStatus::DONE->value)
                ->max('cleaned_at');
            $lastCleanedAt = $ts ? Carbon::parse($ts) : null;
        }

        return ! $lastCleanedAt || $lastCleanedAt->lt($room->last_vacated_at);
    }

    /** 批量取每个房间最近一次保洁完成时间（一次查询，供网图避免 N+1） */
    public static function lastCleanedAtByRoom(): array
    {
        if (! Schema::hasColumn('room_cleanings', 'room_id')) {
            return [];
        }

        return RoomCleaning::where('status', EnvCleaningStatus::DONE->value)
            ->whereNotNull('room_id')
            ->selectRaw('room_id, MAX(cleaned_at) AS last_cleaned_at')
            ->groupBy('room_id')
            ->pluck('last_cleaned_at', 'room_id')
            ->all();
    }
}
