import { createApp } from 'vue';
import { createPinia } from 'pinia';
import ElementPlus, { vLoading as ElLoading } from 'element-plus';
import zhCn from 'element-plus/es/locale/lang/zh-cn';
import 'element-plus/dist/index.css';
import './styles/app.css';
import App from './App.vue';
import router from './router';

const app = createApp(App);
app.use(createPinia());
app.use(router);
app.use(ElementPlus, { locale: zhCn });

/**
 * 覆盖 Element Plus 的 v-loading：延迟 300ms 才真正显示转圈遮罩。
 * 请求在 300ms 内返回则从不出现转圈，数据直接呈现；仅慢请求才转圈兜底，
 * 消除「数据不多却转半天 / 闪一下」的观感。所有页面 v-loading 自动生效。
 */
const LOADING_DELAY = 300;
function scheduleLoading(el, binding) {
    el.__qtLastBinding = binding;
    el.__qtLoadingTimer = setTimeout(() => {
        ElLoading.mounted(el, el.__qtLastBinding);
        el.__qtLoadingShown = true;
        el.__qtLoadingTimer = null;
    }, LOADING_DELAY);
}
app.directive('loading', {
    mounted(el, binding) {
        el.__qtLoadingShown = false;
        el.__qtLoadingTimer = null;
        if (binding.value) scheduleLoading(el, binding);
    },
    updated(el, binding) {
        if (!binding.value) {
            if (el.__qtLoadingTimer) { clearTimeout(el.__qtLoadingTimer); el.__qtLoadingTimer = null; }
            if (el.__qtLoadingShown) { ElLoading.updated(el, binding); el.__qtLoadingShown = false; }
            return;
        }
        if (el.__qtLoadingShown) ElLoading.updated(el, binding);
        else if (!el.__qtLoadingTimer) scheduleLoading(el, binding);
    },
    unmounted(el) {
        if (el.__qtLoadingTimer) { clearTimeout(el.__qtLoadingTimer); el.__qtLoadingTimer = null; }
        if (el.__qtLoadingShown) { ElLoading.unmounted(el); el.__qtLoadingShown = false; }
    },
});

app.mount('#app');
