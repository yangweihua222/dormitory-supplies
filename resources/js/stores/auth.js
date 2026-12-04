import { defineStore } from 'pinia';
import http, { setCsrfToken } from '../api';

/** 当前登录用户（技术方案 §4.2 三层权限模型的前端载体） */
export const useAuthStore = defineStore('auth', {
    state: () => ({
        user: null,
        loaded: false,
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
            } catch {
                this.user = null;
            } finally {
                this.loaded = true;
            }
        },
        async login(payload) {
            const res = await http.post('/login', payload);
            this.user = res.data;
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
            }
        },
        hasMenu(key) {
            return this.menuKeys.includes(key);
        },
    },
});
