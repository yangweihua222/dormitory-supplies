<template>
  <div class="qt-page">
    <!-- 筛选条：日期 + 分类 + 创建人 + 查询 -->
    <div class="qt-filter-bar">
      <div class="qt-filter">
        <span class="qt-filter-label">日期</span>
        <el-date-picker v-model="query.date" type="date" placeholder="选择日期"
          value-format="YYYY-MM-DD" clearable style="width:180px" />
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">分类</span>
        <el-select v-model="query.category" placeholder="全部分类" clearable style="width:150px">
          <el-option v-for="(meta, key) in categories" :key="key" :label="meta.label" :value="key" />
        </el-select>
      </div>
      <!-- 创建人筛选：工作人员列表范围固定为本人，筛选无意义，不对其显示 -->
      <div v-if="!isStaff" class="qt-filter">
        <span class="qt-filter-label">创建人</span>
        <el-select v-model="query.creator_id" placeholder="全部创建人" clearable filterable style="width:150px">
          <el-option v-for="u in creators" :key="u.id" :label="u.username" :value="u.id" />
        </el-select>
      </div>
      <el-button type="primary" @click="search"><QtIcon name="search" :size="13" />&nbsp;查询</el-button>
    </div>

    <!-- 全量列表 -->
    <div class="qt-table-wrap">
      <el-table :data="rows" v-loading="loading" style="width:100%" :row-class-name="rowClass">
        <el-table-column type="index" label="序号" width="70" :index="(i) => (query.page - 1) * query.pageSize + i + 1" />
        <el-table-column prop="log_date" label="日期" width="110" />
        <el-table-column label="分类" width="100">
          <template #default="{ row }">
            <el-tag type="primary" disable-transitions>{{ row.category_label }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="分类字段详情" min-width="480">
          <template #default="{ row }">
            <el-popover placement="top-start" :width="560" trigger="hover" popper-class="dl-detail-pop">
              <template #reference>
                <div class="dl-summary">{{ detailSummary(row) }}</div>
              </template>
              <div class="dl-fields">
                <span v-for="f in row.fields" :key="f.label" class="dl-kv" :class="fieldBlockClass(f)">
                  <span class="dl-k">{{ f.label }}</span>
                  <span class="dl-v-wrap">
                    <template v-if="f.images && f.images.length">
                      <el-image v-for="(u, i) in f.images" :key="u" :src="u"
                        :preview-src-list="f.images" :initial-index="i"
                        fit="cover" class="dl-thumb" hide-on-click-modal preview-teleported />
                    </template>
                    <span v-else class="dl-v" :class="{ 'dl-v-empty': !f.value }">{{ f.value || '—' }}</span>
                  </span>
                </span>
              </div>
            </el-popover>
          </template>
        </el-table-column>
        <el-table-column prop="creator" label="创建人" width="100" />
        <el-table-column label="状态" width="100">
          <template #default="{ row }">
            <el-tag :type="statusTagType(row.status_label)" disable-transitions>{{ row.status_label }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="created_at" label="创建时间" width="160" />
        <el-table-column prop="updated_at" label="修改时间" width="160" />
        <el-table-column :label="auth.isAdmin ? '操作' : '查看'" width="176" fixed="right" class-name="op-col">
          <template #default="{ row }">
            <div class="op-row">
              <a class="qt-link" @click="openDetail(row)"><QtIcon name="eye" :size="13" /> 详情</a>
              <template v-if="auth.isAdmin">
                <a class="qt-link" @click="openEdit(row)"><QtIcon name="edit" :size="13" /> 编辑</a>
                <a class="qt-link danger" @click="onDelete(row)"><QtIcon name="trash" :size="13" /> 删除</a>
              </template>
            </div>
          </template>
        </el-table-column>
        <template #empty><el-empty description="暂无日志" /></template>
      </el-table>

      <div style="display:flex;justify-content:flex-end;margin-top:14px;">
        <el-pagination background layout="total, sizes, prev, pager, next" :page-sizes="[10, 15, 20, 30]" :total="total"
          :page-size="query.pageSize" :current-page="query.page"
          @size-change="(size) => { query.pageSize = size; query.page = 1; load(1); }" @current-change="(p) => load(p)" />
      </div>
    </div>

    <!-- 编辑弹窗（复用同一套表单组件） -->
    <el-dialog v-model="dialog.visible" title="编辑日志" width="860px"
      :close-on-click-modal="false" destroy-on-close>
      <DutyLogForm ref="editFormRef" v-model="editForm" :categories="categories" :users="users" />
      <template #footer>
        <el-button @click="dialog.visible = false">取 消</el-button>
        <el-button type="primary" :loading="dialog.saving" @click="onSave">保 存</el-button>
      </template>
    </el-dialog>

    <!-- 详情弹窗（只读；交接操作统一在值班日志页处理） -->
    <el-dialog v-model="detailDialog.visible" title="值班日志详情" width="720px" destroy-on-close>
      <div v-loading="detailDialog.loading">
        <div class="dd-hero">
          <div class="dd-hero-main">
            <span class="dd-date">{{ detail.log_date }}</span>
            <el-tag type="primary" disable-transitions>{{ detail.category_label }}</el-tag>
            <el-tag :type="statusTagType(detail.status_label)" disable-transitions>{{ detail.status_label }}</el-tag>
            <el-tag v-if="detail.is_overdue" type="danger" size="small" disable-transitions>交接超时</el-tag>
          </div>
          <div class="dd-hero-meta">
            <span>创建人 {{ detail.creator || '—' }}</span>
            <i></i>
            <span>{{ detail.created_at || '—' }}</span>
            <i></i>
            <span>{{ detail.handover_count ? `${detail.handover_count} 次交接` : '未交接' }}</span>
          </div>
        </div>

        <div class="dd-section">
          <div class="dd-section-title"><span class="dd-bar"></span>日志信息</div>
          <el-descriptions class="dd-desc" :column="2" border size="small">
            <el-descriptions-item v-for="f in detail.fields" :key="f.label"
              :label="f.label" :span="fieldSpan(f)">
              <template v-if="f.images && f.images.length">
                <el-image v-for="(u, i) in f.images" :key="u" :src="u"
                  :preview-src-list="f.images" :initial-index="i"
                  fit="cover" class="dl-thumb" hide-on-click-modal preview-teleported />
              </template>
              <span v-else class="dd-val" :class="{ 'dl-v-empty': !f.value }">{{ f.value || '—' }}</span>
            </el-descriptions-item>
          </el-descriptions>
        </div>

        <div class="dd-section">
          <div class="dd-section-title">
            <span class="dd-bar"></span>交接链路
            <span v-if="detail.handover_count" class="dd-section-sub">共 {{ detail.handover_count }} 次</span>
          </div>
          <el-timeline v-if="detail.timeline && detail.timeline.length">
            <el-timeline-item v-for="t in detail.timeline" :key="t.seq" :timestamp="t.at" placement="top"
              :color="t.phase === '待处理' ? '#409eff' : (t.phase === '已完成' ? '#67c23a' : '#c0c4cc')">
              <div class="dd-timeline-item">
                <span class="dd-seq">第 {{ t.seq }} 次交接</span>
                <span class="dd-route">{{ t.from || '—' }}<span class="dd-arrow">→</span>{{ t.to || '—' }}</span>
                <el-tag size="small" :type="t.phase === '已完成' ? 'success' : (t.phase === '待处理' ? 'primary' : 'info')"
                  disable-transitions>{{ t.phase }}</el-tag>
              </div>
              <div v-if="t.note" class="dd-note">派单依据：{{ t.note }}</div>
            </el-timeline-item>
          </el-timeline>
          <el-empty v-else description="暂无交接记录" :image-size="56" />
        </div>

        <div v-if="detail.first_handover_at" class="dd-limit" :class="{ 'is-overdue': detail.is_overdue }">
          <div class="dd-limit-head">
            <QtIcon name="clock" :size="13" />
            <span>{{ detail.is_overdue ? '已超过处理时限' : '处理时限' }} {{ detail.overdue_days }} 天</span>
            <span v-if="detail.overdue_reminded" class="dd-limit-tag">已提醒</span>
          </div>
          <div class="dd-limit-body">
            首次交接 {{ detail.first_handover_at }}，{{ detail.is_overdue ? '应于' : '须于' }}
            {{ detail.overdue_deadline }} 前完成。
            {{ detail.is_overdue
              ? `已超期未完成，系统将提醒值班日志主管与管理员${detail.overdue_reminded_at ? `（已于 ${detail.overdue_reminded_at} 提醒）` : ''}。`
              : '超时未完成时，系统将提醒值班日志主管与管理员。' }}
          </div>
        </div>
      </div>
      <template #footer>
        <el-button @click="detailDialog.visible = false">关 闭</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { useRoute } from 'vue-router';
import { ElMessage, ElMessageBox } from 'element-plus';
import { dutyLogApi } from '../api/dutyLog';
import { useAuthStore } from '../stores/auth';
import http from '../api';
import QtIcon from '../components/QtIcon.vue';
import DutyLogForm from './DutyLogForm.vue';

const auth = useAuthStore();
const route = useRoute();
// 工作人员的数据范围是"只看自己创建的"，创建人筛选对他无效
const isStaff = computed(() => auth.user?.identity === 'staff');
const focusId = ref(route.query.focus ? Number(route.query.focus) : null);
const rows = ref([]);
const total = ref(0);
const loading = ref(false);
const users = ref([]);
const creators = ref([]);
const categories = ref({});
const query = reactive({ date: '', category: '', creator_id: null, page: 1, pageSize: 10 });

const editFormRef = ref();
const dialog = reactive({ visible: false, saving: false, editId: null });
const editForm = reactive({ log_date: '', status: 'pending', category: 'reception', detail: {} });
const detailDialog = reactive({ visible: false, loading: false });
const detail = reactive({});

async function load(page = 1) {
    query.page = page;
    loading.value = true;
    try {
        const params = {
            page: query.page,
            pageSize: query.pageSize,
            view: 'record', // 值班记录查询台：工作人员只看自己
            date: query.date || undefined,
            category: query.category || undefined,
            creator_id: (!isStaff.value && query.creator_id) || undefined,
        };
        const res = await dutyLogApi.list(params);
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
    // 标签过长（如「是否需要移交其他部门」）在窄列里会被压成多行，直接独占一行
    return long || f.label.length >= 8 ? 'dl-kv-wide' : '';
}

/** 详情描述表格：长文本/图片跨两列 */
function fieldSpan(f) {
    if (f.images && f.images.length) return 2;
    const long = ['事项内容', '事件描述', '处置情况', '进度情况'].includes(f.label);
    return long ? 2 : 1;
}

async function openDetail(row) {
    detailDialog.visible = true;
    detailDialog.loading = true;
    try {
        const res = await dutyLogApi.detail(row.id);
        Object.assign(detail, res.data || {});
    } finally {
        detailDialog.loading = false;
    }
}

function search() {
    load(1);
}

async function loadOptions() {
    const [userRes, creatorRes, schemaRes] = await Promise.all([
        http.get('/users/options'),
        dutyLogApi.creators(),
        dutyLogApi.schema(),
    ]);
    users.value = userRes.data || [];
    creators.value = creatorRes.data || [];
    categories.value = schemaRes.data || {};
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
    try {
        await editFormRef.value.validate();
    } catch {
        return;
    }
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

onMounted(() => {
    loadOptions().then(() => load());
});
</script>

<style scoped>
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

/* 列表详情单行摘要：超出列宽省略，悬停浮层看完整，行高保持正常 */
.dl-summary {
    font-size: 12px;
    color: #606266;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    cursor: help;
}
/* 字段排布：固定两列网格，标签右对齐成列，长文本/图片整行 —— 避免标签与值混在一起 */
.dl-fields {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    column-gap: 18px;
    row-gap: 2px;
    align-items: start;
}
.dl-kv {
    display: grid;
    grid-template-columns: 100px minmax(0, 1fr);
    column-gap: 3px;
    min-width: 0;
    font-size: 12px;
    line-height: 1.7;
}
/* 长文本/图片字段独占整行，但标签列与普通字段同宽，保证所有值从同一竖线开始 */
.dl-kv-wide {
    grid-column: 1 / -1;
    grid-template-columns: 100px minmax(0, 1fr);
}
.dl-k {
    color: #909399;
    text-align: right;
    word-break: break-word;
}
.dl-k::after {
    content: '：';
}
.dl-v-wrap {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    min-width: 0;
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
:deep(.row-focus) > td {
    background: #e6f4ff !important;
}
.dd-hero {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 10px 16px;
    padding: 12px 16px;
    background: #f7f9fc;
    border: 1px solid #edf1f7;
    border-radius: 8px;
}
.dd-hero-main {
    display: flex;
    align-items: center;
    gap: 8px;
}
.dd-date {
    font-size: 15px;
    font-weight: 600;
    color: #303133;
    font-variant-numeric: tabular-nums;
}
.dd-hero-meta {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 12px;
    color: #909399;
}
.dd-hero-meta i {
    display: inline-block;
    width: 1px;
    height: 11px;
    background: #dcdfe6;
}
.dd-section {
    margin-top: 18px;
}
.dd-section-title {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 13px;
    font-weight: 600;
    color: #303133;
    margin-bottom: 10px;
}
.dd-bar {
    width: 3px;
    height: 13px;
    border-radius: 2px;
    background: #409eff;
}
.dd-section-sub {
    font-size: 12px;
    font-weight: 400;
    color: #909399;
}
/* 日志信息：带边框描述表格，标签列按内容自适应宽度，长标签不折行 */
.dd-desc {
    font-size: 12px;
}
.dd-desc :deep(.el-descriptions__table) {
    table-layout: auto;
}
.dd-desc :deep(.el-descriptions__table.is-bordered .el-descriptions__cell) {
    padding: 8px 12px;
    line-height: 1.6;
}
.dd-desc :deep(.el-descriptions__cell) {
    font-size: 12px;
}
.dd-desc :deep(.el-descriptions__label) {
    white-space: nowrap;
    color: #909399;
    font-weight: 400;
    background: #fafbfc;
}
.dd-desc :deep(.el-descriptions__content) {
    color: #303133;
}
.dd-val {
    white-space: pre-wrap;
    word-break: break-word;
}
.dd-timeline-item {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px 10px;
    font-size: 13px;
    color: #303133;
}
.dd-seq {
    font-weight: 500;
    color: #409eff;
}
.dd-route {
    color: #606266;
}
.dd-arrow {
    margin: 0 6px;
    color: #c0c4cc;
}
.dd-note {
    display: inline-block;
    margin-top: 6px;
    padding: 2px 8px;
    font-size: 12px;
    color: #7a8290;
    background: #f5f7fa;
    border-radius: 4px;
}
.dd-limit {
    margin-top: 18px;
    padding: 10px 14px;
    background: #f4f8ff;
    border: 1px solid #d9e8ff;
    border-radius: 6px;
}
.dd-limit-head {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 12px;
    font-weight: 600;
    color: #337ecc;
}
.dd-limit-tag {
    margin-left: auto;
    padding: 0 6px;
    font-size: 11px;
    font-weight: 400;
    line-height: 18px;
    color: #e6a23c;
    background: #fdf6ec;
    border-radius: 3px;
}
.dd-limit-body {
    margin-top: 4px;
    font-size: 12px;
    line-height: 1.7;
    color: #606266;
}
.dd-limit.is-overdue {
    background: #fef0f0;
    border-color: #fbc4c4;
}
.dd-limit.is-overdue .dd-limit-head {
    color: #c45656;
}
</style>
