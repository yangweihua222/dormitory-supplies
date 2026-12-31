<template>
  <div class="qt-page">
    <!-- 左列（未来一周排班 + 收小的签到打卡 + 通知公告）｜中列待办事项｜右列当日工作汇总 -->
    <div class="dashboard-row" :class="{ 'is-loading': !loaded }">
      <div class="dashboard-col">
      <!-- 未来一周排班（从个人中心移入） -->
      <div class="qt-card week-card">
        <div class="card-title-row">
          <span class="card-title"><QtIcon name="calendar" :size="16" /> 未来一周排班</span>
        </div>
        <div class="week-calendar">
          <div v-for="(d, index) in weekSchedules" :key="d.date" class="week-day" :class="{ 'is-today': index === 0 }">
            <div class="week-day-head"><b>{{ d.date.slice(5) }}</b><span>{{ d.weekday }}</span></div>
            <div class="week-day-body">
              <div v-for="s in d.schedules" :key="s.id" class="week-shift-item" :class="{ 'is-leave': s.on_leave }">
                <el-tag :type="s.on_leave ? 'info' : 'success'" size="small">{{ s.on_leave ? '请假' : s.shift_name }}</el-tag>
                <span class="week-shift-time">{{ s.shift_time }}</span>
              </div>
              <span v-if="!d.schedules.length" class="week-rest">休息</span>
            </div>
          </div>
        </div>
      </div>

      <!-- 签到打卡（收小） -->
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
        </div>

        <div v-if="signStatus === '已签到' || signStatus === '已签退'" class="sign-actual">
          <span class="actual-item">实际签到：<b>{{ dashboard.sign_info?.check_in_at && dashboard.sign_info.check_in_at !== '—' ? dashboard.sign_info.check_in_at : '—' }}</b></span>
          <span class="actual-item">实际签退：<b>{{ dashboard.sign_info?.check_out_at && dashboard.sign_info.check_out_at !== '—' ? dashboard.sign_info.check_out_at : '未签退' }}</b></span>
        </div>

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

      <!-- 通知公告（签到打卡下方） -->
      <div class="qt-card notice-card">
        <div class="card-title-row">
          <span class="card-title"><QtIcon name="bell" :size="16" /> 通知公告<span v-if="noticeUnread > 0" class="notice-unread-count" title="未读公告数">未读 {{ noticeUnread }}</span></span>
          <el-button link type="primary" size="small" @click="goNotices">查看全部</el-button>
        </div>
        <div class="notice-list">
          <div v-for="n in notices" :key="n.id" class="notice-summary-row" :class="n.is_read ? 'is-read' : 'is-unread'" @click="openNotice(n)">
            <el-tag v-if="n.is_pinned" size="small" type="warning">置顶</el-tag>
            <div class="notice-summary-main">
              <span class="qt-link notice-summary-title">{{ n.title }}</span><span v-if="n.content_summary" class="notice-summary-content" :title="n.content_summary"> — {{ n.content_summary }}</span>
            </div>
            <span v-if="!n.is_read" class="notice-unread-dot" title="未读" />
            <span class="muted notice-summary-date">{{ n.published_at?.slice(0, 10) }}</span>
          </div>
          <div v-if="!notices.length" class="muted notice-empty">暂无通知公告</div>
        </div>
      </div>
      </div>

      <!-- 待办事项（中列不动） -->
      <div class="qt-card todo-card">
        <div class="card-title-row">
          <span class="card-title"><QtIcon name="list" :size="16" /> 待办事项</span>
          <el-button v-if="todos.list?.some((t) => t.status === 'pending' && t.can_complete)" type="success" size="small" plain @click="completeAll">
            <QtIcon name="check" :size="13" /> 一键完成
          </el-button>
        </div>

        <div class="todo-stats">
          <div class="todo-stat">
            <div class="todo-stat-num">{{ todos.pending || 0 }}</div>
            <div class="todo-stat-label">待完成</div>
          </div>
          <div class="todo-stat">
            <div class="todo-stat-num">{{ todos.done_today || 0 }}</div>
            <div class="todo-stat-label">已完成</div>
          </div>
        </div>

        <div ref="todoListRef" class="todo-list" :class="{ 'is-switching': todosLoading }">
          <div v-if="!todos.list?.length" class="muted empty-tips">暂无待办事项</div>
          <div v-for="t in todos.list" :key="t.id" class="todo-row">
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
              <el-button v-if="t.can_complete" type="success" size="small" @click="completeTodo(t.id)">完成</el-button>
            </div>
          </div>
        </div>

        <div v-show="todos.pages > 1" class="pagination">
          <div class="pg-list">
            <el-button size="small" :disabled="todos.page <= 1" @click="changePage(todos.page - 1)">‹ 上一页</el-button>
            <el-button
              v-for="p in visibleTodoPages" :key="p"
              size="small" :type="todos.page === p ? 'primary' : ''"
              @click="changePage(p)"
            >{{ p }}</el-button>
            <el-button size="small" :disabled="todos.page >= todos.pages" @click="changePage(todos.page + 1)">下一页 ›</el-button>
          </div>
          <span class="pg-info">共 {{ todos.total }} 条</span>
        </div>
      </div>

      <!-- 当日工作汇总（右列：本人、当日、按时间倒序，直接展示汇总数据） -->
      <div class="qt-card today-card">
        <div class="card-title-row">
          <span class="card-title"><QtIcon name="chart" :size="16" /> 当日工作汇总</span>
          <span class="card-date muted">{{ dashboard.date }} {{ dashboard.weekday }}</span>
        </div>
        <div class="today-list">
          <div v-for="(a, i) in todayActivity" :key="i" class="today-row today-row-click" :class="a.is_read ? 'is-read' : 'is-unread'" @click="openActivity(a)">
            <span class="recent-dot" :class="a.is_read ? 'is-read' : 'is-unread'" />
            <span class="today-row-title" :title="a.title">{{ a.title }}</span>
            <span class="muted today-row-time">{{ a.occurred_at?.slice(11) }}</span>
          </div>
          <div v-if="!todayActivity.length" class="muted notice-empty">今日暂无办理记录</div>
        </div>
      </div>

    </div>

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

        <div v-if="currentNotice.attachments?.length" class="nt-detail-body nt-attach-block">
          <div class="nt-detail-body-hd"><QtIcon name="download" :size="15" /> 公告附件（{{ currentNotice.attachments.length }}）</div>
          <div class="nt-attach-list">
            <a v-for="att in currentNotice.attachments" :key="att.id" class="nt-attach-item"
              :href="att.url + '?preview=1'" target="_blank" rel="noopener">
              <QtIcon name="leave" :size="14" />
              <span class="nt-attach-name">{{ att.name }}</span>
              <span class="nt-attach-size">{{ formatSize(att.size) }}</span>
              <QtIcon name="download" :size="14" />
            </a>
          </div>
        </div>
      </template>
      <template #footer><el-button type="primary" @click="noticeVisible = false">关闭</el-button></template>
    </el-dialog>

    <!-- 当日工作汇总详情弹窗 -->
    <el-dialog v-model="activityVisible" title="工作办理详情" width="620px" destroy-on-close class="act-detail-dialog">
      <template v-if="currentActivity">
        <div class="act-detail-head">
          <el-tag size="small" disable-transitions>{{ currentActivity.type_label || '办理记录' }}</el-tag>
          <span class="act-detail-title">{{ currentActivity.title }}</span>
        </div>
        <div class="act-detail-time"><QtIcon name="clock" :size="13" /> 办理时间：{{ currentActivity.occurred_at || '—' }}</div>
        <div v-if="currentActivity.detail?.length" class="act-detail-list">
          <div v-for="(d, idx) in currentActivity.detail" :key="idx" class="act-detail-row">
            <span class="act-detail-k">{{ d.label }}</span>
            <span class="act-detail-v">{{ d.value }}</span>
          </div>
        </div>
        <div v-else class="muted act-detail-empty">暂无更多明细</div>
      </template>
      <template #footer><el-button type="primary" @click="activityVisible = false">关闭</el-button></template>
    </el-dialog>

    <!-- 签退弹窗 -->
    <el-dialog v-model="signOutVisible" title="签退确认" width="460px" :close-on-click-modal="false">
      <div class="signout-tip">请如实确认总卡与钥匙归还情况</div>
      <div class="signout-items">
        <div class="signout-item">
          <div class="signout-item-left">
            <QtIcon name="card" :size="24" />
            <div>
              <div class="signout-item-label">总卡</div>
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
import { computed, nextTick, onActivated, onMounted, onUnmounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { ElMessage } from 'element-plus';
import { useAuthStore } from '../stores/auth';
import QtIcon from '../components/QtIcon.vue';
import http from '../api';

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
    sign_info: {},
    duty_users: [],
    todos: { list: [], pending: 0, done: 0, total: 0, rate: 0 },
});

const todos = computed(() => dashboard.value.todos || { list: [], pending: 0, done: 0, total: 0, rate: 0, page: 1, pages: 1, size: 10 });

/** 待办分页最多显示 5 个页码，当前页居中滑动，避免窄中列下页码过多把「下一页」挤出卡片 */
const visibleTodoPages = computed(() => {
    const total = Number(todos.value.pages) || 1;
    const cur = Number(todos.value.page) || 1;
    const max = 5;
    if (total <= max) return Array.from({ length: total }, (_, i) => i + 1);
    let start = Math.max(1, cur - Math.floor(max / 2));
    start = Math.min(start, total - max + 1);
    return Array.from({ length: max }, (_, i) => start + i);
});

const currentTime = ref('');
const notices = ref([]);
const noticeUnread = ref(0);
const weekSchedules = ref([]);
const todayActivity = ref([]);
const activityVisible = ref(false);
const currentActivity = ref(null);
function openActivity(a) {
    currentActivity.value = a;
    activityVisible.value = true;
    // 点击详情即已读：蓝点由未读转已读（置灰），并持久化到后端（幂等）
    if (a.is_read) return;
    a.is_read = true;
    http.post('/me/activity-read', { todo_id: a.todo_id }).catch(() => {
        a.is_read = false; // 失败回滚，下次进入仍提示未读
    });
}
const noticeVisible = ref(false);
const currentNotice = ref({});
let timer = null;
function updateTime() {
    const now = new Date();
    currentTime.value = now.toTimeString().slice(0, 8);
}

const signStatus = computed(() => {
    const info = dashboard.value.sign_info || {};
    if (info.status) return info.status;
    if (info.check_out_at && info.check_out_at !== '—') return '已签退';
    if (info.check_in_at && info.check_in_at !== '—') return '已签到';
    return '未签到';
});

/** 打卡时间不设限：有排班且未请假、未签到即可签到；签退同理 */
const canSignIn = computed(() => signStatus.value === '未签到');
const canSignOut = computed(() => signStatus.value === '已签到');
const signInLabel = computed(() => {
    const s = signStatus.value;
    if (s === '已签到') return '已签到';
    if (s === '请假') return '请假中';
    if (s === '今日无排班') return '今日无排班';
    return '签到';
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

async function loadDashboard(size) {
    try {
        // 首屏按卡片可视高度一次取足待办，避免 /dashboard 只返 3 条后再二次拉 /todos
        const res = await http.get('/dashboard', { params: { todo_size: size } });
        if (res.code === 0) {
            dashboard.value = res.data;
            // 快捷入口只带部分模块角标，合并而非整体覆盖，保留 /api/me 下发的其他角标（如请假列表）
            auth.pendingCounts = {
                ...auth.pendingCounts,
                ...Object.fromEntries((res.data.quick_entries || []).map((entry) => [entry.key, entry.pending_count || 0])),
            };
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
        if (res.code === 0) {
            notices.value = res.data.notices || [];
            noticeUnread.value = res.data.notice_unread || 0;
            weekSchedules.value = res.data.week_schedules || [];
            todayActivity.value = res.data.today_activity || [];
        }
    } catch (e) {
        // error handled by interceptor
    }
}

function formatSize(bytes) {
    if (bytes === null || bytes === undefined) return '';
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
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

/** 拉取 /attendance/today：只返回数据，不写 dashboard，供首屏并行调用（避免覆盖竞态） */
async function fetchToday() {
    try {
        const res = await http.get('/attendance/today');
        return res.code === 0 ? res.data : null;
    } catch (e) {
        return null;
    }
}

/** 把 /attendance/today 的合格区间字段合并进 sign_info（纯同步，无竞态） */
function applySignInfo(d) {
    if (!d) return;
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
        qualified_check_in_end: d.qualified_check_in_end ?? null,
        qualified_check_out_start: d.qualified_check_out_start ?? null,
    };
}

/**
 * 只刷新签到信息（签到/签退成功后调用）：
 * 不整页 loadDashboard，避免待办列表被重置、签到卡片闪烁
 */
async function refreshSignInfo() {
    applySignInfo(await fetchToday());
}

/** 待办每页条数：按列表可视高度自适应，把撑高的卡片填满；下限 3、上限 20（接口上限） */
const todoSize = ref(3);
const todoListRef = ref(null);
const todosLoading = ref(false);
let todoResizeObserver = null;

/** 单行待办约 44px（padding 20 + tag 22）+ 间距 8px = 52px，预留一行给分页呼吸 */
function calcTodoSize() {
    const el = todoListRef.value;
    if (!el || !el.clientHeight) return todoSize.value;
    return Math.max(3, Math.min(20, Math.floor(el.clientHeight / 52)));
}

/** 尺寸变化（ResizeObserver）时按新高度重算条数并重新拉 /todos */
async function fitTodoSize(force = false) {
    const size = calcTodoSize();
    if (force || size !== todoSize.value) {
        todoSize.value = size;
        await loadTodos(1, size);
    }
}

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

async function completeTodo(id) {
    try {
        const res = await http.post(`/todos/${id}/complete`);
        if (res.code === 0) {
            ElMessage.success('完成成功');
            await loadTodos(todos.value.page || 1);
            // 完成动作会进当日工作汇总，即时刷新 /me/center（today_activity），无需手动刷新页面
            await loadNotices();
            // 角标已移到侧边栏导航，走全局刷新（不影响当前列表与分页）
            await auth.refreshPendingCounts();
        }
    } catch (e) {
        // handled by interceptor
    }
}

async function completeAll() {
    if (!todos.value.list?.length) return;
    const ids = todos.value.list.filter(t => t.status === 'pending' && t.can_complete).map(t => t.id);
    if (!ids.length) return;
    try {
        const res = await http.post('/todos/complete-all', { ids });
        if (res.code === 0) {
            ElMessage.success('一键完成成功');
            await loadTodos(todos.value.page || 1);
            // 同上：即时刷新当日工作汇总
            await loadNotices();
            await auth.refreshPendingCounts();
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
    // 先让骨架 DOM 渲染完，才能按待办卡片可视高度算出每页条数
    await nextTick();
    const size = calcTodoSize();
    todoSize.value = size; // 与 /dashboard 用同一 size，避免 ResizeObserver 首次回调重复请求
    // 首屏三个请求并行发出：/dashboard 一次带回足量待办，/me/center、/attendance/today 同时返回。
    // 不再串行 await 形成瀑布，也不再二次拉 /todos（旧逻辑会先显示 3 条、约 1 秒后才出后面的数据）
    const [, , today] = await Promise.all([
        loadDashboard(size),
        loadNotices(),
        fetchToday(),
    ]);
    // /dashboard 的 sign_info 不含打卡窗口字段，并行完成后同步补齐（纯合并，无覆盖竞态）
    applySignInfo(today);
    // 窗口尺寸变化时重新计算条数，保证不同屏幕都能铺满
    if (todoListRef.value && typeof ResizeObserver !== 'undefined') {
        todoResizeObserver = new ResizeObserver(() => fitTodoSize());
        todoResizeObserver.observe(todoListRef.value);
    }
    loaded.value = true;
});

// keep-alive 缓存页再次激活时静默刷新工作台数据（不重建定时器与 ResizeObserver；首次挂载由 onMounted 加载）
let _qtActivated = false;
onActivated(async () => {
    if (!_qtActivated) { _qtActivated = true; return; }
    const [, , today] = await Promise.all([
        loadDashboard(todoSize.value),
        loadNotices(),
        fetchToday(),
    ]);
    applySignInfo(today);
});

onUnmounted(() => {
    if (timer) clearInterval(timer);
    if (todoResizeObserver) { todoResizeObserver.disconnect(); todoResizeObserver = null; }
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

/* 三列：左列纵向堆叠（排班+收小签到+公告），中列待办，右列当日汇总 */
.dashboard-row {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 14px;
    flex: 1;
    min-height: 360px;
}
.dashboard-col {
    display: flex; flex-direction: column; gap: 12px;
    min-height: 0; min-width: 0;
    overflow-y: auto; scrollbar-width: thin;
}
.dashboard-col > .qt-card { flex: none; }
/* 通知公告：大屏伸展铺满，矮屏保底 220px 不收缩，左列自身滚动，避免标题被挤裁 */
.dashboard-col > .notice-card { flex: 1 0 220px; min-height: 220px; }
.qt-card {
    background: #fff; border: 1px solid var(--border); border-radius: 6px;
    padding: 14px 16px 16px;
    display: flex; flex-direction: column;
    min-height: 0;
    min-width: 0;
    flex: 1;
}
.card-title-row { flex-shrink: 0; }

/* 未来一周排班（自个人中心搬入，按列宽压缩） */
.week-calendar {
    display: grid; grid-template-columns: repeat(7, minmax(0, 1fr));
    border: 1px solid var(--border-light); border-radius: 5px; overflow: hidden;
}
.week-day { min-width: 0; border-right: 1px solid var(--border-light); }
.week-day:last-child { border-right: 0; }
.week-day-head { padding: 6px 1px; text-align: center; background: #f6f8fa; border-bottom: 1px solid var(--border-light); }
.week-day-head b { display: block; font-size: 11px; line-height: 1.4; }
.week-day-head span { display: block; margin-top: 2px; font-size: 10px; color: var(--text-muted); }
.week-day.is-today .week-day-head { background: var(--primary-bg); color: var(--primary); }
.week-day.is-today .week-day-head span { color: var(--primary); }
.week-day-body { min-height: 62px; padding: 5px 2px; }
.week-shift-item { margin-bottom: 5px; text-align: center; }
.week-shift-item:last-child { margin-bottom: 0; }
.week-shift-item .el-tag { max-width: 100%; height: auto; min-height: 18px; padding: 1px 3px; line-height: 1.2; white-space: normal; font-size: 10px; }
.week-shift-time { display: block; margin-top: 3px; font-size: 10px; line-height: 1.2; color: var(--text-muted); word-break: break-all; }
.week-rest { display: block; text-align: center; font-size: 11px; color: var(--text-muted); padding-top: 18px; }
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

/* 签到卡：收小，紧凑排布，把高度让给上方排班与下方公告 */
.sign-card {
    justify-content: flex-start;
    padding: 12px 16px 12px;
}
.sign-card .card-title-row { margin-bottom: 8px; }
.sign-body {
    display: flex; align-items: center; justify-content: center;
    gap: 16px;
    min-height: 0;
    padding: 0;
    flex: none;
    margin-bottom: 10px;
}
.sign-ring {
    width: 68px; height: 68px; border-radius: 50%;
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
.ring-time { font-size: 15px; font-weight: 700; letter-spacing: 0; }

.duty-panel {
    display: flex; flex-direction: column; gap: 6px;
    min-width: 80px;
}
.duty-label { font-size: 12px; }
.duty-row { display: flex; align-items: flex-start; gap: 6px; }
.duty-shift { font-size: 11px; white-space: nowrap; line-height: 24px; }
.duty-tags { display: flex; flex-wrap: wrap; gap: 6px; }
.duty-tag {
    display: inline-flex; align-items: center; justify-content: center;
    height: 24px; padding: 0 10px;
    border-radius: 12px;
    background: #ecf5ff; color: var(--primary);
    font-size: 12px;
}

.sign-meta {
    display: flex; align-items: flex-start; justify-content: center;
    gap: 20px;
    margin-bottom: 10px;
    flex-shrink: 0;
}
.meta-item { text-align: center; }
.meta-label { font-size: 11px; margin-bottom: 3px; }
.meta-value {
    font-size: 13px; font-weight: 500; color: var(--text);
    white-space: nowrap;
}
.sign-actual {
    display: flex; justify-content: center; gap: 24px;
    font-size: 12px; color: var(--text-muted);
    margin: 0 0 8px; line-height: 1.5; flex-shrink: 0;
}
.sign-actual .actual-item b {
    color: var(--text); font-weight: 600; margin-left: 4px;
}
.sign-actions {
    display: flex; gap: 10px; justify-content: center;
    flex-shrink: 0;
}

/* 当日工作汇总（右列）：直接铺开当天汇总数据列表 */
.today-list { flex: 1; min-height: 0; overflow-y: auto; display: flex; flex-direction: column; }
.today-row {
    display: flex; align-items: center; gap: 10px;
    padding: 12px 0; border-bottom: 1px solid var(--border-light); font-size: 13px;
}
.today-row:last-child { border-bottom: 0; }
.recent-dot { width: 6px; height: 6px; border-radius: 50%; flex-shrink: 0; }
/* 已读/未读区分：未读=蓝点+标题加粗，已读=灰点+标题置灰（点击详情即已读） */
.recent-dot.is-unread { background: var(--primary); }
.recent-dot.is-read { background: var(--border, #c0c4cc); }
.today-row.is-unread .today-row-title { font-weight: 600; }
.today-row.is-read .today-row-title { color: var(--text-muted); font-weight: 400; }
.today-row-title { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: var(--text); }
.today-row-time { flex-shrink: 0; font-size: 11px; }
.today-row-click { cursor: pointer; transition: background .15s; }
.today-row-click:hover { background: var(--bg-soft); }
.act-detail-head { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.act-detail-title { font-size: 15px; font-weight: 600; color: var(--text); word-break: break-word; }
.act-detail-time { display: flex; align-items: center; gap: 5px; margin-top: 10px; font-size: 12px; color: var(--text-muted); }
.act-detail-list { margin-top: 14px; border: 1px solid var(--border); border-radius: 8px; overflow: hidden; }
.act-detail-row { display: flex; gap: 12px; padding: 10px 14px; border-bottom: 1px solid var(--border-light); font-size: 13px; }
.act-detail-row:last-child { border-bottom: 0; }
.act-detail-k { flex-shrink: 0; width: 76px; color: var(--text-muted); }
.act-detail-v { flex: 1; min-width: 0; color: var(--text); white-space: pre-wrap; word-break: break-word; }
.act-detail-empty { padding: 20px 0; text-align: center; font-size: 13px; }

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
    padding: 11px 8px;
    margin: 0 -8px;
    border-radius: 4px;
    border-bottom: 1px solid var(--border-light);
    font-size: 12px;
    cursor: pointer;
    transition: background-color .15s;
}
.notice-summary-row:hover { background: var(--primary-bg); }
/* 已读/未读区分：未读标题加粗强调，已读整体置灰 */
.notice-summary-row.is-unread .notice-summary-title { font-weight: 600; }
.notice-summary-row.is-read .notice-summary-title { color: var(--text-muted); font-weight: 400; }
.notice-summary-row.is-read .notice-summary-content { color: var(--text-disabled, #b0b0b0); }
/* 标题旁未读数徽标 */
.notice-unread-count {
    background: #f56c6c;
    color: #fff;
    font-size: 11px;
    line-height: 1;
    padding: 3px 8px;
    border-radius: 9px;
    flex-shrink: 0;
}
.notice-summary-main {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    display: -webkit-box;
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 2;
    line-height: 1.6;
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
.nt-attach-block { margin-top: 14px; }
.nt-attach-list { display: flex; flex-direction: column; gap: 6px; }
.nt-attach-item {
    display: flex; align-items: center; gap: 8px;
    padding: 8px 12px; border: 1px solid var(--border-light); border-radius: 6px;
    background: var(--bg-soft); font-size: 13px; color: var(--text); text-decoration: none;
}
a.nt-attach-item:hover { border-color: var(--primary); color: var(--primary); }
.nt-attach-name { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.nt-attach-size { flex-shrink: 0; font-size: 12px; color: var(--text-muted); }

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

/* 分页：窄中列下允许换行，统计文字不被挤压，按钮收紧间距避免溢出 */
.pagination {
    display: flex; align-items: center; justify-content: center;
    flex-wrap: wrap; gap: 6px 8px;
    margin-top: 12px;
    min-height: 32px;
    flex-shrink: 0;
}
.pg-list { display: flex; flex-wrap: wrap; justify-content: center; gap: 4px; }
/* 清除 el-button 默认左外边距（flex gap 已负责间距） */
.pg-list .el-button + .el-button { margin-left: 0; }
.pg-list .el-button { padding: 5px 8px; }
.pg-info { font-size: 12px; color: var(--text-muted); flex-shrink: 0; white-space: nowrap; }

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
