import axios from 'axios';
import { ElMessage } from 'element-plus';
import router from '../router';

/**
 * Axios 封装（技术方案 §3.2）：
 * - 同源 /api 基础路径；Session Cookie 认证
 * - CSRF 双保险：优先 X-CSRF-TOKEN 头（页面 meta 注入的明文 token，不依赖 cookie）；
 *   XSRF-TOKEN Cookie → X-XSRF-TOKEN 头（axios 默认行为）作为兜底
 * - 401 跳登录；统一错误提示
 */
const csrfMeta = document.querySelector('meta[name="csrf-token"]')?.content;

const http = axios.create({
    baseURL: '/api',
    headers: { Accept: 'application/json' },
});

if (csrfMeta) {
    http.defaults.headers.common['X-CSRF-TOKEN'] = csrfMeta;
}

/** 更新 CSRF token（登出后 token 轮换，需同步） */
export function setCsrfToken(token) {
    if (token) {
        http.defaults.headers.common['X-CSRF-TOKEN'] = token;
    }
}

http.interceptors.response.use(
    (res) => res.data,
    (err) => {
        const res = err.response;
        const message = res?.data?.message || '网络异常，请稍后重试';

        // 退出登录等场景：请求失败也应静默（session 过期会返回 401/419），
        // 由调用方 finally 负责清状态与跳转，不弹错误、不重复跳转
        if (!err.config?.silentAuth) {
            if (res?.status === 401) {
                // 未登录：清状态回登录页（避免在登录页自身重复跳转）
                // /me 身份探测的 401 表示"尚未登录"，属正常状态，静默处理，不误报"登录已过期"
                if (!err.config?.silent401 && router.currentRoute.value.name !== 'login') {
                    ElMessage.error(message);
                    router.push({ name: 'login' });
                }
            } else if (res?.status === 403) {
                ElMessage.error(message);
            } else if (res?.status !== 422) {
                // 422 由表单内联提示处理
                ElMessage.error(message);
            }
        }

        return Promise.reject(res?.data || err);
    }
);

export default http;
