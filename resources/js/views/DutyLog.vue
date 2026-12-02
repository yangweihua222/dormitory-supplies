<template>
  <div class="qt-page dl-split-page">
    <!-- 左栏：常驻新增表单卡片 -->
    <div class="qt-card dl-create-card">
      <div class="dl-card-head">
        <span class="dl-card-title">新增日志</span>
        <span class="dl-card-tip">记录今天的接待 / 异常 / 保障情况</span>
      </div>
      <DutyLogForm ref="createFormRef" v-model="createForm" :categories="categories" :users="users" />
      <div class="dl-create-actions">
        <el-button type="primary" :loading="createSaving" @click="onCreate">
          <QtIcon name="plus" :size="13" />&nbsp;保存日志
        </el-button>
        <el-button @click="resetCreateForm">重 置</el-button>
      </div>
    </div>

    <!-- 右栏：今日创建 + 交接过来的（来源标签区分） -->
    <div class="dl-right">
    <div class="dl-list-head">
      <span class="dl-card-title">值班日志</span>
      <span class="dl-card-tip">{{ today }} · 共 {{ total }} 条</span>
      <div class="qt-filter" style="margin-left:auto;">
        <span class="qt-filter-label">分类</span>
        <el-select v-model="query.category" placeholder="全部分类" clearable style="width:150px"
          @change="load(1)">
          <el-option v-for="(meta, key) in categories" :key="key" :label="meta.label" :value="key" />
        </el-select>
      </div>
    </div>

    <div class="qt-table-wrap">
      <el-table :data="rows" v-loading="loading" style="width:100%" :row-class-name="rowClass">
        <el-table-column label="分类" width="70">
          <template #default="{ row }">
            <el-tag type="primary" disable-transitions>{{ row.category_label }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="来源" width="86">
          <template #default="{ row }">
            <el-tag :type="sourceTagType(row)" disable-transitions size="small">{{ sourceLabel(row) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="详情" min-width="150">
          <template #default="{ row }">
            <el-popover placement="top-start" :width="480" trigger="hover" popper-class="dl-detail-pop">
              <template #reference>
                <div class="dl-summary">{{ detailSummary(row) }}</div>
              </template>
              <div class="dl-fields">
                <span v-for="f in row.fields" :key="f.label" class="dl-kv" :class="fieldBlockClass(f)">
                  <span class="dl-k">{{ f.label }}</span>
                  <template v-if="f.images && f.images.length">
                    <el-image v-for="(u, i) in f.images" :key="u" :src="u"
                      :preview-src-list="f.images" :initial-index="i"
                      fit="cover" class="dl-thumb" hide-on-click-modal preview-teleported />
                  </template>
                  <span v-else class="dl-v" :class="{ 'dl-v-empty': !f.value }">{{ f.value || '—' }}</span>
                </span>
              </div>
            </el-popover>
          </template>
        </el-table-column>
        <el-table-column prop="creator" label="创建人" width="100" />
        <el-table-column label="状态" width="80">
          <template #default="{ row }">
            <el-tag :type="statusTagType(row.status_label)" disable-transitions>{{ row.status_label }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="created_at" label="创建时间" width="140" />
        <el-table-column label="操作" width="256" class-name="dl-op-col">
          <template #default="{ row }">
            <div class="op-row">
              <a class="qt-link" @click="openDetail(row)"><QtIcon name="eye" :size="13" /> 详情</a>
              <a class="qt-link" @click="openEdit(row)"><QtIcon name="edit" :size="13" /> 编辑</a>
              <a class="qt-link danger" @click="onDelete(row)"><QtIcon name="trash" :size="13" /> 删除</a>
              <a v-if="row.can_handover" class="qt-link" @click="onHandover(row)">
                <QtIcon name="refresh" :size="13" /> 交接
              </a>
              <a v-else-if="row.can_continue" class="qt-link" @click="onContinue(row)">
                <QtIcon name="refresh" :size="13" /> 继续交接
              </a>
              <a v-else class="qt-link muted" :title="handoverTip(row)">
                <QtIcon name="refresh" :size="13" /> 交接
              </a>
            </div>
          </template>
        </el-table-column>
        <template #empty><el-empty description="今天还没有日志" /></template>
      </el-table>

      <div style="display:flex;justify-content:flex-end;margin-top:10px;">
        <el-pagination background layout="total, prev, pager, next" :total="total"
          :page-size="query.pageSize" :current-page="query.page"
          @current-change="(p) => load(p)" />
      </div>
    </div>
    </div>

    <!-- 编辑弹窗（保留弹窗编辑，共用同一套表单组件） -->
    <el-dialog v-model="dialog.visible" title="编辑日志" width="860px"
      :close-on-click-modal="false" destroy-on-close>
      <DutyLogForm ref="editFormRef" v-model="editForm" :categories="categories" :users="users" />
      <template #footer>
        <el-button @click="dialog.visible = false">取 消</el-button>
        <el-button type="primary" :loading="dialog.saving" @click="onSave">保 存</el-button>
      </template>
    </el-dialog>

    <!-- 详情弹窗：完整信息 + 交接链路时间线 + 操作 -->
    <el-dialog v-model="detailDialog.visible" title="值班日志详情" width="720px"
      :close-on-click-modal="false" destroy-on-close>
      <div v-loading="detailDialog.loading">
        <div class="dd-head">
          <span class="dl-card-title">{{ detail.log_date }} · {{ detail.category_label }}</span>
          <el-tag :type="statusTagType(detail.status_label)" disable-transitions>{{ detail.status_label }}</el-tag>
          <el-tag v-if="detail.is_overdue" type="danger" size="small" disable-transitions>交接超时</el-tag>
        </div>
        <div class="dd-meta">创建人：{{ detail.creator || '—' }} ｜ 创建时间：{{ detail.created_at || '—' }} ｜ 来源：{{ detail.handover_count ? `${detail.handover_count} 次交接` : '未交接' }}</div>

        <el-divider content-position="left">日志信息</el-divider>
        <div class="dl-fields dd-fields">
          <span v-for="f in detail.fields" :key="f.label" class="dl-kv" :class="fieldBlockClass(f)">
            <span class="dl-k">{{ f.label }}</span>
            <template v-if="f.images && f.images.length">
              <el-image v-for="(u, i) in f.images" :key="u" :src="u"
                :preview-src-list="f.images" :initial-index="i"
                fit="cover" class="dl-thumb" hide-on-click-modal preview-teleported />
            </template>
            <span v-else class="dl-v" :class="{ 'dl-v-empty': !f.value }">{{ f.value || '—' }}</span>
          </span>
        </div>

        <el-divider content-position="left">交接链路</el-divider>
        <el-timeline v-if="detail.timeline && detail.timeline.length">
          <el-timeline-item v-for="t in detail.timeline" :key="t.seq"
            :timestamp="t.at" placement="top"
            :color="t.phase === '待处理' ? '#409eff' : (t.phase === '已完成' ? '#67c23a' : '#909399')">
            <div class="dd-timeline-item">
              <span class="dd-seq">第 {{ t.seq }} 次交接</span>
              <span>{{ t.from || '—' }} → {{ t.to || '—' }}</span>
              <el-tag size="small" :type="t.phase === '已完成' ? 'success' : (t.phase === '待处理' ? 'primary' : 'info')"
                disable-transitions>{{ t.phase }}</el-tag>
            </div>
            <div v-if="t.note" class="dd-note">派单依据：{{ t.note }}</div>
          </el-timeline-item>
        </el-timeline>
        <el-empty v-else description="暂无交接记录" :image-size="60" />
        <div v-if="detail.is_overdue" class="dd-overdue-tip">首次交接于 {{ detail.first_handover_at }}，已超过 5 天仍未完成{{ detail.overdue_reminded ? '（已提醒管理员）' : '' }}。</div>
      </div>
      <template #footer>
        <el-button @click="detailDialog.visible = false">关 闭</el-button>
        <el-button v-if="detail.can_handover" type="primary" :loading="detailDialog.busy" @click="onHandover(detail)">发起交接</el-button>
        <el-button v-if="detail.can_continue" type="warning" :loading="detailDialog.busy" @click="onContinue(detail)">继续交接</el-button>
        <el-button v-if="detail.can_complete" type="success" :loading="detailDialog.busy" @click="onComplete(detail)">完成</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { useRoute } from 'vue-router';
import { ElMessage, ElMessageBox } from 'element-plus';
import { dutyLogApi } from '../api/dutyLog';
import http from '../api';
import QtIcon from '../components/QtIcon.vue';
import DutyLogForm from './DutyLogForm.vue';

const route = useRoute();
// 从待办点进来时高亮定位到那条日志（/dutylog?focus=ID）
const focusId = ref(route.query.focus ? Number(route.query.focus) : null);
const rows = ref([]);
const total = ref(0);
const loading = ref(false);
const users = ref([]);
const categories = ref({});
const query = reactive({ category: '', page: 1, pageSize: 10 });

// 固定当天（本地日期，不用 toISOString 以免时区跨天）
const today = (() => {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
})();

function createEmptyForm() {
    return { log_date: today, status: 'pending', category: 'reception', detail: {} };
}
const createForm = reactive(createEmptyForm());
const editForm = reactive(createEmptyForm());
const createFormRef = ref();
const editFormRef = ref();
const createSaving = ref(false);
const dialog = reactive({ visible: false, saving: false, editId: null });
// 详情弹窗
const detailDialog = reactive({ visible: false, loading: false, busy: false, id: null });
const detail = reactive({});

function emptyDetail(category) {
    const detail = {};
    const meta = categories.value[category]?.fields || {};
    Object.keys(meta).forEach((k) => {
        detail[k] = meta[k]?.type === 'images' ? [] : null;
    });
    return detail;
}

function resetCreateForm() {
    Object.assign(createForm, createEmptyForm());
    createForm.detail = emptyDetail(createForm.category);
    createFormRef.value?.clearValidate();
}

async function load(page = 1) {
    query.page = page;
    loading.value = true;
    try {
        const res = await dutyLogApi.list({
            page: query.page,
            pageSize: query.pageSize,
            view: 'dashboard', // 今日创建 + 交接过来的（后端过滤），不按身份限制
            category: query.category || undefined,
        });
        rows.value = res.data.list || [];
        total.value = res.data.total || 0;
    } finally {
        loading.value = false;
    }
}

function rowClass({ row }) {
    return focusId.value && row.id === focusId.value ? 'row-focus' : '';
}

function statusTagType(label) {
    if (label === '已完成') return 'success';
    if (label === '已交接') return 'info';
    return 'warning';
}

/** 列表详情压成一行摘要：只取有值的字段，用 · 连接，悬停看完整 */
function detailSummary(row) {
    const parts = (row.fields || [])
        .filter((f) => f.value)
        .map((f) => `${f.label}：${f.value}`);
    return parts.length ? parts.join(' · ') : '—';
}

/** 长文本与图片整行展示，短字段两列对齐 */
function fieldBlockClass(f) {
    if (f.images && f.images.length) return 'dl-kv-wide';
    const long = ['事项内容', '事件描述', '处置情况', '进度情况'].includes(f.label);
    return long ? 'dl-kv-wide' : '';
}

/** 来源标签：今日创建 / 交接过来的（后端 source 字段：today / incoming） */
function sourceLabel(row) {
    if (row.source) return row.source === 'incoming' ? '交接过来' : '今日';
    return row.log_date === today ? '今日' : '交接过来';
}
function sourceTagType(row) {
    if (row.source) return row.source === 'incoming' ? 'warning' : 'primary';
    return row.log_date === today ? 'primary' : 'warning';
}

/** 交接按钮置灰时的原因提示 */
function handoverTip(row) {
    if (row.status === 'done') return '该日志已完成';
    if (row.handoff_done && !row.can_continue) {
        const at = row.handed_over_at ? row.handed_over_at.slice(5, 16) : '—';
        return `已于 ${at} 交接给 ${row.handover_to || '次日值班人'}，仅当前接收人可继续交接或完成`;
    }
    return '只有日志创建人、当班人或管理员可以交接';
}

async function loadOptions() {
    const [userRes, schemaRes] = await Promise.all([
        http.get('/users/options'),
        dutyLogApi.schema(),
    ]);
    users.value = userRes.data || [];
    categories.value = schemaRes.data || {};
    resetCreateForm();
}

/** 校验失败弹顶部汇总提示（表单已隐藏字段红字），返回是否通过 */
async function validateWithTip(formRef) {
    try {
        await formRef.value.validate();
        return true;
    } catch (fields) {
        const msgs = fields && typeof fields === 'object'
            ? Object.values(fields).flat().map((e) => e?.message).filter(Boolean)
            : [];
        ElMessage.warning(msgs.length ? `请完善：${msgs.join('、')}` : '请填写完整必填项');
        return false;
    }
}

async function onCreate() {
    if (! await validateWithTip(createFormRef)) return;
    createSaving.value = true;
    try {
        await dutyLogApi.store({
            log_date: createForm.log_date,
            status: createForm.status,
            category: createForm.category,
            detail: createForm.detail,
        });
        ElMessage.success('已添加');
        resetCreateForm();
        load(1);
    } finally {
        createSaving.value = false;
    }
}

function openEdit(row) {
    dialog.editId = row.id;
    Object.assign(editForm, {
        log_date: row.log_date,
        status: row.status,
        category: row.category,
    });
    const detail = {};
    const meta = categories.value[row.category]?.fields || {};
    Object.keys(meta).forEach((k) => {
        const isImages = meta[k]?.type === 'images';
        detail[k] = isImages ? (Array.isArray(row.detail?.[k]) ? [...row.detail[k]] : []) : (row.detail?.[k] ?? null);
    });
    editForm.detail = detail;
    dialog.visible = true;
}

async function onSave() {
    if (! await validateWithTip(editFormRef)) return;
    dialog.saving = true;
    try {
        await dutyLogApi.update(dialog.editId, {
            log_date: editForm.log_date,
            status: editForm.status,
            category: editForm.category,
            detail: editForm.detail,
        });
        ElMessage.success('已保存');
        dialog.visible = false;
        load(query.page);
    } finally {
        dialog.saving = false;
    }
}

async function onDelete(row) {
    await ElMessageBox.confirm(`确定删除 ${row.log_date} ${row.category_label} 的日志吗？`, '提示', { type: 'warning' });
    await dutyLogApi.destroy(row.id);
    ElMessage.success('已删除');
    load(query.page);
}

async function onHandover(row) {
    await ElMessageBox.confirm(`确定交接 ${row.log_date} ${row.category_label} 的日志吗？交接后将按班次顺延给下一班值班人。`, '交接确认', { type: 'info' });
    const res = await dutyLogApi.handover(row.id);
    ElMessage.success(res.message || '交接完成');
    await afterHandoverChange(row.id);
}

async function onContinue(row) {
    await ElMessageBox.confirm(`确定把 ${row.log_date} 的日志继续交接给下一班吗？`, '继续交接确认', { type: 'info' });
    detailDialog.busy = true;
    try {
        const res = await dutyLogApi.continueHandover(row.id);
        ElMessage.success(res.message || '已继续交接');
        await afterHandoverChange(row.id);
    } finally {
        detailDialog.busy = false;
    }
}

async function onComplete(row) {
    if (! row.current_todo_id) {
        ElMessage.warning('未找到对应的交接待办');
        return;
    }
    await ElMessageBox.confirm('确定标记为已完成吗？完成后该交接流程结束。', '完成确认', { type: 'info' });
    detailDialog.busy = true;
    try {
        await http.post(`/todos/${row.current_todo_id}/complete`);
        ElMessage.success('已完成');
        detailDialog.visible = false;
        load(query.page);
    } finally {
        detailDialog.busy = false;
    }
}

/** 交接动作后：刷新详情（若开着）+ 刷新列表 */
async function afterHandoverChange(id) {
    if (detailDialog.visible) {
        await openDetail({ id });
    }
    load(query.page);
}

async function openDetail(row) {
    detailDialog.id = row.id;
    detailDialog.visible = true;
    detailDialog.loading = true;
    try {
        const res = await dutyLogApi.detail(row.id);
        Object.assign(detail, res.data || {});
    } finally {
        detailDialog.loading = false;
    }
}

onMounted(() => {
    loadOptions().then(() => load());
});
</script>

<style scoped>
/* ===== 左右分栏：左表单 / 右今日列表，一屏并排 ===== */
.dl-split-page {
    flex-direction: row;
    align-items: stretch;
    gap: 14px;
}
/* 覆盖全局 .qt-page > * { flex-shrink:0 }，让两栏各自占宽 */
.dl-split-page > .dl-create-card {
    flex: 0 0 40%;
    width: 40%;
    min-width: 400px;
    margin-bottom: 0;
    align-self: flex-start;
}
.dl-split-page > .dl-right {
    flex: 1 1 auto;
    min-width: 0;
    display: flex;
    flex-direction: column;
}
/* 右栏表格卡片撑满到底部，表格本体填满卡片 */
.dl-right .qt-table-wrap {
    flex: 1 1 auto;
    min-height: 0;
}
/* 操作列三个按钮排成一行：编辑 删除 交接 */
.dl-right :deep(.el-table .cell) {
    line-height: 1.6;
}
.dl-right :deep(.dl-op-col .cell) {
    white-space: nowrap;
}
.dl-right :deep(.dl-op-col .qt-link) {
    margin-right: 8px;
}

.dl-create-card {
    padding: 16px 20px 8px;
}
.dl-card-head {
    display: flex;
    align-items: baseline;
    gap: 12px;
    padding-bottom: 10px;
    margin-bottom: 6px;
    border-bottom: 1px solid #ebeef5;
}
.dl-card-title {
    font-size: 15px;
    font-weight: 600;
    color: #303133;
}
.dl-card-tip {
    font-size: 12px;
    color: #909399;
}
.dl-create-actions {
    display: flex;
    justify-content: flex-start;
    gap: 10px;
    padding: 4px 0 4px 168px;
}
.dl-list-head {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-bottom: 10px;
}
/* 左栏表单改单列，适配半宽；长标签允许折行 */
.dl-create-card :deep(.el-row > .el-col) {
    flex: 0 0 100%;
    max-width: 100%;
}
.dl-create-card :deep(.form-grid-2) {
    grid-template-columns: 1fr;
    min-height: 0;
    row-gap: 0;
}
.dl-create-card :deep(.form-grid-2 .el-form-item__label) {
    white-space: normal;
}
.dl-summary {
    font-size: 12px;
    color: #606266;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    cursor: help;
}
/* 操作按钮强制一排，不换行 */
.op-row {
    display: flex;
    align-items: center;
    gap: 10px;
    white-space: nowrap;
}
.op-row .qt-link {
    margin-right: 0;
}

/* 字段排布：按内容宽度紧凑排列，短字段一行尽量多放，不留大片空白 */
.dl-fields {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    gap: 0 22px;
    line-height: 1.7;
}
.dl-kv {
    display: inline-flex;
    align-items: baseline;
    max-width: 100%;
    font-size: 12px;
}
/* 长文本/图片字段独占整行，避免与短字段挤在一起看不清 */
.dl-kv-wide {
    flex: 1 1 100%;
    align-items: flex-start;
}
.dl-k {
    flex: none;
    color: #909399;
    margin-right: 6px;
}
.dl-k::after {
    content: '：';
}
.dl-v {
    color: #303133;
    word-break: break-word;
    white-space: pre-wrap;
}
.dl-v-empty {
    color: #c0c4cc;
}
.dl-thumb {
    width: 34px;
    height: 34px;
    border-radius: 4px;
    border: 1px solid #e4e7ed;
    margin-right: 4px;
    vertical-align: middle;
    cursor: pointer;
}
/* 从待办跳转定位的行高亮 */
:deep(.row-focus) > td {
    background: #e6f4ff !important;
}
/* 详情弹窗 */
.dd-head {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 6px;
}
.dd-meta {
    font-size: 12px;
    color: #909399;
}
.dd-fields {
    grid-template-columns: 1fr 1fr;
}
.dd-timeline-item {
    display: flex;
    align-items: center;
    gap: 12px;
    font-size: 13px;
    color: #303133;
}
.dd-seq {
    font-weight: 500;
    color: #409eff;
}
.dd-note {
    margin-top: 4px;
    font-size: 12px;
    color: #909399;
}
.dd-overdue-tip {
    margin-top: 12px;
    padding: 8px 12px;
    font-size: 12px;
    color: #c45656;
    background: #fef0f0;
    border-radius: 4px;
}
</style>
