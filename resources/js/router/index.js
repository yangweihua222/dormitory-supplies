import { createRouter, createWebHistory } from 'vue-router';
import { useAuthStore } from '../stores/auth';
import { MENU_TREE } from '../config/menus';

const routes = [
    {
        path: '/login',
        name: 'login',
        component: () => import('../views/Login.vue'),
        meta: { public: true },
    },
    {
        path: '/',
        component: () => import('../views/Layout.vue'),
        children: [
            { path: '', redirect: '/dashboard' },
            { path: 'dashboard', name: 'dashboard', component: () => import('../views/Dashboard.vue'), meta: { menu: 'dashboard', title: '工作台' } },
            // 个人中心：所有登录人可见，不挂业务菜单权限（不设 meta.menu，守卫不拦截）
            { path: 'personal-center', name: 'personal-center', component: () => import('../views/PersonalCenter.vue'), meta: { title: '个人中心' } },
            { path: 'users', name: 'user', component: () => import('../views/Users.vue'), meta: { menu: 'user', title: '用户管理' } },
            { path: 'attendance', name: 'attendance', component: () => import('../views/Attendance.vue'), meta: { menu: 'attendance', title: '考勤统计' } },
            { path: 'shift', name: 'shift', component: () => import('../views/Shift.vue'), meta: { menu: 'shift', title: '班次管理' } },
            { path: 'schedule', name: 'schedule', component: () => import('../views/Schedule.vue'), meta: { menu: 'schedule', title: '值班日历' } },
            { path: 'visitor', name: 'visitor', component: () => import('../views/DutyRecords.vue'), props: { mode: 'visitor' }, meta: { menu: 'visitor', title: '人员来访' } },
            { path: 'work-record', name: 'work-record', component: () => import('../views/DutyRecords.vue'), props: { mode: 'work' }, meta: { menu: 'work-record', title: '工作记录' } },
            // 值班日历（原排班日历）已合并进排班管理，旧地址重定向过去（兼容历史书签）
            { path: 'calendar', redirect: '/schedule' },
            { path: 'leave', name: 'leave', component: () => import('../views/Leave.vue'), meta: { menu: 'leave', title: '请假列表' } },
            { path: 'leavebalance', name: 'leavebalance', component: () => import('../views/LeaveBalance.vue'), meta: { menu: 'leavebalance', title: '假勤管理' } },
            { path: 'rooms', name: 'room', component: () => import('../views/Room.vue'), meta: { menu: 'room', title: '房源管理' } },
            { path: 'accommodation', name: 'accommodation', component: () => import('../views/Accommodation.vue'), meta: { menu: 'accommodation', title: '住宿办理' } },
            { path: 'roomcard', name: 'card', component: () => import('../views/RoomCard.vue'), meta: { menu: 'card', title: '房卡借售' } },
            { path: 'repair', name: 'repair', component: () => import('../views/Repair.vue'), meta: { menu: 'repair', title: '设施报修' } },
            { path: 'follow-work', name: 'follow-work', component: () => import('../views/Repair.vue'), meta: { menu: 'follow-work', title: '跟修工作' } },
            { path: 'lost-found', name: 'lost-found', component: () => import('../views/LostFound.vue'), meta: { menu: 'lost-found', title: '失物招领' } },
            { path: 'environment', name: 'environment', component: () => import('../views/EnvCleaning.vue'), meta: { menu: 'environment', title: '环境卫生' } },
            { path: 'room-cleaning', name: 'room-cleaning', component: () => import('../views/RoomCleaning.vue'), meta: { menu: 'room-cleaning', title: '房间保洁' } },
            { path: 'repair-follow', name: 'repair-follow', component: () => import('../views/RepairFollow.vue'), meta: { menu: 'repair-follow', title: '维修跟修' } },
            { path: 'facility-maintenance', name: 'facility-maintenance', component: () => import('../views/RepairFollow.vue'), meta: { menu: 'facility-maintenance', title: '设施维护' } },
            { path: 'material', name: 'material', component: () => import('../views/Material.vue'), meta: { menu: 'material', title: '物资管理' } },
            { path: 'safety', name: 'safety', component: () => import('../views/RoomSafety.vue'), meta: { menu: 'safety', title: '安全卫生检查' } },
            { path: 'inspection-rectify', name: 'inspection-rectify', component: () => import('../views/InspectionRectify.vue'), meta: { menu: 'inspection-rectify', title: '检查问题清单及整改' } },
            { path: 'public-order', name: 'public-order', component: () => import('../views/PublicOrder.vue'), meta: { menu: 'public-order', title: '公共秩序' } },
            { path: 'volunteer', name: 'volunteer', component: () => import('../views/FireVolunteer.vue'), meta: { menu: 'volunteer', title: '消防志愿服务' } },
            { path: 'training', name: 'training', component: () => import('../views/FireTraining.vue'), meta: { menu: 'training', title: '消防培训' } },
            { path: 'work', name: 'work', component: () => import('../views/Work.vue'), meta: { menu: 'work', title: '工作管理' } },
            { path: 'assess', name: 'assess', component: () => import('../views/Assessment.vue'), meta: { menu: 'assess', title: '月度考核' } },
            { path: 'assess-appeal', name: 'assess-appeal', component: () => import('../views/AssessAppeal.vue'), meta: { menu: 'assess-appeal', title: '考核申诉' } },
            { path: 'peer-review', name: 'peer-review', component: () => import('../views/PeerReview.vue'), meta: { menu: 'peer-review', title: '同行评议' } },
            { path: 'notice', name: 'notice', component: () => import('../views/Notice.vue'), meta: { menu: 'notice', title: '通知公告' } },
            // 其余模块占位（后续迭代逐个替换为真页面）
            { path: 'm/:key', name: 'module', component: () => import('../views/Placeholder.vue'), meta: { title: '模块' } },
        ],
    },
];

const router = createRouter({
    history: createWebHistory(),
    routes,
});

/** key → 路由跳转路径 */
export function menuPath(key) {
    const map = {
        dashboard: '/dashboard',
        user: '/users',
        attendance: '/attendance',
        shift: '/shift',
        schedule: '/schedule',
        visitor: '/visitor',
        'work-record': '/work-record',
        calendar: '/schedule',
        leave: '/leave',
        leavebalance: '/leavebalance',
        room: '/rooms',
        accommodation: '/accommodation',
        card: '/roomcard',
        repair: '/repair',
        'follow-work': '/follow-work',
        'lost-found': '/lost-found',
        environment: '/environment',
        'room-cleaning': '/room-cleaning',
        'repair-follow': '/repair-follow',
        'facility-maintenance': '/facility-maintenance',
        material: '/material',
        safety: '/safety',
        'inspection-rectify': '/inspection-rectify',
        'public-order': '/public-order',
        volunteer: '/volunteer',
        training: '/training',
        work: '/work',
        assess: '/assess',
        'assess-appeal': '/assess-appeal',
        'peer-review': '/peer-review',
        notice: '/notice',
    };
    return map[key] || `/m/${key}`;
}

router.beforeEach(async (to) => {
    const auth = useAuthStore();
    if (!auth.loaded) await auth.fetchMe();

    if (to.meta.public) {
        // 已登录访问登录页 → 回首页
        return auth.isLoggedIn ? { path: '/dashboard' } : true;
    }

    if (!auth.isLoggedIn) return { name: 'login' };

    // 菜单权限守卫：无权限的模块不得直达（meta.perm 可声明实际权限 key）
    const needKey = to.meta.perm ?? to.meta.menu ?? to.params.key;
    if (needKey && !auth.hasMenu(needKey)) {
        // 回退到第一个可见菜单
        const first = MENU_TREE.flatMap((g) => (g.children ? g.children : [g]))
            .find((m) => auth.hasMenu(m.perm || m.key));
        return first ? menuPath(first.key) : { name: 'login' };
    }

    return true;
});

export default router;
