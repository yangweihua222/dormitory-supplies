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

    <!-- 右栏：今日日志（固定当天，无日期筛选） -->
    <div class="dl-right">
    <div class="dl-list-head">
      <span class="dl-card-title">今日日志</span>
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
        <el-table-column label="操作" width="180" class-name="dl-op-col">
          <template #default="{ row }">
            <a class="qt-link" @click="openEdit(row)"><QtIcon name="edit" :size="13" /> 编辑</a>
            <a class="qt-link danger" @click="onDelete(row)"><QtIcon name="trash" :size="13" /> 删除</a>
            <a v-if="row.can_handover" class="qt-link" @click="onHandover(row)">
              <QtIcon name="refresh" :size="13" /> 交接
            </a>
            <a v-else class="qt-link muted" :title="handoverTip(row)">
              <QtIcon name="refresh" :size="13" /> 交接
            </a>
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
            date: today,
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

/** 交接按钮置灰时的原因提示 */
function handoverTip(row) {
    if (row.status === 'done') return '该日志已完成，无需交接';
    if (row.handoff_done) {
        const at = row.handed_over_at ? row.handed_over_at.slice(5, 16) : '—';
        return `已于 ${at} 交接给 ${row.handover_to || '次日值班人'}，等待其确认，无需重复交接`;
    }
    return '只有日志创建人或管理员可以交接';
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
    await ElMessageBox.confirm(`确定交接 ${row.log_date} ${row.category_label} 的日志吗？交接后将通知次日值班人。`, '交接确认', { type: 'info' });
    const res = await dutyLogApi.handover(row.id);
    ElMessage.success(res.message || '交接完成');
    load(query.page);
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
.dl-fields {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 4px 18px;
    line-height: 1.8;
}
.dl-kv {
    display: flex;
    align-items: baseline;
    min-width: 0;
    font-size: 12px;
}
/* 长文本/图片字段独占整行，避免与短字段挤在一起看不清 */
.dl-kv-wide {
    grid-column: 1 / -1;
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
</style>
