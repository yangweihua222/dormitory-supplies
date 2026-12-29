<?php

namespace App\Http\Controllers\Api;

use App\Enums\Identity;
use App\Http\Controllers\Controller;
use App\Models\Holiday;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HolidayController extends Controller
{
    use ApiResponse;

    /** GET /api/holidays —— 寒暑假列表（值班日历所有人可查看） */
    public function index(): JsonResponse
    {
        $rows = Holiday::orderBy('start_date')->orderBy('id')->get()
            ->map(fn (Holiday $h) => $this->toRow($h))->all();

        return $this->ok($rows);
    }

    /** POST /api/holidays —— 添加假期（工作人员只读） */
    public function store(Request $request): JsonResponse
    {
        if ($this->isReadOnly($request)) {
            return $this->fail(1002, '假期由管理员统一维护，如需调整请联系管理员');
        }

        $data = $this->validateData($request);
        $holiday = Holiday::create([
            'name' => $data['name'],
            'start_date' => $data['start_date'],
            'end_date' => $data['end_date'],
            'created_by' => $request->user()->id,
        ]);

        return $this->ok($this->toRow($holiday), '已添加');
    }

    /** PUT /api/holidays/{holiday} —— 编辑假期 */
    public function update(Request $request, Holiday $holiday): JsonResponse
    {
        if ($this->isReadOnly($request)) {
            return $this->fail(1002, '假期由管理员统一维护，如需调整请联系管理员');
        }

        $data = $this->validateData($request);
        $holiday->fill([
            'name' => $data['name'],
            'start_date' => $data['start_date'],
            'end_date' => $data['end_date'],
        ])->save();

        return $this->ok($this->toRow($holiday->refresh()), '已保存');
    }

    /** DELETE /api/holidays/{holiday} —— 删除假期 */
    public function destroy(Request $request, Holiday $holiday): JsonResponse
    {
        if ($this->isReadOnly($request)) {
            return $this->fail(1002, '假期由管理员统一维护，如需调整请联系管理员');
        }

        $holiday->delete();

        return $this->ok(null, '已删除');
    }

    private function isReadOnly(Request $request): bool
    {
        return $request->user()->identity === Identity::Staff;
    }

    private function validateData(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ], [
            'name.required' => '请输入假期名称',
            'name.max' => '假期名称最多 100 个字符',
            'start_date.required' => '请选择开始日期',
            'start_date.date_format' => '开始日期格式错误',
            'end_date.required' => '请选择结束日期',
            'end_date.date_format' => '结束日期格式错误',
            'end_date.after_or_equal' => '结束日期不能早于开始日期',
        ]);
    }

    private function toRow(Holiday $holiday): array
    {
        return [
            'id' => $holiday->id,
            'name' => $holiday->name,
            'start_date' => $holiday->start_date?->format('Y-m-d'),
            'end_date' => $holiday->end_date?->format('Y-m-d'),
            'created_at' => $holiday->created_at?->format('Y-m-d H:i'),
        ];
    }
}
