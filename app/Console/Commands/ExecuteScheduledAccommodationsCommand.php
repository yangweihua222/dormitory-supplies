<?php

namespace App\Console\Commands;

use App\Enums\AccommodationStatus;
use App\Http\Controllers\Api\AccommodationController;
use App\Models\Accommodation;
use App\Models\AccommodationFlow;
use App\Models\Room;
use App\Models\User;
use App\Services\RoomVacancyService;
use App\Support\WorkloadRecorder;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * 退宿 / 调宿计划任务（每日执行）。
 *
 * 口径（按住宿表日期触发，与预操作单无关）：
 * - 退宿：check_out_at 到期(<=今天)且未办结(checkout_finalized_at 为空)的有效在住记录，
 *   补写 checkout 流水与工作量（复用真办理逻辑，不新建待办），打办结标记；
 *   若该房间因此全员退宿变空，则写 rooms.last_vacated_at，触发房间保洁待办图标。
 * - 计划调宿：planned_transfer_at 到期且未办结的记录，校验目标房间容量后原地换房，
 *   补写 transfer 流水与工作量（不新建待办），打办结标记；原房间若因此变空同样写 last_vacated_at。
 *
 * 幂等：以 *_finalized_at 为唯一标记，事务内二次确认，重复执行不会重复写流水/工作量。
 */
class ExecuteScheduledAccommodationsCommand extends Command
{
    protected $signature = 'qiantai:execute-scheduled-accommodations';

    protected $description = '按住宿表到期日期自动办结退宿/计划调宿，并维护房间待保洁标记';

    private const SYSTEM_OPERATOR = '系统定时任务';

    public function handle(): int
    {
        if (! Schema::hasColumn('accommodations', 'checkout_finalized_at')) {
            $this->warn('计划任务字段尚未迁移，跳过执行。');

            return self::SUCCESS;
        }

        $controller = app(AccommodationController::class);
        $today = Carbon::today()->toDateString();
        $checkoutDone = $this->runCheckouts($controller);
        $transferDone = $this->runTransfers($controller, $today);
        RoomVacancyService::syncAll();

        $this->info("计划任务完成：退宿办结 {$checkoutDone} 条，计划调宿办结 {$transferDone} 条，房间腾空状态已同步。");

        return self::SUCCESS;
    }

    private function runCheckouts(AccommodationController $controller): int
    {
        $ids = Accommodation::query()
            ->where('status', AccommodationStatus::LIVING)
            ->whereNotNull('check_out_at')
            ->whereDate('check_out_at', '<=', Carbon::today())
            ->whereNull('checkout_finalized_at')
            ->pluck('id');

        $done = 0;
        foreach ($ids as $id) {
            DB::transaction(function () use ($id, $controller, &$done) {
                $a = Accommodation::whereKey($id)->lockForUpdate()->first();
                if (! $a || $a->checkout_finalized_at) {
                    return;
                }

                $a->update(['checkout_finalized_at' => now()]);
                $a->refresh();

                $operator = $this->resolveOperator($a);
                $controller->writeFlow($a, 'checkout', $a->check_out_at?->toDateString(), [
                    'room_no' => $a->room?->room_no,
                    'has_checkout_order' => $a->has_checkout_order,
                    'card_returned' => $a->card_returned,
                    'is_belongings_cleared' => $a->is_belongings_cleared,
                    'furniture_state' => $a->furniture_state,
                    'access_action' => $a->access_action,
                    'remark' => $a->remark,
                ], self::SYSTEM_OPERATOR);
                WorkloadRecorder::accommodation($a, 'checkout', $operator);

                RoomVacancyService::markVacatedIfEmpty($a->room_id);
                $done++;
            });
        }

        return $done;
    }

    private function runTransfers(AccommodationController $controller, string $today): int
    {
        $ids = Accommodation::query()
            ->where('status', AccommodationStatus::LIVING)
            ->whereNotNull('planned_transfer_at')
            ->whereDate('planned_transfer_at', '<=', $today)
            ->whereNotNull('planned_room_id')
            ->whereNull('transfer_finalized_at')
            ->pluck('id');

        $done = 0;
        foreach ($ids as $id) {
            DB::transaction(function () use ($id, $controller, &$done) {
                $a = Accommodation::whereKey($id)->lockForUpdate()->first();
                if (! $a || $a->transfer_finalized_at || ! $a->planned_room_id) {
                    return;
                }

                $target = Room::find($a->planned_room_id);
                if (! $target) {
                    Log::warning("计划调宿：目标房间 {$a->planned_room_id} 不存在，跳过记录 {$a->id}");

                    return;
                }

                try {
                    $controller->assertRoomNotFull($target, $a->id);
                } catch (\Throwable $e) {
                    Log::warning("计划调宿：记录 {$a->id} 目标房间 {$target->room_no} 不可入住，跳过：".$e->getMessage());

                    return;
                }

                $fromRoomId = $a->room_id;
                $fromRoomNo = $a->room?->room_no;
                $transferAt = $a->planned_transfer_at?->toDateString() ?: Carbon::today()->toDateString();

                $a->fill($controller->existingColumnsOnly([
                    'room_id' => $target->id,
                    'bed_no' => $a->planned_bed_no,
                    'check_in_at' => $transferAt,
                    'check_out_at' => null,
                    'checkout_finalized_at' => null,
                    'biz_type' => 'transfer',
                    'status' => AccommodationStatus::LIVING,
                    'planned_transfer_at' => null,
                    'planned_room_id' => null,
                    'planned_bed_no' => null,
                    'transfer_finalized_at' => now(),
                    'created_by_name' => $a->created_by_name ?: self::SYSTEM_OPERATOR,
                ]))->save();
                $a->refresh();

                $operator = $this->resolveOperator($a);
                $controller->writeFlow($a, 'transfer', $transferAt, [
                    'from_room_no' => $fromRoomNo,
                    'room_no' => $target->room_no,
                    'bed_no' => $a->bed_no,
                    '_source_flow_id' => Schema::hasColumn('accommodation_flows', 'stage')
                        ? AccommodationFlow::where('accommodation_id', $a->id)
                            ->where('action', 'transfer')->where('stage', 'pre')->latest('id')->value('id')
                        : null,
                ], self::SYSTEM_OPERATOR);
                WorkloadRecorder::accommodation($a, 'transfer', $operator);

                RoomVacancyService::markVacatedIfEmpty($fromRoomId);
                $done++;
            });
        }

        return $done;
    }

    /** 工作量归属：优先登记人，回退内置系统账号；均不存在时返回 null（不阻断主流程） */
    private function resolveOperator(Accommodation $a): ?User
    {
        if ($a->created_by_name) {
            $user = User::where('username', $a->created_by_name)->first();
            if ($user) {
                return $user;
            }
        }

        return User::where('employee_no', User::BUILTIN_EMPLOYEE_NO)->first();
    }
}
