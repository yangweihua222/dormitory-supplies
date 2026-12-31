<?php

use App\Enums\Identity;
use App\Http\Controllers\Api\AccommodationController;
use App\Http\Controllers\Api\AccommodationFlowController;
use App\Http\Controllers\Api\AccommodationRequestController;
use App\Http\Controllers\Api\AssessmentAppealController;
use App\Http\Controllers\Api\AssessmentController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\AssetController;
use App\Http\Controllers\Api\AutoScheduleRuleController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\FireTrainingController;
use App\Http\Controllers\Api\FireVolunteerController;
use App\Http\Controllers\Api\HolidayController;
use App\Http\Controllers\Api\LeaveBalanceController;
use App\Http\Controllers\Api\LeaveController;
use App\Http\Controllers\Api\EnvCleaningController;
use App\Http\Controllers\Api\RoomCleaningController;
use App\Http\Controllers\Api\RepairFollowController;
use App\Http\Controllers\Api\LostFoundController;
use App\Http\Controllers\Api\MemoController;
use App\Http\Controllers\Api\MenuController;
use App\Http\Controllers\Api\NoticeController;
use App\Http\Controllers\Api\PeerReviewController;
use App\Http\Controllers\Api\PersonalCenterController;
use App\Http\Controllers\Api\PublicOrderController;
use App\Http\Controllers\Api\RepairController;
use App\Http\Controllers\Api\RoomCardController;
use App\Http\Controllers\Api\RoomController;
use App\Http\Controllers\Api\SafetyCheckController;
use App\Http\Controllers\Api\ScrapApplicationController;
use App\Http\Controllers\Api\ScheduleController;
use App\Http\Controllers\Api\ShiftController;
use App\Http\Controllers\Api\SummaryController;
use App\Http\Controllers\Api\TodoController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\WorkController;
use App\Http\Controllers\Api\VisitorRecordController;
use App\Http\Controllers\Api\WorkRecordController;
use Illuminate\Support\Facades\Route;

// 认证（技术方案 §4.1）
Route::post('/login', [AuthController::class, 'login']);
Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth');

Route::middleware('auth')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/me/password', [AuthController::class, 'changePassword']);

    // 字典：前端下拉选项与后端同源（技术方案 §4.5）
    Route::get('/dicts', fn () => response()->json([
        'code' => 0,
        'message' => 'ok',
        'data' => ['identity' => Identity::options()],
    ]));

    // 工作台（全员可见）
    Route::get('/dashboard', [DashboardController::class, 'index']);
    Route::get('/me/center', [PersonalCenterController::class, 'index']);
    Route::get('/me/duty-calendar', [PersonalCenterController::class, 'dutyCalendar']);
    Route::post('/me/activity-read', [PersonalCenterController::class, 'markActivityRead']);

    // 考勤签到（工作台入口，全员可用）
    Route::post('/attendance/sign-in', [AttendanceController::class, 'signIn']);
    Route::post('/attendance/sign-out', [AttendanceController::class, 'signOut']);
    Route::get('/attendance/today', [AttendanceController::class, 'today']);

    // 考勤统计（需勾选「考勤统计」菜单权限）
    Route::get('/attendance', [AttendanceController::class, 'index'])->middleware('menu:attendance');
    Route::get('/attendance/stats', [AttendanceController::class, 'stats'])->middleware('menu:attendance');
    Route::get('/attendance/export', [AttendanceController::class, 'export'])->middleware('menu:attendance');

    // 补卡申请（提交：登录即可；审批：管理员）
    Route::post('/attendance/makeup', [AttendanceController::class, 'makeupStore']);
    Route::post('/attendance/makeup/{makeup}/decide', [AttendanceController::class, 'makeupDecide']);

    // 班次字典（排班管理下拉依赖，登录即可访问）
    Route::get('/shifts/options', [ShiftController::class, 'options']);

    // 班次管理（需勾选「班次管理」菜单权限）
    Route::apiResource('shifts', ShiftController::class)
        ->except(['show'])
        ->middleware('menu:shift');

    // 排班管理（需勾选「排班管理」菜单权限）
    Route::get('/schedules', [ScheduleController::class, 'index'])->middleware('menu:schedule');
    Route::get('/schedules/export', [ScheduleController::class, 'export'])->middleware('menu:schedule');
    Route::post('/schedules', [ScheduleController::class, 'store'])->middleware('menu:schedule');
    Route::put('/schedules/{schedule}', [ScheduleController::class, 'update'])->middleware('menu:schedule');
    Route::delete('/schedules/{schedule}', [ScheduleController::class, 'destroy'])->middleware('menu:schedule');
    Route::post('/schedules/batch', [ScheduleController::class, 'batch'])->middleware('menu:schedule');
    Route::get('/schedules/template', [ScheduleController::class, 'template'])->middleware('menu:schedule');
    Route::post('/schedules/import', [ScheduleController::class, 'import'])->middleware('menu:schedule');
    // 日历数据并入排班管理页，统一用「排班管理」权限
    Route::get('/schedules/calendar', [ScheduleController::class, 'calendar'])->middleware('menu:schedule');

    // 寒暑假假期（列表值班日历所有人可查看；增删改工作人员只读，由控制器拦截）
    Route::get('/holidays', [HolidayController::class, 'index'])->middleware('menu:schedule');
    Route::post('/holidays', [HolidayController::class, 'store'])->middleware('menu:schedule');
    Route::put('/holidays/{holiday}', [HolidayController::class, 'update'])->middleware('menu:schedule');
    Route::delete('/holidays/{holiday}', [HolidayController::class, 'destroy'])->middleware('menu:schedule');

    // 自动排班规则（仅管理员可管理；生成结果写入 schedules）
    Route::get('/auto-schedule-rules', [AutoScheduleRuleController::class, 'index'])->middleware('menu:schedule');
    Route::post('/auto-schedule-rules', [AutoScheduleRuleController::class, 'store'])->middleware('menu:schedule');
    Route::put('/auto-schedule-rules/{rule}', [AutoScheduleRuleController::class, 'update'])->middleware('menu:schedule');
    Route::delete('/auto-schedule-rules/{rule}', [AutoScheduleRuleController::class, 'destroy'])->middleware('menu:schedule');
    Route::post('/auto-schedule-rules/{rule}/generate', [AutoScheduleRuleController::class, 'generate'])->middleware('menu:schedule');

    // 值班管理：人员来访 / 工作日志（独立于已下线的值班日志）
    Route::get('/visitor-records', [VisitorRecordController::class, 'index'])->middleware('menu:visitor');
    Route::get('/visitor-records/export', [VisitorRecordController::class, 'export'])->middleware('menu:visitor');
    Route::post('/visitor-records/ocr', [VisitorRecordController::class, 'ocr'])->middleware('menu:visitor');
    Route::post('/visitor-records/upload', [VisitorRecordController::class, 'upload'])->middleware('menu:visitor');
    Route::get('/visitor-records/image', [VisitorRecordController::class, 'image'])->middleware('menu:visitor');
    Route::post('/visitor-records', [VisitorRecordController::class, 'store'])->middleware('menu:visitor');
    Route::put('/visitor-records/{visitorRecord}', [VisitorRecordController::class, 'update'])->middleware('menu:visitor');
    Route::delete('/visitor-records/{visitorRecord}', [VisitorRecordController::class, 'destroy'])->middleware('menu:visitor');
    Route::get('/work-records', [WorkRecordController::class, 'index'])->middleware('menu:work-record');
    Route::get('/work-records/options', [WorkRecordController::class, 'options'])->middleware('menu:work-record');
    Route::get('/work-records/export', [WorkRecordController::class, 'export'])->middleware('menu:work-record');
    Route::post('/work-records', [WorkRecordController::class, 'store'])->middleware('menu:work-record');
    Route::put('/work-records/{workRecord}', [WorkRecordController::class, 'update'])->middleware('menu:work-record');
    Route::post('/work-records/{workRecord}/read', [WorkRecordController::class, 'markRead'])->middleware('menu:work-record');
    Route::delete('/work-records/{workRecord}', [WorkRecordController::class, 'destroy'])->middleware('menu:work-record');
    Route::post('/work-records/upload', [WorkRecordController::class, 'upload'])->middleware('menu:work-record');
    Route::get('/work-records/image', [WorkRecordController::class, 'image'])->middleware('menu:work-record');

    // 请假列表（需勾选「请假列表」菜单权限；需求 §4.1）
    Route::get('/leaves', [LeaveController::class, 'index'])->middleware('menu:leave');
    Route::get('/leaves/export', [LeaveController::class, 'export'])->middleware('menu:leave');
    Route::get('/leaves/options', [LeaveController::class, 'options']); // 字典：登录即可
    Route::get('/leaves/annual-remain', [LeaveController::class, 'annualRemain'])->middleware('menu:leave');
    Route::post('/leaves', [LeaveController::class, 'store'])->middleware('menu:leave');
    Route::put('/leaves/{leave}', [LeaveController::class, 'update'])->middleware('menu:leave');
    Route::delete('/leaves/{leave}', [LeaveController::class, 'destroy'])->middleware('menu:leave');
    Route::post('/leaves/{leave}/approve', [LeaveController::class, 'approve'])->middleware('menu:leave');
    Route::post('/leaves/{leave}/reject', [LeaveController::class, 'reject'])->middleware('menu:leave');
    Route::post('/leaves/upload', [LeaveController::class, 'upload'])->middleware('menu:leave');
    Route::get('/leaves/image', [LeaveController::class, 'image'])->middleware('menu:leave');

    // 假勤管理（需勾选「假勤管理」菜单权限；需求 §4.2）
    Route::get('/leave-balances', [LeaveBalanceController::class, 'index'])->middleware('menu:leavebalance');
    Route::get('/leave-balances/options', [LeaveBalanceController::class, 'options']); // 字典：登录即可
    Route::post('/leave-balances', [LeaveBalanceController::class, 'store'])->middleware('menu:leavebalance');
    Route::put('/leave-balances/{balance}', [LeaveBalanceController::class, 'update'])->middleware('menu:leavebalance');
    Route::delete('/leave-balances/{balance}', [LeaveBalanceController::class, 'destroy'])->middleware('menu:leavebalance');

    // 房源管理（需勾选「房源管理」菜单权限；需求 §5.1）
    Route::get('/rooms', [RoomController::class, 'index'])->middleware('menu:room');
    // 房间字典：住宿管理 / 房卡管理的下拉依赖，登录即可访问
    Route::get('/rooms/all', [RoomController::class, 'all']);
    Route::get('/rooms/options', [RoomController::class, 'options']);
    // 房源网格：楼层分组卡片 + 房间床位窗（需勾选「房源管理」权限）
    Route::get('/rooms/grid', [RoomController::class, 'grid'])->middleware('menu:room');
    Route::get('/rooms/template', [RoomController::class, 'template'])->middleware('menu:room');
    Route::get('/rooms/export', [RoomController::class, 'export'])->middleware('menu:room');
    Route::post('/rooms/import', [RoomController::class, 'import'])->middleware('menu:room');
    // 房间床位：住宿办理/房卡管理的弹窗依赖，登录即可访问（与 rooms/all、rooms/options 一致）
    Route::get('/rooms/{room}/beds', [RoomController::class, 'beds']);
    Route::post('/rooms', [RoomController::class, 'store'])->middleware('menu:room');
    Route::put('/rooms/{room}', [RoomController::class, 'update'])->middleware('menu:room');
    Route::delete('/rooms/{room}', [RoomController::class, 'destroy'])->middleware('menu:room');
    // 住宿历史（房源管理入口，只读；覆盖预安排与正式办理六个环节）
    Route::get('/accommodation-flows', [AccommodationFlowController::class, 'index'])->middleware('menu:room');
    Route::get('/accommodation-flows/export', [AccommodationFlowController::class, 'export'])->middleware('menu:room');
    // 旧接口保留兼容，仅返回正式办理调宿
    Route::get('/accommodation-flows/transfers', [AccommodationFlowController::class, 'transfers'])->middleware('menu:room');
    Route::get('/accommodation-flows/transfers/export', [AccommodationFlowController::class, 'transfersExport'])->middleware('menu:room');

    // 住宿管理（需勾选「住宿管理」菜单权限；需求 §5.2）
    Route::get('/accommodations', [AccommodationController::class, 'index'])->middleware('menu:accommodation');
    Route::get('/accommodations/people', [AccommodationController::class, 'people'])->middleware('menu:accommodation');
    Route::get('/accommodations/export', [AccommodationController::class, 'export'])->middleware('menu:accommodation');
    Route::get('/accommodations/template', [AccommodationController::class, 'importTemplate'])->middleware('menu:accommodation');
    Route::post('/accommodations/import', [AccommodationController::class, 'import'])->middleware('menu:accommodation');
    Route::get('/accommodations/rooms/{room}/detail', [AccommodationController::class, 'detail'])->middleware('menu:accommodation');
    Route::get('/accommodations/rooms/{room}/history', [AccommodationController::class, 'history'])->middleware('menu:accommodation');
    Route::post('/accommodations', [AccommodationController::class, 'store'])->middleware('menu:accommodation');
    Route::get('/accommodations/{accommodation}', [AccommodationController::class, 'show'])->middleware('menu:accommodation');
    Route::put('/accommodations/{accommodation}', [AccommodationController::class, 'update'])->middleware('menu:accommodation');
    Route::delete('/accommodations/{accommodation}', [AccommodationController::class, 'destroy'])->middleware('menu:accommodation');
    Route::post('/accommodations/{accommodation}/transfer', [AccommodationController::class, 'transfer'])->middleware('menu:accommodation');
    Route::post('/accommodations/{accommodation}/checkout', [AccommodationController::class, 'checkout'])->middleware('menu:accommodation');

    // 住宿两段式预操作单（房源管理创建、住宿办理执行；两页共用，登录即可访问）
    Route::get('/accommodation-requests', [AccommodationRequestController::class, 'index']);
    Route::get('/accommodation-requests/export', [AccommodationRequestController::class, 'export']);
    Route::get('/accommodation-requests/template', [AccommodationRequestController::class, 'importTemplate']);
    Route::post('/accommodation-requests/import', [AccommodationRequestController::class, 'import']);
    Route::get('/accommodation-requests/checkout-template', [AccommodationRequestController::class, 'checkoutTemplate']);
    Route::post('/accommodation-requests/import-checkout/preview', [AccommodationRequestController::class, 'previewCheckout']);
    Route::post('/accommodation-requests/import-checkout', [AccommodationRequestController::class, 'importCheckout']);
    Route::get('/accommodation-requests/search', [AccommodationRequestController::class, 'search']);
    Route::post('/accommodation-requests', [AccommodationRequestController::class, 'store']);
    Route::post('/accommodation-requests/{accommodation_request}/process', [AccommodationRequestController::class, 'process']);

    // 房卡管理（需勾选「房卡管理」菜单权限；需求 §5.3）
    Route::get('/room-cards', [RoomCardController::class, 'index'])->middleware('menu:card');
    // 按学号查在住人（房卡登记自动带出），须放在 {roomCard} 通配之前
    Route::get('/room-cards/lookup-student', [RoomCardController::class, 'lookupStudent'])->middleware('menu:card');
    // 学号模糊联想（输入即下拉候选，选中带出），须放在 {roomCard} 通配之前
    Route::get('/room-cards/lookup-students', [RoomCardController::class, 'lookupStudents'])->middleware('menu:card');
    Route::post('/room-cards', [RoomCardController::class, 'store'])->middleware('menu:card');
    Route::put('/room-cards/{roomCard}', [RoomCardController::class, 'update'])->middleware('menu:card');
    Route::delete('/room-cards/{roomCard}', [RoomCardController::class, 'destroy'])->middleware('menu:card');

    // 设施报修（需勾选「设施报修」菜单权限；需求 §6）
    Route::get('/repairs', [RepairController::class, 'index'])->middleware('menu:repair,follow-work');
    Route::get('/repairs/options', [RepairController::class, 'options']); // 字典：登录即可
    Route::get('/repairs/export', [RepairController::class, 'export'])->middleware('menu:repair,follow-work');
    Route::get('/repairs/export-rows', [RepairController::class, 'exportRows'])->middleware('menu:repair,follow-work'); // PDF 表单导出：7 列结构化数据
    Route::post('/repairs', [RepairController::class, 'store'])->middleware('menu:repair,follow-work');
    Route::put('/repairs/{repair}', [RepairController::class, 'update'])->middleware('menu:repair,follow-work');
    Route::delete('/repairs/{repair}', [RepairController::class, 'destroy'])->middleware('menu:repair,follow-work');

    // 失物招领（需勾选「失物招领」菜单权限；拾获/挂失登记，图片复用 Attachment）
    Route::get('/lost-founds', [LostFoundController::class, 'index'])->middleware('menu:lost-found');
    Route::get('/lost-founds/options', [LostFoundController::class, 'options']);
    Route::get('/lost-founds/export', [LostFoundController::class, 'export'])->middleware('menu:lost-found');
    Route::post('/lost-founds/upload', [LostFoundController::class, 'upload'])->middleware('menu:lost-found');
    Route::get('/lost-founds/image', [LostFoundController::class, 'image'])->middleware('menu:lost-found');
    Route::post('/lost-founds', [LostFoundController::class, 'store'])->middleware('menu:lost-found');
    Route::put('/lost-founds/{lostFound}', [LostFoundController::class, 'update'])->middleware('menu:lost-found');
    Route::delete('/lost-founds/{lostFound}', [LostFoundController::class, 'destroy'])->middleware('menu:lost-found');

    // 环境卫生（需勾选「环境卫生」菜单权限；消杀/窗帘/油烟机，一张表用类型区分）
    Route::get('/env-cleanings', [EnvCleaningController::class, 'index'])->middleware('menu:environment');
    Route::get('/env-cleanings/options', [EnvCleaningController::class, 'options']);
    Route::get('/env-cleanings/export', [EnvCleaningController::class, 'export'])->middleware('menu:environment');
    Route::post('/env-cleanings', [EnvCleaningController::class, 'store'])->middleware('menu:environment');
    Route::put('/env-cleanings/{envCleaning}', [EnvCleaningController::class, 'update'])->middleware('menu:environment');
    Route::delete('/env-cleanings/{envCleaning}', [EnvCleaningController::class, 'destroy'])->middleware('menu:environment');

    // 房间保洁（需勾选「房间保洁」菜单权限；网图拍照完成即保洁做完）
    Route::get('/room-cleanings', [RoomCleaningController::class, 'index'])->middleware('menu:room-cleaning');
    Route::get('/room-cleanings/options', [RoomCleaningController::class, 'options']);
    Route::get('/room-cleanings/export', [RoomCleaningController::class, 'export'])->middleware('menu:room-cleaning');
    Route::get('/room-cleanings/grid', [RoomCleaningController::class, 'grid'])->middleware('menu:room-cleaning');
    Route::post('/room-cleanings/photo', [RoomCleaningController::class, 'photo'])->middleware('menu:room-cleaning');
    Route::post('/room-cleanings/upload', [RoomCleaningController::class, 'upload'])->middleware('menu:room-cleaning');
    Route::get('/room-cleanings/image', [RoomCleaningController::class, 'image'])->middleware('menu:room-cleaning');
    Route::post('/room-cleanings', [RoomCleaningController::class, 'store'])->middleware('menu:room-cleaning');
    Route::get('/room-cleanings/{roomCleaning}/photos', [RoomCleaningController::class, 'photos'])->middleware('menu:room-cleaning');
    Route::put('/room-cleanings/{roomCleaning}', [RoomCleaningController::class, 'update'])->middleware('menu:room-cleaning');
    Route::delete('/room-cleanings/{roomCleaning}', [RoomCleaningController::class, 'destroy'])->middleware('menu:room-cleaning');

    // 维修跟修（需勾选「维修跟修」菜单权限；旗杆维护/设施改造，检修时间自动取系统时间）
    Route::get('/repair-follows', [RepairFollowController::class, 'index'])->middleware('menu:repair-follow,facility-maintenance');
    Route::get('/repair-follows/options', [RepairFollowController::class, 'options']);
    Route::get('/repair-follows/export', [RepairFollowController::class, 'export'])->middleware('menu:repair-follow,facility-maintenance');
    Route::post('/repair-follows', [RepairFollowController::class, 'store'])->middleware('menu:repair-follow,facility-maintenance');
    Route::put('/repair-follows/{repairFollow}', [RepairFollowController::class, 'update'])->middleware('menu:repair-follow,facility-maintenance');
    Route::delete('/repair-follows/{repairFollow}', [RepairFollowController::class, 'destroy'])->middleware('menu:repair-follow,facility-maintenance');

    // 物资管理 · 资产台账（需勾选「物资管理」菜单权限；一张 assets 表用 status 区分库存/在用/报废）
    Route::get('/assets', [AssetController::class, 'index'])->middleware('menu:material');
    Route::get('/assets/summary', [AssetController::class, 'summary'])->middleware('menu:material');
    Route::get('/assets/options', [AssetController::class, 'options']);
    Route::get('/assets/export', [AssetController::class, 'export'])->middleware('menu:material');
    Route::get('/assets/template', [AssetController::class, 'template'])->middleware('menu:material');
    Route::post('/assets/import', [AssetController::class, 'import'])->middleware('menu:material');
    Route::post('/assets', [AssetController::class, 'store'])->middleware('menu:material');
    Route::put('/assets/{asset}', [AssetController::class, 'update'])->middleware('menu:material');
    Route::post('/assets/{asset}/use', [AssetController::class, 'use'])->middleware('menu:material');
    Route::post('/assets/{asset}/return', [AssetController::class, 'returnToStock'])->middleware('menu:material');
    Route::delete('/assets/{asset}', [AssetController::class, 'destroy'])->middleware('menu:material');

    // 物资管理 · 报废审批单（单据，提交时联动资产报废）
    Route::get('/scrap-applications', [ScrapApplicationController::class, 'index'])->middleware('menu:material');
    Route::get('/scrap-applications/options', [ScrapApplicationController::class, 'options']);
    Route::get('/scrap-applications/export', [ScrapApplicationController::class, 'export'])->middleware('menu:material');
    Route::post('/scrap-applications', [ScrapApplicationController::class, 'store'])->middleware('menu:material');
    Route::get('/scrap-applications/{scrapApplication}', [ScrapApplicationController::class, 'show'])->middleware('menu:material');
    Route::put('/scrap-applications/{scrapApplication}', [ScrapApplicationController::class, 'update'])->middleware('menu:material');
    Route::delete('/scrap-applications/{scrapApplication}', [ScrapApplicationController::class, 'destroy'])->middleware('menu:material');

    // 安全管理 · 检查列表（需求 §7.1，含前 7 个子类；原型无导入/模板，P3 提供导出）
    Route::get('/safety-checks', [SafetyCheckController::class, 'index'])->middleware('menu:safety');
    Route::get('/safety-checks/export', [SafetyCheckController::class, 'export'])->middleware('menu:safety');
    Route::get('/safety-checks/options', [SafetyCheckController::class, 'options']);
    Route::post('/safety-checks', [SafetyCheckController::class, 'store'])->middleware('menu:safety');
    Route::put('/safety-checks/{safetyCheck}', [SafetyCheckController::class, 'update'])->middleware('menu:safety');
    Route::delete('/safety-checks/{safetyCheck}', [SafetyCheckController::class, 'destroy'])->middleware('menu:safety');
    Route::post('/safety-checks/upload', [SafetyCheckController::class, 'upload'])->middleware('menu:safety');
    // 现场图片：入室安全检查 / 检查问题清单及整改 两处共用，任一菜单权限即可读取
    Route::get('/safety-checks/image', [SafetyCheckController::class, 'image'])->middleware('menu:safety,inspection-rectify');

    // 检查问题清单及整改：当前登录人参与的未整改问题汇总（只读，独立权限）
    Route::get('/inspection-rectify', [SafetyCheckController::class, 'rectifyList'])->middleware('menu:inspection-rectify');
    Route::get('/inspection-rectify/export', [SafetyCheckController::class, 'rectifyExport'])->middleware('menu:inspection-rectify');
    Route::get('/inspection-rectify/{safetyCheck}', [SafetyCheckController::class, 'rectifyShow'])->middleware('menu:inspection-rectify');

    // 安全管理 · 入室安全检查（复用 safety_checks 表，按房间维度查检查记录）
    Route::get('/room-safety/checks', [SafetyCheckController::class, 'roomChecks'])->middleware('menu:safety');
    Route::get('/room-safety/checks/export', [SafetyCheckController::class, 'roomChecksExport'])->middleware('menu:safety');
    Route::get('/room-safety/checks/{safetyCheck}', [SafetyCheckController::class, 'roomShow'])->middleware('menu:safety');
    Route::get('/room-safety/options', [SafetyCheckController::class, 'options']);
    // 房间网图（入室安全检查用，与房源网格同一数据，权限挂 menu:safety）
    Route::get('/room-safety/grid', [RoomController::class, 'grid'])->middleware('menu:safety');

    // 安全管理 · 公共秩序（内保人员每日巡查，记录由每天 06:00 定时任务统一生成）
    Route::get('/public-order/records', [PublicOrderController::class, 'index'])->middleware('menu:public-order');
    Route::put('/public-order/records/{record}', [PublicOrderController::class, 'update'])->middleware('menu:public-order');

    // 安全管理 · 消防志愿服务（需求 §7.2；原型无导出，P3 提供导出）
    Route::get('/fire-volunteers', [FireVolunteerController::class, 'index'])->middleware('menu:volunteer');
    Route::get('/fire-volunteers/export', [FireVolunteerController::class, 'export'])->middleware('menu:volunteer');
    Route::get('/fire-volunteers/options', [FireVolunteerController::class, 'options']);
    Route::post('/fire-volunteers', [FireVolunteerController::class, 'store'])->middleware('menu:volunteer');
    Route::put('/fire-volunteers/{volunteer}', [FireVolunteerController::class, 'update'])->middleware('menu:volunteer');
    Route::delete('/fire-volunteers/{volunteer}', [FireVolunteerController::class, 'destroy'])->middleware('menu:volunteer');
    Route::post('/fire-volunteers/import', [FireVolunteerController::class, 'import'])->middleware('menu:volunteer');
    Route::get('/fire-volunteers/template', [FireVolunteerController::class, 'template'])->middleware('menu:volunteer');

    // 安全管理 · 消防培训（需求 §7.3；原型仅「导入 Excel」）
    Route::get('/fire-trainings', [FireTrainingController::class, 'index'])->middleware('menu:training');
    Route::get('/fire-trainings/export', [FireTrainingController::class, 'export'])->middleware('menu:training');
    Route::get('/fire-trainings/options', [FireTrainingController::class, 'options']);
    Route::post('/fire-trainings', [FireTrainingController::class, 'store'])->middleware('menu:training');
    Route::put('/fire-trainings/{training}', [FireTrainingController::class, 'update'])->middleware('menu:training');
    Route::delete('/fire-trainings/{training}', [FireTrainingController::class, 'destroy'])->middleware('menu:training');
    Route::post('/fire-trainings/import', [FireTrainingController::class, 'import'])->middleware('menu:training');
    Route::get('/fire-trainings/template', [FireTrainingController::class, 'template'])->middleware('menu:training');

    // 工作管理（需求 §9 年度统计 Dashboard，只读）
    Route::get('/work/stats', [WorkController::class, 'stats'])->middleware('menu:work');
    // 工作管理 · 月度考核统计 + 图表导出（需求 10.4 / 原型工作管理）
    Route::get('/work/assess-stats', [WorkController::class, 'assessStats'])->middleware('menu:work');

    // 考核管理 · 月度考核（需求 10.1；管理员可写，其他人只读本人）
    Route::get('/assessments', [AssessmentController::class, 'index'])->middleware('menu:assess');
    Route::get('/assessments/export', [AssessmentController::class, 'export'])->middleware('menu:assess');
    Route::get('/assessments/options', [AssessmentController::class, 'options']);
    Route::post('/assessments', [AssessmentController::class, 'store'])->middleware('menu:assess');
    Route::put('/assessments/{assessment}', [AssessmentController::class, 'update'])->middleware('menu:assess');
    Route::delete('/assessments/{assessment}', [AssessmentController::class, 'destroy'])->middleware('menu:assess');

    // 考核管理 · 考核申诉（需求 10.2；管理员可写，其他人只读本人）
    Route::get('/assessment-appeals', [AssessmentAppealController::class, 'index'])->middleware('menu:assess-appeal');
    Route::get('/assessment-appeals/export', [AssessmentAppealController::class, 'export'])->middleware('menu:assess-appeal');
    Route::post('/assessment-appeals', [AssessmentAppealController::class, 'store'])->middleware('menu:assess-appeal');
    Route::put('/assessment-appeals/{appeal}', [AssessmentAppealController::class, 'update'])->middleware('menu:assess-appeal');
    Route::delete('/assessment-appeals/{appeal}', [AssessmentAppealController::class, 'destroy'])->middleware('menu:assess-appeal');

    // 考核管理 · 同行评议（需求 10.3；全员可发起，仅本人评议或管理员可改删）
    Route::get('/peer-reviews', [PeerReviewController::class, 'index'])->middleware('menu:peer-review');
    Route::get('/peer-reviews/options', [PeerReviewController::class, 'options']);
    Route::post('/peer-reviews', [PeerReviewController::class, 'store'])->middleware('menu:peer-review');
    Route::put('/peer-reviews/{peerReview}', [PeerReviewController::class, 'update'])->middleware('menu:peer-review');
    Route::delete('/peer-reviews/{peerReview}', [PeerReviewController::class, 'destroy'])->middleware('menu:peer-review');

    // 待办（工作台入口）
    Route::get('/todos', [TodoController::class, 'index']);
    Route::post('/todos/{todo}/complete', [TodoController::class, 'complete']);
    Route::post('/todos/complete-all', [TodoController::class, 'completeAll']);

    // 个人备忘（仅本人；置顶优先）
    Route::get('/me/memos', [MemoController::class, 'index']);
    Route::post('/me/memos', [MemoController::class, 'store']);
    Route::put('/me/memos/{id}', [MemoController::class, 'update']);
    Route::delete('/me/memos/{id}', [MemoController::class, 'destroy']);

    // 工作照片（管理员看全部人并可编辑删除，其余仅本人；附件走 /me/summaries/upload）
    Route::get('/me/summaries', [SummaryController::class, 'index']);
    Route::post('/me/summaries', [SummaryController::class, 'store']);
    Route::post('/me/summaries/upload', [SummaryController::class, 'upload']);
    Route::post('/me/summaries/photos/upload', [SummaryController::class, 'uploadPhotos']);
    Route::get('/me/summaries/{id}/photos/{attachmentId}/preview', [SummaryController::class, 'previewPhoto']);
    Route::put('/me/summaries/{id}', [SummaryController::class, 'update']);
    Route::delete('/me/summaries/{id}', [SummaryController::class, 'destroy']);
    Route::get('/me/summaries/{id}/download', [SummaryController::class, 'download']);
    Route::get('/me/summaries/{id}/preview', [SummaryController::class, 'preview']);

    // 公告通知：查看公告全员可用（仅已发布），menu:notice 只控制菜单可见性与发布/管理操作
    Route::get('/notices', [NoticeController::class, 'index']);
    Route::post('/notices/read-all', [NoticeController::class, 'readAll']);
    Route::post('/notices/upload', [NoticeController::class, 'upload'])->middleware('menu:notice');
    Route::get('/notices/{id}/attachments/{attachmentId}/download', [NoticeController::class, 'downloadAttachment']);
    Route::get('/notices/{id}', [NoticeController::class, 'show']);
    Route::post('/notices/{id}/read', [NoticeController::class, 'read']);
    Route::post('/notices', [NoticeController::class, 'store'])->middleware('menu:notice');
    Route::put('/notices/{id}', [NoticeController::class, 'update'])->middleware('menu:notice');
    Route::delete('/notices/{id}', [NoticeController::class, 'destroy'])->middleware('menu:notice');
    Route::post('/notices/{id}/publish', [NoticeController::class, 'publish'])->middleware('menu:notice');
    Route::post('/notices/{id}/withdraw', [NoticeController::class, 'withdraw'])->middleware('menu:notice');
    Route::post('/notices/{id}/pin', [NoticeController::class, 'pin'])->middleware('menu:notice');

    // 人员字典（跨模块下拉用：值班日志 / 排班 / 考勤 / 假勤都要选人）
    // 只校验登录，不占用「用户管理」菜单权限，否则其他模块会误报无权限
    Route::get('/users/options', [UserController::class, 'options']);

    // 用户管理（需勾选「用户管理」菜单权限）
    Route::get('/menus', [MenuController::class, 'index'])->middleware('menu:user');
    Route::apiResource('users', UserController::class)
        ->except(['show'])
        ->middleware('menu:user');
});
