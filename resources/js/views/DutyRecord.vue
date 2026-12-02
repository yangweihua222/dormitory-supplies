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
      <div class="qt-filter">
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
        <el-table-column prop="log_date" label="日期" width="110" />
        <el-table-column label="分类" width="100">
          <template #default="{ row }">
            <el-tag type="primary" disable-transitions>{{ row.category_label }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="分类字段详情" min-width="420">
          <template #default="{ row }">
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
        <el-table-column label="操作" width="180" fixed="right">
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
        <template #empty><el-empty description="暂无日志" /></template>
      </el-table>

      <div style="display:flex;justify-content:flex-end;margin-top:14px;">
        <el-pagination background layout="total, prev, pager, next" :total="total"
          :page-size="query.pageSize" :current-page="query.page"
          @current-change="(p) => load(p)" />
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
  </div>
</template>

<script setup>
import { onMounted, reactive, ref } from 'vue';
import { useRoute } from 'vue-router';
import { ElMessage, ElMessageBox } from 'element-plus';
import { dutyLogApi } from '../api/dutyLog';
import http from '../api';
import QtIcon from '../components/QtIcon.vue';
import DutyLogForm from './DutyLogForm.vue';

const route = useRoute();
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

async function load(page = 1) {
    query.page = page;
    loading.value = true;
    try {
        const params = {
            page: query.page,
            pageSize: query.pageSize,
            date: query.date || undefined,
            category: query.category || undefined,
            creator_id: query.creator_id || undefined,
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
:deep(.row-focus) > td {
    background: #e6f4ff !important;
}
</style>
