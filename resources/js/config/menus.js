/**
 * 暂不开放的模块开关（2026-12-03）。
 * 这些模块的代码 / 路由 / 数据库权限均保留，仅在展示层隐藏；
 * 将来要重新开放时，把对应 key 从数组里删掉（或清空数组）即可，无需改其它文件。
 * 直接输入 URL 仍可访问（不封死路由）。
 */
export const DISABLED_MENU_KEYS = [
    'safety', 'volunteer', 'training',           // 安全管理（检查列表 / 消防志愿 / 消防培训）
    'material', 'inbound', 'outbound',           // 物资管理（物资列表 / 入库 / 出库）
    'assess', 'assess-appeal', 'peer-review',    // 考核管理（月度考核 / 考核申诉 / 同行评议）
];

/** 某菜单 key 是否处于「暂不开放」状态 */
export const isMenuDisabled = (key) => DISABLED_MENU_KEYS.includes(key);

/**
 * 侧边栏菜单结构（与原型 app.js MENU 一致）。
 * key = 后端 menus.key；分组仅作展示，可见性按子项权限过滤，空组隐藏。
 */
export const MENU_TREE = [
    { key: 'dashboard', label: '工作台', icon: 'dashboard' },
    { key: 'user', label: '用户管理', icon: 'users' },
    {
        label: '考勤管理', icon: 'clock', children: [
            { key: 'attendance', label: '考勤统计', icon: 'clock' },
            { key: 'shift', label: '班次管理', icon: 'shift' },
        ],
    },
    {
        label: '值班管理', icon: 'duty', children: [
            { key: 'schedule', label: '排班日历', icon: 'schedule' },
            { key: 'visitor', label: '人员来访', icon: 'users' },
            { key: 'work-record', label: '工作记录', icon: 'list' },
        ],
    },
    {
        label: '请假管理', icon: 'leave', children: [
            { key: 'leave', label: '请假列表', icon: 'leave' },
            { key: 'leavebalance', label: '假勤管理', icon: 'calendar' },
        ],
    },
    {
        label: '宿舍管理', icon: 'home', children: [
            { key: 'room', label: '房源管理', icon: 'bed' },
            { key: 'accommodation', label: '住宿办理', icon: 'home' },
            { key: 'card', label: '房卡借售', icon: 'card' },
        ],
    },
    { key: 'repair', label: '报修管理', icon: 'tool' },
    {
        label: '安全管理', icon: 'shield', children: [
            { key: 'safety', label: '检查列表', icon: 'shield' },
            { key: 'volunteer', label: '消防志愿服务', icon: 'users' },
            { key: 'training', label: '消防培训', icon: 'list' },
        ],
    },
    {
        label: '物资管理', icon: 'box', children: [
            { key: 'material', label: '物资列表', icon: 'box' },
            { key: 'inbound', label: '入库管理', icon: 'download' },
            { key: 'outbound', label: '出库管理', icon: 'upload' },
        ],
    },
    {
        label: '考核管理', icon: 'list', children: [
            { key: 'assess', label: '月度考核', icon: 'list' },
            { key: 'assess-appeal', label: '考核申诉', icon: 'edit' },
            { key: 'peer-review', label: '同行评议', icon: 'users' },
        ],
    },
    { key: 'notice', label: '通知公告', icon: 'bell' },
    { key: 'work', label: '工作管理', icon: 'chart' },
];

/**
 * 权限勾选网格的展示项（与原型 MENU_MODULES 一致，18 项）。
 * 「物资管理」一项代表 material/inbound/outbound 三个 key。
 */
export const PERMISSION_OPTIONS = [
    { label: '工作台', keys: ['dashboard'] },
    { label: '用户管理', keys: ['user'] },
    { label: '考勤统计', keys: ['attendance'] },
    { label: '班次管理', keys: ['shift'] },
    { label: '排班日历', keys: ['schedule'] },
    { label: '人员来访', keys: ['visitor'] },
    { label: '工作记录', keys: ['work-record'] },
    { label: '请假列表', keys: ['leave'] },
    { label: '假勤管理', keys: ['leavebalance'] },
    { label: '房源管理', keys: ['room'] },
    { label: '住宿办理', keys: ['accommodation'] },
    { label: '房卡借售', keys: ['card'] },
    { label: '报修管理', keys: ['repair'] },
    { label: '检查列表', keys: ['safety'] },
    { label: '消防志愿服务', keys: ['volunteer'] },
    { label: '消防培训', keys: ['training'] },
    { label: '物资列表', keys: ['material'] },
    { label: '入库管理', keys: ['inbound'] },
    { label: '出库管理', keys: ['outbound'] },
    { label: '月度考核', keys: ['assess'] },
    { label: '考核申诉', keys: ['assess-appeal'] },
    { label: '同行评议', keys: ['peer-review'] },
    { label: '通知公告', keys: ['notice'] },
    { label: '发布公告', keys: ['notice-publish'] },
    { label: '工作管理', keys: ['work'] },
];

/** 用户的 key 列表 → 勾选项 label 列表（列表页 chips 展示用）；暂不开放的模块不展示 */
export function keysToPermissionLabels(keys) {
    return PERMISSION_OPTIONS
        .filter((o) => o.keys.every((k) => keys.includes(k)))
        .filter((o) => !o.keys.some(isMenuDisabled))
        .map((o) => o.label);
}

/** 权限勾选框的可见项（隐藏暂不开放的模块） */
export const VISIBLE_PERMISSION_OPTIONS = PERMISSION_OPTIONS.filter(
    (o) => !o.keys.some(isMenuDisabled)
);

/** 新增用户时默认全选的 key：排除暂不开放的模块，避免默认带上隐藏权限 */
export function visibleAllKeys() {
    return VISIBLE_PERMISSION_OPTIONS.flatMap((o) => o.keys);
}
