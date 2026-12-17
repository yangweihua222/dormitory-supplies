<?php

namespace App\Console\Commands;

use App\Enums\Identity;
use App\Models\User;
use App\Services\PublicOrderRecordService;
use Illuminate\Console\Command;

/**
 * 每天 06:00 为全部内保人员生成公共秩序巡查记录，不依赖任何人登录。
 */
class GeneratePublicOrderRecordsCommand extends Command
{
    protected $signature = 'qiantai:generate-public-order-records';

    protected $description = '为全部内保人员生成/补齐当日公共秩序巡查记录';

    public function handle(PublicOrderRecordService $service): int
    {
        $users = User::query()
            ->where('identity', Identity::Security->value)
            ->orderBy('id')
            ->get();

        $total = 0;
        foreach ($users as $user) {
            $total += $service->ensureForUser($user);
        }

        $this->info("公共秩序巡查记录生成完成：内保人员 {$users->count()} 人，新建 {$total} 条。");

        return self::SUCCESS;
    }
}
