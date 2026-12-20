import { defineStore } from 'pinia';
import http, { setCsrfToken } from '../api';

/** 当前登录用户（技术方案 §4.2 三层权限模型的前端载体） */
export const useAuthStore = defineStore('auth', {
    state: () => ({
        user: null,
        loaded: false,
        // 侧边栏菜单数字角标（住宿办理/房卡借售/设施报修），来自 /api/me，完成待办后可刷新
        pendingCounts: {},
    }),
    getters: {
        isLoggedIn: (s) => !!s.user,
        isAdmin: (s) => !!s.user?.is_admin,
        menuKeys: (s) => (s.user?.menus || []).map((m) => m.key),
        // 菜单表下发的 key → { label, icon }，供侧边栏按 key 覆盖写死名称（唯一真源=menus 表）
        menuMap: (s) => Object.fromEntries((s.user?.menus || []).map((m) => [m.key, m])),
    },
    actions: {
        async fetchMe() {
            try {
                const res = await http.get('/me', { silent401: true });
                this.user = res.data;
                this.pendingCounts = res.data?.pending_counts || {};
            } catch {
                this.user = null;
                this.pendingCounts = {};
            } finally {
                this.loaded = true;
            }
        },
        /** 完成待办后刷新菜单角标；不重建 user/menus，避免导航抖动 */
        async refreshPendingCounts() {
            try {
                const res = await http.get('/me', { silent401: true });
                this.pendingCounts = res.data?.pending_counts || {};
            } catch {
                // 静默失败，保留现有角标
            }
        },
        async login(payload) {
            const res = await http.post('/login', payload);
            this.user = res.data;
            this.pendingCounts = res.data?.pending_counts || {};
            this.loaded = true;
            // 登录轮换了 CSRF token，同步到请求头
            setCsrfToken(res?.data?.csrf_token);
        },
        async logout() {
            // session 已过期时 /logout 会返回 401/419（CSRF），此时依然要清空前端状态
            try {
                const res = await http.post('/logout', {}, { silentAuth: true });
                // 登出后后端轮换了 CSRF token，同步更新请求头（避免登出后再次登录 419）
                setCsrfToken(res?.data?.csrf_token);
            } finally {
                this.user = null;
                this.pendingCounts = {};
            }
        },
        hasMenu(key) {
            return this.menuKeys.includes(key);
        },
    },
});
