<?php

namespace App\Models;

use App\Enums\AccommodationBizType;
use App\Enums\AccommodationStatus;
use App\Enums\TodoStatus;
use App\Enums\TodoType;
use App\Models\AccommodationFlow;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Schema;

class Accommodation extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'room_id', 'student_no', 'name', 'passport_no', 'nationality', 'gender', 'biz_type', 'status', 'bed_no',
        'check_in_at', 'check_out_at', 'original_room_no', 'stay_status',
        'agreement_status', 'safety_duty_status', 'furniture_confirm',
        'foreigner_registration', 'mattress', 'bedding', 'access_control',
        'has_checkout_order', 'is_belongings_cleared', 'furniture_state',
        'access_action', 'has_transfer_application',
        'is_procedure_done', 'is_handed_over', 'remark',
        // 住宿 xlsx 档案字段（2026-12-04 迁移）
        'student_category', 'student_status', 'grade', 'leave_year', 'contact',
        'college', 'major', 'schooling', 'class_name', 'bed_standard',
        'funding_source', 'room_type', 'created_by_name',
    ];

    protected $casts = [
        'biz_type' => AccommodationBizType::class,
        'status' => AccommodationStatus::class,
        'bed_no' => 'integer',
        'leave_year' => 'integer',
        'bed_standard' => 'decimal:2',
        'check_in_at' => 'datetime',
        'check_out_at' => 'datetime',
        'has_checkout_order' => 'boolean',
        'is_belongings_cleared' => 'boolean',
        'has_transfer_application' => 'boolean',
        'is_procedure_done' => 'boolean',
        'is_handed_over' => 'boolean',
    ];

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    /**
     * 有效在住：status=living 且退宿时间未到期。
     * 退宿提交后 status 仍 living（待退宿占床位），退宿时间到期(<=今天)才视为搬离、释放床位。
     * 查询时判定，不改底层数据、无需定时任务。
     */
    public function scopeEffectiveLiving($query)
    {
        return $query->where('status', AccommodationStatus::LIVING)
            ->where(function ($q) {
                $q->whereNull('check_out_at')
                    ->orWhere('check_out_at', '>', Carbon::today());
            });
    }

    /**
     * 住宿状态（派生）：返回 [status, label]。
     * ① 退宿到期(<=今天) 或 status=moved_out → 已退宿；② 填了退宿时间未到期 → 待退宿；
     * ③ 手续已完成且有入住时间 → 正常（覆盖手选的「待入住」，待入住本意是手续未办完）；
     * ④ 否则取安排入住时手选的 stay_status；⑤ 旧数据无手选值时按手续/入住时间兜底。
     * 列表(toRow) 与 房间床位窗(beds) 共用此口径。
     */
    public function stayStatusInfo(): array
    {
        $labelMap = [
            'pending_checkin' => '待入住',
            'normal' => '正常',
            'pending_checkout' => '待退宿',
            'moved_out' => '已退宿', // 客观派生（退宿到期/搬出）展示，非手选值
        ];
        $checkOutDue = $this->check_out_at && ! $this->check_out_at->gt(Carbon::today());
        if ($this->status === AccommodationStatus::MOVED_OUT || $checkOutDue) {
            return ['status' => 'moved_out', 'label' => '已退宿'];
        }
        if ($this->check_out_at) {
            return ['status' => 'pending_checkout', 'label' => '待退宿'];
        }
        // 手续已完成 + 有入住时间：即使手选了「待入住」，也应派生为「正常」
        // （「待入住」本意是手续尚未办完；既已办完手续即为正常在住）
        if ($this->is_procedure_done && $this->check_in_at) {
            return ['status' => 'normal', 'label' => '正常'];
        }
        if ($this->stay_status && isset($labelMap[$this->stay_status]) && $this->stay_status !== 'moved_out') {
            return ['status' => $this->stay_status, 'label' => $labelMap[$this->stay_status]];
        }
        if ($this->is_procedure_done && $this->check_in_at) {
            return ['status' => 'normal', 'label' => '正常'];
        }

        return ['status' => 'pending_checkin', 'label' => '待入住'];
    }

    /**
     * 是否办过调宿（派生）：详情/编辑据此展示「调宿信息」分组。
     * 调宿为原地更新后，退宿会把 biz_type 覆盖为 checkout，因此不能只看 biz_type：
     * ① biz_type=transfer；② 调整申请已填（仅调宿写入）；③ 流水表有本条记录的调宿流水。
     * 流水表不存在或查询失败时按前两项兜底（容错口径与 writeFlow 一致）。
     */
    public function getHasTransferHistoryAttribute(): bool
    {
        if ($this->biz_type === AccommodationBizType::TRANSFER) {
            return true;
        }
        if ($this->has_transfer_application !== null) {
            return true;
        }
        try {
            if (! Schema::hasTable('accommodation_flows')) {
                return false;
            }

            return AccommodationFlow::query()
                ->where('accommodation_id', $this->id)
                ->where('action', 'transfer')
                ->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 是否可交接（需求 §5.2.4）
     * - 手续已完成 → 置灰
     * - 交接待办已被值班人员点「完成」→ 置灰
     * - 已交接但待办仍 pending → 可继续交接给后续值班同事（循环往复）
     */
    public function canHandOver(): bool
    {
        if ($this->is_procedure_done) {
            return false;
        }

        return ! Todo::where('type', TodoType::HANDOVER)
            ->where('source_type', self::class)
            ->where('source_id', $this->id)
            ->where('status', TodoStatus::COMPLETED)
            ->exists();
    }

    public function todos()
    {
        return $this->morphMany(Todo::class, 'source');
    }
}
