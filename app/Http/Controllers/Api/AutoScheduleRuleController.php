<?php

namespace App\Http\Controllers\Api;

use App\Enums\Identity;
use App\Enums\ScheduleStatus;
use App\Http\Controllers\Controller;
use App\Models\AutoScheduleRule;
use App\Models\AutoScheduleRuleMember;
use App\Models\AutoScheduleRestDay;
use App\Models\Holiday;
use App\Models\Schedule;
use App\Support\ApiResponse;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AutoScheduleRuleController extends Controller
{
    use ApiResponse;

    public function index(): JsonResponse
    {
        $this->assertAdmin();

        $rows = AutoScheduleRule::with(['longWhiteShift', 'members.user'])
            ->orderByDesc('id')
            ->get()
            ->map(fn (AutoScheduleRule $rule) => $this->toRow($rule))
            ->all();

        return $this->ok($rows);
    }

    public function store(Request $request): JsonResponse
    {
        $this->assertAdmin($request);
        $data = $this->validateRule($request);

        $rule = DB::transaction(function () use ($request, $data) {
            $rule = AutoScheduleRule::create([
                'long_white_shift_id' => $data['long_white_shift_id'],
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'],
                'created_by' => $request->user()->id,
            ]);
            $this->syncMembers($rule, $data['members']);

            return $rule;
        });

        return $this->ok($this->toRow($rule->load(['longWhiteShift', 'members.user'])), '规则已保存');
    }

    public function update(Request $request, AutoScheduleRule $rule): JsonResponse
    {
        $this->assertAdmin($request);
        $data = $this->validateRule($request);

        DB::transaction(function () use ($rule, $data) {
            $rule->update([
                'long_white_shift_id' => $data['long_white_shift_id'],
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'],
            ]);
            $rule->members()->delete();
            $this->syncMembers($rule, $data['members']);
        });

        return $this->ok($this->toRow($rule->fresh(['longWhiteShift', 'members.user'])), '规则已保存');
    }

    public function destroy(AutoScheduleRule $rule): JsonResponse
    {
        $this->assertAdmin();
        DB::transaction(function () use ($rule) {
            $rule->members()->delete();
            $rule->delete();
        });

        return $this->ok(null, '规则已删除，已生成排班保留');
    }

    public function generate(Request $request, AutoScheduleRule $rule): JsonResponse
    {
        $this->assertAdmin($request);
        $data = $request->validate([
            'generate_until' => [
                'required',
                'date',
                'after_or_equal:'.$rule->start_date->format('Y-m-d'),
                'before_or_equal:'.$rule->start_date->copy()->addYears(2)->format('Y-m-d'),
            ],
        ], [], ['generate_until' => '本次生成截止日期']);

        $batchId = (string) Str::uuid();
        DB::transaction(function () use ($rule, $data, $batchId) {
            /** @var AutoScheduleRule $locked */
            $locked = AutoScheduleRule::whereKey($rule->id)->lockForUpdate()->firstOrFail();
            $members = $locked->members()->get();
            if ($members->isEmpty()) {
                return;
            }

            Schedule::where('auto_rule_id', $locked->id)->delete();
            AutoScheduleRestDay::where('rule_id', $locked->id)->delete();

            $start = $locked->start_date->copy()->startOfDay();
            $until = Carbon::parse($data['generate_until'])->startOfDay();
            $holidayDates = $this->holidayDates($start, $until);
            $existing = Schedule::whereBetween('date', [$start, $until->copy()->endOfDay()])
                ->get(['user_id', 'date'])
                ->mapWithKeys(function (Schedule $schedule) {
                    $date = $schedule->date instanceof Carbon
                        ? $schedule->date->format('Y-m-d')
                        : Carbon::parse($schedule->date)->format('Y-m-d');

                    return [$schedule->user_id.'|'.$date => true];
                })->all();

            $memberList = $members->values();
            $memberCount = $memberList->count();
            $cyclePositions = [];
            foreach ($memberList as $member) {
                $cyclePositions[$member->user_id] = 0;
            }

            for ($date = $start->copy(); $date->lte($until); $date->addDay()) {
                $dateStr = $date->format('Y-m-d');
                $isHoliday = isset($holidayDates[$dateStr]);
                $monthIndex = ($date->year - $start->year) * 12 + ($date->month - $start->month);
                $longWhiteUserId = $memberList[$monthIndex % $memberCount]->user_id;
                $inLongWhitePeriod = $date->lte($locked->end_date);

                foreach ($memberList as $member) {
                    $userId = $member->user_id;
                    $cycle = $member->cycle ?: [null];
                    $cycleIndex = $cyclePositions[$userId] % count($cycle);

                    if (! $isHoliday) {
                        $cyclePositions[$userId] = ($cyclePositions[$userId] + 1) % count($cycle);
                    }

                    if ($isHoliday) {
                        continue;
                    }

                    $isRest = false;
                    if ($userId === $longWhiteUserId && $inLongWhitePeriod) {
                        if ($date->isWeekend()) {
                            $isRest = true;
                        }
                        $shiftId = $locked->long_white_shift_id;
                    } else {
                        $shiftId = $cycle[$cycleIndex];
                        $isRest = $shiftId === null || $shiftId === '';
                    }

                    $key = $userId.'|'.$dateStr;
                    if (isset($existing[$key])) {
                        continue;
                    }

                    if ($isRest) {
                        AutoScheduleRestDay::create([
                            'rule_id' => $locked->id,
                            'batch_id' => $batchId,
                            'user_id' => $userId,
                            'date' => $dateStr,
                        ]);
                        $existing[$key] = true;

                        continue;
                    }

                    Schedule::create([
                        'user_id' => $userId,
                        'date' => $dateStr,
                        'shift_id' => $shiftId,
                        'status' => ScheduleStatus::NORMAL,
                        'auto_rule_id' => $locked->id,
                        'auto_batch_id' => $batchId,
                    ]);
                    $existing[$key] = true;
                }
            }
        });

        $rule->update(['last_generated_at' => now()]);

        return $this->ok(null, '排班生成完成');
    }

    private function validateRule(Request $request): array
    {
        return $request->validate([
            'long_white_shift_id' => ['required', 'integer', 'exists:shifts,id'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'members' => ['required', 'array', 'min:1'],
            'members.*.user_id' => ['required', 'integer', 'distinct', 'exists:users,id'],
            'members.*.cycle' => ['required', 'array', 'min:1'],
            'members.*.cycle.*' => ['nullable', 'integer', 'exists:shifts,id'],
        ], [], [
            'long_white_shift_id' => '长白班班次',
            'members.*.cycle' => '循环班周期',
        ]);
    }

    private function syncMembers(AutoScheduleRule $rule, array $members): void
    {
        foreach (array_values($members) as $index => $member) {
            $cycle = array_map(function ($shiftId) {
                return $shiftId === null || $shiftId === '' ? null : (int) $shiftId;
            }, array_values($member['cycle']));

            AutoScheduleRuleMember::create([
                'rule_id' => $rule->id,
                'user_id' => $member['user_id'],
                'sort_no' => $index + 1,
                'cycle' => $cycle,
            ]);
        }
    }

    private function holidayDates(Carbon $start, Carbon $end): array
    {
        $dates = [];
        $ranges = Holiday::where('start_date', '<=', $end->copy()->endOfDay())
            ->where('end_date', '>=', $start)
            ->get(['start_date', 'end_date']);

        foreach ($ranges as $range) {
            for ($date = $range->start_date->copy()->max($start); $date->lte($range->end_date->min($end)); $date->addDay()) {
                $dates[$date->format('Y-m-d')] = true;
            }
        }

        return $dates;
    }

    private function toRow(AutoScheduleRule $rule): array
    {
        return [
            'id' => $rule->id,
            'long_white_shift_id' => $rule->long_white_shift_id,
            'long_white_shift_name' => $rule->longWhiteShift?->name,
            'start_date' => $rule->start_date?->format('Y-m-d'),
            'end_date' => $rule->end_date?->format('Y-m-d'),
            'last_generated_at' => $rule->last_generated_at?->format('Y-m-d H:i'),
            'members' => $rule->members->map(fn ($member) => [
                'user_id' => $member->user_id,
                'username' => $member->user?->username,
                'sort_no' => $member->sort_no,
                'cycle' => $member->cycle ?: [],
            ])->values()->all(),
        ];
    }

    private function assertAdmin(?Request $request = null): void
    {
        $user = $request ? $request->user() : auth()->user();
        if (! $user || $user->identity !== Identity::Admin) {
            abort(403, '仅管理员可管理自动排班规则');
        }
    }
}
