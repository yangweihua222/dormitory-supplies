<?php

namespace App\Services;

use App\Models\PublicOrderRecord;
use App\Models\User;
use Carbon\Carbon;

/**
 * 公共秩序巡查记录生成：由每日 6:00 定时任务调用，与用户登录/页面访问无关。
 */
class PublicOrderRecordService
{
    /** 单次最多回填天数，避免调度中断过久后一次性写入过多数据 */
    private const MAX_BACKFILL_DAYS = 30;

    /**
     * 为一名内保补齐到今天：首次只建今天，之后从最后记录次日补起。
     * 全部以未勾选状态生成，绝不代替内保人员打勾。
     *
     * @return int 本次新建条数
     */
    public function ensureForUser(User $user, ?Carbon $today = null): int
    {
        $today ??= Carbon::today();
        $lastDate = PublicOrderRecord::where('user_id', $user->id)->max('record_date');

        if ($lastDate === null) {
            return $this->createFor($user, $today->copy()) ? 1 : 0;
        }

        $cursor = Carbon::parse($lastDate)->addDay();
        $created = 0;
        while ($cursor->lte($today) && $created < self::MAX_BACKFILL_DAYS) {
            $created += $this->createFor($user, $cursor->copy()) ? 1 : 0;
            $cursor->addDay();
        }

        return $created;
    }

    private function createFor(User $user, Carbon $date): bool
    {
        return PublicOrderRecord::firstOrCreate(
            ['user_id' => $user->id, 'record_date' => $date->toDateString()],
            [
                'morning' => false,
                'noon' => false,
                'evening' => false,
                'created_by' => $user->id,
            ]
        )->wasRecentlyCreated;
    }
}
