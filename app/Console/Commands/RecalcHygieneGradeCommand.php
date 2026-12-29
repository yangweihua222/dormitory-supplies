<?php

namespace App\Console\Commands;

use App\Models\SafetyCheck;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 按当前口径重算历史「房间卫生」综合等级（hygiene_grade）。
 * 卫生评分从「木桶取最低档」调整为「分值求平均后四舍五入」后，
 * 已保存记录的 hygiene_grade 仍是旧值，执行本命令刷新即可，幂等可重复运行。
 */
class RecalcHygieneGradeCommand extends Command
{
    protected $signature = 'safety:recalc-hygiene-grade {--dry-run : 只预览不写入}';

    protected $description = '按当前口径重算历史房间卫生综合等级';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $scanned = 0;
        $changed = 0;

        SafetyCheck::whereNotNull('hygiene_items')->chunkById(200, function ($rows) use ($dryRun, &$scanned, &$changed) {
            foreach ($rows as $row) {
                $scanned++;
                $newGrade = SafetyCheck::computeHygieneGrade($row->hygiene_items);
                if ($newGrade !== $row->hygiene_grade) {
                    $changed++;
                    $this->line("id={$row->id}: {$row->hygiene_grade} -> {$newGrade}");
                    if (! $dryRun) {
                        DB::table('safety_checks')->where('id', $row->id)->update(['hygiene_grade' => $newGrade]);
                    }
                }
            }
        });

        $this->info(sprintf('扫描 %d 条，需更新 %d 条%s。', $scanned, $changed, $dryRun ? '（预览，未写入）' : '，已更新'));

        return self::SUCCESS;
    }
}
