<template>
  <div class="qt-page">
    <!-- 快速入口 -->
    <div class="qe-grid">
      <div v-for="m in quickEntries" :key="m.key" class="qe-card" @click="$router.push(menuPath(m.key))">
        <QtIcon :name="m.icon" :size="22" />
        <span>{{ m.label }}</span>
        <span v-if="m.pending_count > 0" class="qe-badge">{{ m.pending_count > 99 ? '99+' : m.pending_count }}</span>
      </div>
    </div>

    <!-- 签到打卡 + 待办事项 + 通知公告 -->
    <div class="dashboard-row" :class="{ 'is-loading': !loaded }">
      <!-- 签到打卡 -->
      <div class="qt-card sign-card">
        <div class="card-title-row">
          <span class="card-title"><QtIcon name="clock" :size="16" /> 签到打卡</span>
          <span class="card-date muted">{{ dashboard.date }} {{ dashboard.weekday }}</span>
        </div>

        <div class="sign-body">
          <div class="sign-ring" :class="{ 'is-out': signStatus === '已签退', 'is-in': signStatus === '已签到' }">
            <div class="ring-time">{{ currentTime }}</div>
          </div>
          <div v-if="dashboard.duty_users?.length" class="duty-panel">
            <div class="duty-label muted">今日值班人员</div>
            <div v-for="g in dashboard.duty_users" :key="g.shift_name" class="duty-row">
              <span class="duty-shift muted">{{ g.shift_name }}<template v-if="g.shift_time && g.shift_time !== '—'"> {{ g.shift_time }}</template></span>
              <span class="duty-tags">
                <span v-for="u in g.users" :key="u.id" class="duty-tag">{{ u.name }}</span>
              </span>
            </div>
          </div>
        </div>

        <div class="sign-meta">
          <div class="meta-item">
            <div class="meta-label muted">当前状态</div>
            <div class="meta-value">
              <span class="qt-tag" :class="statusTagClass">{{ signStatus }}</span>
            </div>
          </div>
          <div class="meta-item">
            <div class="meta-label muted">我的班次</div>
            <div class="meta-value">{{ dashboard.sign_info?.shift_name || '—' }}</div>
          </div>
          <div class="meta-item">
            <div class="meta-label muted">计划签到</div>
            <div class="meta-value">{{ dashboard.sign_info?.plan_check_in || '—' }}</div>
          </div>
          <div class="meta-item">
            <div class="meta-label muted">计划签退</div>
            <div class="meta-value">{{ dashboard.sign_info?.plan_check_out || '—' }}</div>
          </div>
        </div>

        <div v-if="signStatus === '已签到' || signStatus === '已签退'" class="sign-actual">
          <span class="actual-item">实际签到：<b>{{ dashboard.sign_info?.check_in_at && dashboard.sign_info.check_in_at !== '—' ? dashboard.sign_info.check_in_at : '—' }}</b></span>
          <span class="actual-item">实际签退：<b>{{ dashboard.sign_info?.check_out_at && dashboard.sign_info.check_out_at !== '—' ? dashboard.sign_info.check_out_at : '未签退' }}</b></span>
        </div>

        <div v-if="signWindowTip" class="sign-window-tip">可打卡时段：{{ signWindowTip }}</div>
        <div class="sign-actions">
          <el-button type="success" :disabled="!canSignIn" :plain="signStatus !== '未签到'"
            @click="onSignIn">
            <QtIcon name="check" :size="13" /> {{ signInLabel }}
          </el-button>
          <el-button :disabled="!canSignOut" @click="openSignOut">
            <QtIcon name="back" :size="13" /> 签退
          </el-button>
        </div>
      </div>

      <!-- 待办事项 -->
      <div class="qt-card todo-card">
        <div class="card-title-row">
          <span class="card-title"><QtIcon name="list" :size="16" /> 待办事项</span>
          <el-button v-if="todos.list?.length" type="success" size="small" plain @click="completeAll">
            <QtIcon name="check" :size="13" /> 一键完成
          </el-button>
        </div>

        <div class="todo-stats">
          <div class="todo-stat">
            <div class="todo-stat-num">{{ todos.pending || 0 }}</div>
            <div class="todo-stat-label">待完成</div>
          </div>
          <div class="todo-stat">
            <div class="todo-stat-num">{{ todos.done || 0 }}</div>
            <div class="todo-stat-label">已完成待办</div>
          </div>
          <div class="todo-stat">
            <div class="todo-stat-num">{{ todos.month_handover || 0 }}</div>
            <div class="todo-stat-label">当月交接</div>
          </div>
          <div class="todo-stat">
            <div class="todo-stat-num c-rate">{{ todos.rate || 0 }}%</div>
            <div class="todo-stat-label">完成率</div>
          </div>
        </div>

        <div ref="todoListRef" class="todo-list" :class="{ 'is-switching': todosLoading }">
          <div v-if="!todos.list?.length" class="muted empty-tips">暂无待办事项</div>
          <div v-for="t in todos.list" :key="t.id" class="todo-row" :class="{ 'is-done': t.status !== 'pending' }">
            <div class="todo-main">
              <span class="todo-tag" :class="todoTagClass(t.type)">{{ t.type_label }}</span>
              <el-tooltip v-if="t.type === 'handover_overdue'" placement="top-start" :show-after="150"
                :popper-style="{ maxWidth: '380px' }">
                <template #content>
                  <div style="white-space:pre-line;line-height:1.7;">{{ t.content }}</div>
                </template>
                <span class="todo-title is-link" @click="onTodoClick(t)">{{ t.title }}</span>
              </el-tooltip>
              <span v-else class="todo-title" :class="{ 'is-link': t.link }" :title="t.link ? '点击查看来源记录' : t.title"
                @click="onTodoClick(t)">{{ t.title }}</span>
            </div>
            <div class="todo-side">
              <span class="todo-assignee muted">{{ formatAssignees(t.assignees) }}</span>
              <el-button v-if="t.status === 'pending'" type="success" size="small" @click="completeTodo(t.id)">完成</el-button>
              <span v-else class="todo-state-done">已完成 {{ t.completed_at || '' }}</span>
            </div>
          </div>
        </div>

        <div v-show="todos.pages > 1" class="pagination">
          <div class="pg-list">
            <el-button size="small" :disabled="todos.page <= 1" @click="changePage(todos.page - 1)">‹ 上一页</el-button>
            <el-button
              v-for="p in todos.pages" :key="p"
              size="small" :type="todos.page === p ? 'primary' : ''"
              @click="changePage(p)"
            >{{ p }}</el-button>
            <el-button size="small" :disabled="todos.page >= todos.pages" @click="changePage(todos.page + 1)">下一页 ›</el-button>
          </div>
          <span class="pg-info">共 {{ todos.total }} 条</span>
        </div>
      </div>

      <!-- 通知公告 -->
      <div class="qt-card notice-card">
        <div class="card-title-row">
          <span class="card-title"><QtIcon name="bell" :size="16" /> 通知公告</span>
          <el-button link type="primary" size="small" @click="goNotices">查看全部</el-button>
        </div>
        <div class="notice-list">
          <div v-for="n in notices" :key="n.id" class="notice-summary-row">
            <el-tag v-if="n.is_pinned" size="small" type="warning">置顶</el-tag>
            <div class="notice-summary-main">
              <a class="qt-link notice-summary-title" @click="openNotice(n)">{{ n.title }}</a><span v-if="n.content_summary" class="notice-summary-content" :title="n.content_summary"> — {{ n.content_summary }}</span>
            </div>
            <span v-if="!n.is_read" class="notice-unread-dot" title="未读" />
            <span class="muted notice-summary-date">{{ n.published_at?.slice(0, 10) }}</span>
          </div>
          <div v-if="!notices.length" class="muted notice-empty">暂无通知公告</div>
        </div>
      </div>
    </div>

    <PersonalCenter :refresh-token="centerRefreshToken" @changed="refreshQuickEntryCounts" />

    <el-dialog v-model="noticeVisible" title="公告详情" width="760px" destroy-on-close class="nt-detail-dialog">
      <template v-if="currentNotice">
        <div class="nt-detail-banner">
          <div class="nt-detail-icon"><QtIcon name="bell" :size="22" /></div>
          <div class="nt-detail-banner-main">
            <div class="nt-detail-title">{{ currentNotice.title }}</div>
            <div class="nt-detail-badges">
              <el-tag v-if="currentNotice.is_pinned" type="warning" size="small" disable-transitions>置顶</el-tag>
              <el-tag :type="currentNotice.status_tag || 'info'" size="small" disable-transitions>
                {{ currentNotice.status === 'published' ? '发布状态' : '未发布状态' }}
              </el-tag>
            </div>
          </div>
        </div>

        <div class="nt-detail-meta-grid">
          <div class="nt-meta-cell">
            <span class="nt-meta-k"><QtIcon name="user" :size="14" /> 发布人</span>
            <span class="nt-meta-v">{{ currentNotice.published_by_name || '—' }}</span>
          </div>
          <div class="nt-meta-cell">
            <span class="nt-meta-k"><QtIcon name="clock" :size="14" /> 发布时间</span>
            <span class="nt-meta-v">{{ currentNotice.published_at || '—' }}</span>
          </div>
          <div class="nt-meta-cell">
            <span class="nt-meta-k"><QtIcon name="info" :size="14" /> 创建人</span>
            <span class="nt-meta-v">{{ currentNotice.created_by_name || '—' }}</span>
          </div>
          <div class="nt-meta-cell">
            <span class="nt-meta-k"><QtIcon name="calendar" :size="14" /> 创建时间</span>
            <span class="nt-meta-v">{{ currentNotice.created_at || '—' }}</span>
          </div>
        </div>

        <div class="nt-detail-body">
          <div class="nt-detail-body-hd"><QtIcon name="list" :size="15" /> 公告正文</div>
          <div class="nt-detail-content">{{ currentNotice.content }}</div>
        </div>
      </template>
      <template #footer><el-button type="primary" @click="noticeVisible = false">关闭</el-button></template>
    </el-dialog>

    <!-- 签退弹窗 -->
    <el-dialog v-model="signOutVisible" title="签退确认" width="460px" :close-on-click-modal="false">
      <div class="signout-tip">请如实确认房卡与钥匙归还情况</div>
      <div class="signout-items">
        <div class="signout-item">
          <div class="signout-item-left">
            <QtIcon name="card" :size="24" />
            <div>
              <div class="signout-item-label">房卡</div>
              <div class="signout-item-desc">应归还数量：{{ signOutForm.returned_cards }}</div>
            </div>
          </div>
          <el-input-number v-model="signOutForm.returned_cards" :min="0" :max="99" size="small" />
        </div>
        <div class="signout-item">
          <div class="signout-item-left">
            <QtIcon name="key" :size="24" />
            <div>
              <div class="signout-item-label">钥匙</div>
              <div class="signout-item-desc">应归还数量：{{ signOutForm.returned_keys }}</div>
            </div>
          </div>
          <el-input-number v-model="signOutForm.returned_keys" :min="0" :max="99" size="small" />
        </div>
      </div>
      <div class="signout-time">本次签退时间：{{ currentTime }}</div>
      <div class="signout-confirm">
        <el-checkbox v-model="signOutForm.is_confirmed" size="large">
          已完成以上物品交接核对
        </el-checkbox>
      </div>
      <template #footer>
        <el-button @click="signOutVisible = false">取消</el-button>
        <el-button type="primary" :disabled="!signOutForm.is_confirmed" @click="onSignOut">确认签退</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup>
import { computed, nextTick, onMounted, onUnmounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { ElMessage } from 'element-plus';
import { useAuthStore } from '../stores/auth';
import { menuPath } from '../router';
import QtIcon from '../components/QtIcon.vue';
import PersonalCenter from './PersonalCenter.vue';
import http from '../api';
import { isMenuDisabled } from '../config/menus';

const auth = useAuthStore();
const router = useRouter();

/** 点待办标题：能定位到来源记录的直接跳过去 */
function onTodoClick(t) {
    if (!t.link) return;
    const key = t.link.split('?')[0].replace('/', '');
    if (!auth.hasMenu(key)) {
        ElMessage.warning('你没有该模块的访问权限');
        return;
    }
    router.push(t.link);
}

const dashboard = ref({
    date: '',
    weekday: '',
    quick_entries: [],
    sign_info: {},
    duty_users: [],
    todos: { list: [], pending: 0, done: 0, total: 0, rate: 0, month_handover: 0 },
});

const todos = computed(() => dashboard.value.todos || { list: [], pending: 0, done: 0, total: 0, rate: 0, month_handover: 0, page: 1, pages: 1, size: 10 });
// 快捷入口的 label/icon 以 menus 表为准（后端已按表下发，前端再用 auth.menuMap 覆盖兜底，避免缓存旧数据）
const quickEntries = computed(() => (dashboard.value.quick_entries || [])
    .filter((e) => !isMenuDisabled(e.key))
    .map((e) => ({ ...e, label: auth.menuMap[e.key]?.label || e.label, icon: auth.menuMap[e.key]?.icon || e.icon })));

const currentTime = ref('');
const centerRefreshToken = ref(0);
const notices = ref([]);
const noticeVisible = ref(false);
const currentNotice = ref({});
const nowTs = ref(0);
let timer = null;
function updateTime() {
    const now = new Date();
    currentTime.value = now.toTimeString().slice(0, 8);
    nowTs.value = Math.floor(now.getTime() / 1000);
}

const signStatus = computed(() => {
    const info = dashboard.value.sign_info || {};
    if (info.status) return info.status;
    if (info.check_out_at && info.check_out_at !== '—') return '已签退';
    if (info.check_in_at && info.check_in_at !== '—') return '已签到';
    return '未签到';
});

/** 当前是否在签到窗口内（后端下发绝对时间戳，避免仅比时分的跨天误判） */
const inSignInWindow = computed(() => {
    const info = dashboard.value.sign_info || {};
    if (info.sign_in_start_ts == null) return true; // 无排班/无班次：由 canSignIn 统一拦截
    return nowTs.value >= info.sign_in_start_ts;
});
/** 当前是否在签退窗口内（终点为 null 表示不限制） */
const inSignOutWindow = computed(() => {
    const info = dashboard.value.sign_info || {};
    if (info.sign_out_end_ts == null) return true;
    return nowTs.value <= info.sign_out_end_ts;
});

/** 无排班 / 请假 / 窗口外状态下禁止签到 */
const canSignIn = computed(() => signStatus.value === '未签到' && inSignInWindow.value);
const canSignOut = computed(() => signStatus.value === '已签到' && inSignOutWindow.value);
const signInLabel = computed(() => {
    const s = signStatus.value;
    if (s === '已签到') return '已签到';
    if (s === '请假') return '请假中';
    if (s === '今日无排班') return '今日无排班';
    if (s === '未签到' && !inSignInWindow.value) return '未到签到时间';
    return '签到';
});

/** 可打卡时段提示文案 */
const signWindowTip = computed(() => {
    const info = dashboard.value.sign_info || {};
    if (!info.shift_name || info.shift_name === '—') return '';
    const early = info.check_in_early_minutes ?? 15;
    const late = info.check_out_late_minutes ?? 15;
    const inTips = early > 0 ? `签到：计划时间前 ${early} 分钟起` : '签到：不限时间';
    const outTips = late > 0 ? `签退：计划时间后 ${late} 分钟内` : '签退：不限时间';
    return `${inTips}；${outTips}`;
});

const statusTagClass = computed(() => {
    const s = signStatus.value;
    if (s === '已签退' || s === '已签到') return 'qt-tag-success';
    if (s === '请假' || s === '今日无排班') return 'qt-tag-info';
    return 'qt-tag-warning';
});

function todoTagClass(type) {
    if (type === 'handover_overdue') return 'tag-danger';
    if (type === 'scrap') return 'tag-danger';
    if (type === 'qty_mismatch') return 'tag-warning';
    if (type === 'handover') return 'tag-info';
    if (type === 'consult_transfer') return 'tag-transfer';
    return 'tag-default';
}

function formatAssignees(list) {
    if (!list || !list.length) return '';
    return list.map(a => a.name || a.username).join('、');
}

async function loadDashboard() {
    try {
        const res = await http.get('/dashboard');
        if (res.code === 0) {
            dashboard.value = res.data;
            if (!dashboard.value.todos.page) dashboard.value.todos.page = 1;
            if (!dashboard.value.todos.pages) dashboard.value.todos.pages = 1;
        }
    } catch (e) {
        // error handled by interceptor
    }
}

async function loadNotices() {
    try {
        const res = await http.get('/me/center');
        if (res.code === 0) notices.value = res.data.notices || [];
    } catch (e) {
        // error handled by interceptor
    }
}

async function openNotice(n) {
    const res = await http.get(`/notices/${n.id}`);
    if (res.code === 0) {
        currentNotice.value = res.data;
        noticeVisible.value = true;
        await loadNotices();
    }
}

function goNotices() {
    router.push('/notice');
}

/**
 * 只刷新签到信息（签到/签退成功后调用）：
 * 不整页 loadDashboard，避免待办列表被重置、签到卡片闪烁
 */
async function refreshSignInfo() {
    try {
        const res = await http.get('/attendance/today');
        if (res.code === 0) {
            const d = res.data;
            let status = '未签到';
            if (d.leave) status = '请假';
            else if (!d.shift_name) status = '今日无排班';
            else if (d.check_in_at && d.check_out_at) status = '已签退';
            else if (d.check_in_at) status = '已签到';
            dashboard.value.sign_info = {
                ...dashboard.value.sign_info,
                shift_name: d.shift_name || '—',
                plan_check_in: d.plan_check_in || '—',
                plan_check_out: d.plan_check_out || '—',
                check_in_at: d.check_in_at || '—',
                check_out_at: d.check_out_at || '—',
                returned_cards: d.returned_cards ?? 0,
                returned_keys: d.returned_keys ?? 0,
                status,
                check_in_early_minutes: d.check_in_early_minutes ?? 15,
                check_out_late_minutes: d.check_out_late_minutes ?? 15,
                sign_in_start_ts: d.sign_in_start_ts ?? null,
                sign_out_end_ts: d.sign_out_end_ts ?? null,
            };
        }
    } catch (e) {
        // error handled by interceptor
    }
}

/** 待办固定每页 3 条 */
const todoSize = ref(3);
const todoListRef = ref(null);
const todosLoading = ref(false);

async function loadTodos(page = 1, size = todoSize.value) {
    if (todosLoading.value) return;
    todosLoading.value = true;
    // 先回到列表顶部，避免上一页滚动位置在新页内容较少时被浏览器自动校正，造成视觉跳动
    if (todoListRef.value) todoListRef.value.scrollTop = 0;
    try {
        const res = await http.get(`/todos?page=${page}&size=${size}`);
        if (res.code === 0) {
            dashboard.value.todos = { ...dashboard.value.todos, ...res.data };
        }
    } catch (e) {
        // error handled by interceptor
    } finally {
        await nextTick();
        todosLoading.value = false;
    }
}

function changePage(page) {
    if (page === todos.value.page || todosLoading.value) return;
    loadTodos(page);
}

async function onSignIn() {
    try {
        const res = await http.post('/attendance/sign-in');
        if (res.code === 0) {
            ElMessage.success(res.message || '签到成功');
            await refreshSignInfo();
        } else {
            // 业务失败（无排班/请假/已签到等）：后端以 code+message 返回，必须给出提示
            ElMessage.warning(res.message || '签到失败');
        }
    } catch (e) {
        // handled by interceptor
    }
}

const signOutVisible = ref(false);
const signOutForm = reactive({ returned_cards: 0, returned_keys: 0, is_confirmed: false });

function openSignOut() {
    signOutForm.returned_cards = dashboard.value.sign_info?.returned_cards || 0;
    signOutForm.returned_keys = dashboard.value.sign_info?.returned_keys || 0;
    signOutForm.is_confirmed = false;
    signOutVisible.value = true;
}

async function onSignOut() {
    try {
        const res = await http.post('/attendance/sign-out', signOutForm);
        if (res.code === 0) {
            ElMessage.success(res.message || '签退成功');
            signOutVisible.value = false;
            await refreshSignInfo();
        } else {
            ElMessage.warning(res.message || '签退失败');
        }
    } catch (e) {
        // handled by interceptor
    }
}

/** 完成待办后只刷新快捷入口角标，保留当前待办列表与分页状态。 */
async function refreshQuickEntryCounts() {
    try {
        const res = await http.get('/dashboard');
        if (res.code === 0) {
            dashboard.value.quick_entries = res.data.quick_entries || [];
        }
    } catch (e) {
        // error handled by interceptor
    }
}

async function completeTodo(id) {
    try {
        const res = await http.post(`/todos/${id}/complete`);
        if (res.code === 0) {
            ElMessage.success('完成成功');
            await loadTodos(todos.value.page || 1);
            await refreshQuickEntryCounts();
            centerRefreshToken.value++;
        }
    } catch (e) {
        // handled by interceptor
    }
}

async function completeAll() {
    if (!todos.value.list?.length) return;
    const ids = todos.value.list.filter(t => t.status === 'pending').map(t => t.id);
    if (!ids.length) return;
    try {
        const res = await http.post('/todos/complete-all', { ids });
        if (res.code === 0) {
            ElMessage.success('一键完成成功');
            await loadTodos(todos.value.page || 1);
            await refreshQuickEntryCounts();
            centerRefreshToken.value++;
        }
    } catch (e) {
        // handled by interceptor
    }
}

/** 首屏数据未就绪时隐藏签到/待办区（保留占位高度），避免"先显示未签到、再跳成已签到"的闪动 */
const loaded = ref(false);

onMounted(async () => {
    updateTime();
    timer = setInterval(updateTime, 1000);
    await loadDashboard();
    await loadNotices();
    // /dashboard 的 sign_info 不含打卡窗口字段，首屏再拉一次 /attendance/today 补齐，
    // 否则提示文案与按钮窗口判断会退回默认 15 分钟
    await refreshSignInfo();
    await nextTick();
    // 首屏默认每页 10 条时重新拉取固定 3 条；空列表也请求一次，补齐分页信息
    if ((dashboard.value.todos?.size ?? 10) !== 3 || (dashboard.value.todos?.list?.length ?? 0) === 0) {
        await loadTodos(1, 3);
    }
    loaded.value = true;
});

onUnmounted(() => {
    if (timer) clearInterval(timer);
    window.removeEventListener('resize', onResize);
});
</script>

<style scoped>
.qt-page {
    display: flex; flex-direction: column;
    height: 100%;
    overflow-y: auto;
    overflow-x: hidden;
    scrollbar-gutter: stable;
    padding-right: 2px;
}

/* 快速入口：原型 7 列 */
.qe-grid {
    display: grid;
    grid-template-columns: repeat(7, 1fr);
    gap: 10px;
    margin-bottom: 14px;
    min-height: 82px; /* 数据到位前先占位，避免签到卡被顶下来产生位移 */
}
.qe-card {
    display: flex; flex-direction: column; align-items: center; justify-content: center;
    gap: 8px;
    padding: 16px 6px;
    border: 1px solid var(--border);
    border-radius: 6px;
    cursor: pointer;
    font-size: 13px;
    transition: all .15s;
    background: #fff;
    color: var(--primary);
    min-height: 82px;
}
.qe-card:hover { border-color: var(--primary); background: var(--primary-bg); }
.qe-card span { color: var(--text); }
.qe-card { position: relative; }
.qe-badge {
    position: absolute; top: 6px; right: 6px;
    min-width: 18px; height: 18px; padding: 0 5px;
    display: inline-flex; align-items: center; justify-content: center;
    border-radius: 9px; background: var(--danger, #f56c6c); color: #fff !important;
    font-size: 11px; line-height: 1; font-weight: 600;
}

/* 左右两卡 */
.dashboard-row {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 14px;
    flex: none;
    /* 完整容纳标题、统计、3 条待办及分页，避免第三条被裁切 */
    height: 360px;
    min-height: 360px;
}
.qt-card {
    background: #fff; border: 1px solid var(--border); border-radius: 6px;
    padding: 14px 16px 16px;
    display: flex; flex-direction: column;
    min-height: 0;
    min-width: 0;
    flex: 1;
}
.card-title-row {
    display: flex; align-items: center; justify-content: space-between;
    margin-bottom: 14px;
    flex-shrink: 0;
}
.card-title {
    display: flex; align-items: center; gap: 6px;
    font-size: 15px; font-weight: 600; color: var(--text);
}
.card-date { font-size: 13px; }

/* 签到卡 */
.sign-card {
    justify-content: space-between;
}
.sign-body {
    flex: 1;
    display: flex; align-items: center; justify-content: center;
    gap: 20px;
    min-height: 0;
    padding: 2px 0;
}
.sign-ring {
    width: 92px; height: 92px; border-radius: 50%;
    background: linear-gradient(135deg, #67c23a 0%, #5daf34 100%);
    display: flex; align-items: center; justify-content: center;
    box-shadow: 0 8px 24px rgba(103, 194, 58, 0.32);
    color: #fff;
    flex-shrink: 0;
    transition: transform .2s, box-shadow .2s;
}
.sign-ring:hover { transform: scale(1.03); }
.sign-ring.is-out {
    background: linear-gradient(135deg, #67c23a 0%, #5daf34 100%);
}
.sign-ring.is-in {
    background: linear-gradient(135deg, #67c23a 0%, #5daf34 100%);
}
.ring-time { font-size: 20px; font-weight: 700; letter-spacing: 0; }

.duty-panel {
    display: flex; flex-direction: column; gap: 10px;
    min-width: 80px;
}
.duty-label { font-size: 13px; }
.duty-row { display: flex; align-items: flex-start; gap: 8px; }
.duty-shift { font-size: 12px; white-space: nowrap; line-height: 28px; }
.duty-tags { display: flex; flex-wrap: wrap; gap: 8px; }
.duty-tag {
    display: inline-flex; align-items: center; justify-content: center;
    height: 28px; padding: 0 14px;
    border-radius: 14px;
    background: #ecf5ff; color: var(--primary);
    font-size: 13px;
}

.sign-meta {
    display: flex; align-items: flex-start; justify-content: center;
    gap: 36px;
    margin-bottom: 16px;
    flex-shrink: 0;
}
.meta-item { text-align: center; }
.meta-label { font-size: 12px; margin-bottom: 6px; }
.meta-value {
    font-size: 14px; font-weight: 500; color: var(--text);
    white-space: nowrap;
}
.sign-actual {
    display: flex; justify-content: center; gap: 32px;
    font-size: 13px; color: var(--text-muted);
    margin: -6px 0 10px; line-height: 1.5; flex-shrink: 0;
}
.sign-actual .actual-item b {
    color: var(--text); font-weight: 600; margin-left: 4px;
}
.sign-window-tip {
    font-size: 12px; color: var(--text-muted); text-align: center;
    margin: 0 0 8px; line-height: 1.5;
}
.sign-actions {
    display: flex; gap: 10px; justify-content: center;
    flex-shrink: 0;
}

/* 通知公告卡 */
.notice-list {
    flex: 1;
    min-height: 0;
    overflow-y: auto;
    display: flex;
    flex-direction: column;
    gap: 2px;
}
.notice-summary-row {
    display: flex;
    align-items: flex-start;
    gap: 6px;
    padding: 11px 0;
    border-bottom: 1px solid var(--border-light);
    font-size: 12px;
}
.notice-summary-main {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    line-height: 1.5;
}
.notice-summary-content {
    color: var(--text-muted);
}
.notice-summary-date { flex-shrink: 0; padding-top: 1px; }
.notice-unread-dot {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: #f56c6c;
    flex-shrink: 0;
}
.notice-empty { text-align: center; padding: 48px 0; font-size: 13px; }
/* 公告详情弹窗（与通知公告页同构） */
.nt-detail-banner {
    display: flex; align-items: flex-start; gap: 14px;
    padding: 16px 18px;
    background: linear-gradient(100deg, var(--primary-bg), var(--bg-soft));
    border: 1px solid var(--border); border-radius: 8px;
}
.nt-detail-icon {
    width: 42px; height: 42px; flex-shrink: 0;
    display: inline-flex; align-items: center; justify-content: center;
    border-radius: 10px; background: var(--primary); color: #fff;
}
.nt-detail-banner-main { min-width: 0; flex: 1; }
.nt-detail-title {
    font-size: 18px; font-weight: 600; color: var(--text);
    line-height: 1.5; word-break: break-word;
}
.nt-detail-badges { display: flex; gap: 8px; margin-top: 8px; }
.nt-detail-meta-grid {
    display: grid; grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px 16px; margin-top: 16px;
}
.nt-meta-cell {
    display: flex; align-items: center; gap: 10px; min-width: 0;
    padding: 10px 12px; background: var(--bg-soft);
    border: 1px solid var(--border-light); border-radius: 6px;
}
.nt-meta-k {
    display: inline-flex; align-items: center; gap: 5px;
    flex-shrink: 0; color: var(--text-muted); font-size: 12px;
}
.nt-meta-v {
    min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
    color: var(--text); font-size: 13px; font-weight: 500;
}
.nt-detail-body {
    margin-top: 16px; border: 1px solid var(--border);
    border-radius: 8px; overflow: hidden;
}
.nt-detail-body-hd {
    display: flex; align-items: center; gap: 7px;
    padding: 10px 14px; background: var(--bg-soft);
    border-bottom: 1px solid var(--border);
    font-size: 13px; font-weight: 600; color: var(--text-secondary);
}
.nt-detail-content {
    padding: 16px; min-height: 90px; line-height: 1.9;
    white-space: pre-wrap; word-break: break-word;
    color: var(--text); font-size: 14px;
}

/* 待办卡 */
.todo-stats {
    display: flex; align-items: center;
    border-bottom: 1px solid var(--border);
    margin-bottom: 12px;
    flex-shrink: 0;
}
.todo-stat {
    flex: 1; text-align: center;
    padding: 10px 0 12px;
}
.todo-stat + .todo-stat { border-left: 1px solid var(--border); }
.todo-stat-num { font-size: 22px; font-weight: 600; color: var(--text); line-height: 1.2; }
.todo-stat-num.c-rate { color: var(--danger); }
.todo-stat-label { font-size: 12px; color: var(--text-muted); margin-top: 4px; }

.todo-list {
    flex: 1;
    min-height: 0;
    overflow-y: auto;
    scrollbar-width: none;
    -ms-overflow-style: none;
    display: flex; flex-direction: column;
    gap: 8px;
}
.todo-list::-webkit-scrollbar { display: none; }
.todo-list.is-switching { opacity: .65; }
.empty-tips { padding: 40px 0; text-align: center; font-size: 13px; }
.todo-row {
    display: flex; align-items: center; justify-content: space-between;
    gap: 10px;
    padding: 10px 12px;
    border-radius: 4px;
    border: 1px solid var(--border-light);
    background: #fafbfc;
    flex-shrink: 0;
}
.todo-row.is-done { background: #f4f4f5; border-color: #e9e9eb; }
.todo-main {
    display: flex; align-items: center; gap: 10px;
    flex: 1; min-width: 0;
}
.todo-tag {
    display: inline-flex; align-items: center;
    height: 22px; padding: 0 8px; border-radius: 3px;
    font-size: 12px; color: #fff; flex-shrink: 0;
}
.todo-tag.tag-danger { background: #f56c6c; }
.todo-tag.tag-warning { background: #e6a23c; }
.todo-tag.tag-info { background: #409eff; }
.todo-tag.tag-default { background: #909399; }
.todo-tag.tag-transfer { background: #9b59b6; }
.todo-title {
    font-size: 13px; color: var(--text);
    flex: 1; min-width: 0;
    overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
}
.todo-title.is-link {
    cursor: pointer;
    color: var(--primary);
}
.todo-title.is-link:hover {
    text-decoration: underline;
}
.todo-side {
    display: flex; align-items: center; gap: 10px;
    flex-shrink: 0;
}
.todo-assignee { font-size: 12px; white-space: nowrap; }
.todo-state-done {
    display: inline-flex; align-items: center;
    height: 24px; padding: 0 10px;
    background: #f4f4f5; color: #909399;
    border: 1px solid #e9e9eb; border-radius: 3px;
    font-size: 12px;
}

/* 分页 */
.pagination {
    display: flex; align-items: center; justify-content: space-between;
    margin-top: 12px;
    min-height: 32px;
    flex-shrink: 0;
}
.pg-list { display: flex; gap: 6px; }
.pg-info { font-size: 12px; color: var(--text-muted); }

/* 签退弹窗 */
.signout-tip {
    background: #ecf5ff; color: var(--primary);
    padding: 8px 12px; border-radius: 4px; font-size: 13px; margin-bottom: 14px;
}
.signout-items { display: flex; flex-direction: column; gap: 12px; margin-bottom: 16px; }
.signout-item { display: flex; align-items: center; justify-content: space-between; }
.signout-item-left { display: flex; align-items: center; gap: 12px; }
.signout-item-label { font-weight: 500; }
.signout-item-desc { font-size: 12px; color: var(--text-muted); margin-top: 2px; }
.signout-time { text-align: center; color: var(--text-muted); font-size: 13px; margin-bottom: 16px; }
.signout-confirm { display: flex; justify-content: center; }
</style>
