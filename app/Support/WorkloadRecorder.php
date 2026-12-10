<?php

namespace App\Support;

use App\Models\Accommodation;
use App\Models\AccommodationEvent;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

class WorkloadRecorder
{
    /** 旧库尚未执行 SQL 时不阻断主业务；新库在调用方事务内写入。 */
    public static function accommodation(Accommodation $accommodation, string $action, ?User $operator): void
    {
        if (! $operator || ! Schema::hasTable('accommodation_events')) {
            return;
        }

        AccommodationEvent::create([
            'accommodation_id' => $accommodation->id,
            'action' => $action,
            'operator_id' => $operator->id,
            'student_no' => $accommodation->student_no,
            'student_name' => $accommodation->name,
            'room_no' => $accommodation->room?->room_no,
            'detail' => null,
            'occurred_at' => now(),
        ]);
    }

    public static function repairCompleted(int $repairId, ?int $operatorId, bool $onlyIfNotDone = true): void
    {
        if (! Schema::hasColumn('repairs', 'completed_at')) {
            return;
        }

        $query = \App\Models\Repair::whereKey($repairId);
        if ($onlyIfNotDone) {
            $query->where('repair_status', '!=', \App\Enums\RepairStatus::DONE);
        }
        $query->update([
            'repair_status' => \App\Enums\RepairStatus::DONE,
            'completed_at' => now(),
            'completed_by' => $operatorId,
        ]);
    }
}
