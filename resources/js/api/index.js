import axios from 'axios';
import { ElMessage } from 'element-plus';
import router from '../router';

/**
 * Axios 封装（技术方案 §3.2）：
 * - 同源 /api 基础路径；Session Cookie 认证
 * - CSRF 策略（反代/泛域名部署加固）：
 *   ① 优先读 XSRF-TOKEN cookie → X-XSRF-TOKEN 头（axios 内建行为）；
 *     登录/登出轮换 token 后服务端 Set-Cookie 会自动跟进。
 *   ② cookie 不可用时回退页面 meta 注入的 csrf-token → X-CSRF-TOKEN 头
 *     （明文 token，Laravel 最优先校验，完全不依赖 cookie）。
 *   ③ 收到 419（token 陈旧/被同名 cookie 污染）自动拉登录页取新 token 重试一次，
 *     并切换为 ② 模式（污染 cookie 无法被宿主域 Set-Cookie 覆盖，必须绕开）。
 * - 401 跳登录；统一错误提示
 */
const csrfMeta = document.querySelector('meta[name="csrf-token"]')?.content;

const http = axios.create({
    baseURL: '/api',
    headers: { Accept: 'application/json' },
});

/** 当前 CSRF token（meta 初始化，随服务端轮换更新） */
let csrfToken = csrfMeta || null;
/** 419 自愈后置 true：cookie 可能被污染，后续请求固定走 X-CSRF-TOKEN 头 */
let preferHeaderToken = false;

/** 更新 CSRF token（登录/登出响应会返回轮换后的新 token） */
export function setCsrfToken(token) {
    if (token) {
        csrfToken = token;
        http.defaults.headers.common['X-CSRF-TOKEN'] = token;
    }
}

http.interceptors.request.use((config) => {
    if (!preferHeaderToken) {
        const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);
        if (m) {
            config.headers['X-XSRF-TOKEN'] = decodeURIComponent(m[1]);
            return config; // cookie 正常：走内建路径，登录/登出轮换自动跟随
        }
    }
    if (csrfToken) {
        config.headers['X-CSRF-TOKEN'] = csrfToken;
    }
    return config;
});

http.interceptors.response.use(
    (res) => res.data,
    (err) => {
        const res = err.response;

        // 419 CSRF 失配：token 陈旧或 XSRF cookie 被污染——拉登录页取新 token 重试一次
        if (res?.status === 419 && !err.config?._csrfRetried) {
            return fetch(`${window.location.origin}/login`, { headers: { Accept: 'text/html' } })
                .then((r) => r.text())
                .then((html) => {
                    const t = html.match(/name="csrf-token" content="([^"]+)"/)?.[1];
                    if (t) {
                        preferHeaderToken = true; // cookie 不可信，固定走 header token
                        setCsrfToken(t);
                        err.config._csrfRetried = true;
                        err.config.headers['X-XSRF-TOKEN'] = undefined;
                        err.config.headers['X-CSRF-TOKEN'] = t;
                        return http.request(err.config);
                    }
                    throw err;
                });
        }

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
