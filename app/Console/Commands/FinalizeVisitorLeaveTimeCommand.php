<?php

namespace App\Console\Commands;

use App\Models\VisitorRecord;
use Illuminate\Console\Command;

/**
 * 每天 22:00 兜底：当天及之前仍处于「未完成」且未填离开时间的来访记录，
 * 把离开时间置为 22:00 并锁定（leave_time_locked=1），状态仍保持未完成。
 * 锁定后即使再改「已完成」，离开时间也不会被完成时刻覆盖。
 */
class FinalizeVisitorLeaveTimeCommand extends Command
{
    protected $signature = 'qiantai:finalize-visitor-leave-time';

    protected $description = '过 22:00 仍未完成的来访记录，离开时间兜底为 22:00 并锁定';

    public function handle(): int
    {
        $count = VisitorRecord::query()
            ->where('status', VisitorRecord::STATUS_PENDING)
            ->whereDate('visit_date', '<=', now()->toDateString())
            ->where('leave_time_locked', false)
            ->where(function ($q) {
                $q->whereNull('leave_time')->orWhere('leave_time', '');
            })
            ->update([
                'leave_time' => '22:00',
                'leave_time_locked' => true,
            ]);

        $this->info("人员来访离开时间兜底完成：处理 {$count} 条。");

        return self::SUCCESS;
    }
}
