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

    <!-- 详情弹窗（只读；交接操作统一在值班日志页处理） -->
    <el-dialog v-model="detailDialog.visible" title="值班日志详情" width="720px" destroy-on-close>
      <div v-loading="detailDialog.loading">
        <div class="dd-head">
          <span style="font-weight:500;">{{ detail.log_date }} · {{ detail.category_label }}</span>
          <el-tag :type="statusTagType(detail.status_label)" disable-transitions>{{ detail.status_label }}</el-tag>
        </div>
        <div class="dd-meta">创建人：{{ detail.creator || '—' }} ｜ 创建时间：{{ detail.created_at || '—' }}</div>
        <el-divider content-position="left">日志信息</el-divider>
        <div class="dl-fields">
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
          <el-timeline-item v-for="t in detail.timeline" :key="t.seq" :timestamp="t.at" placement="top">
            <div class="dd-timeline-item">
              <span style="font-weight:500;">第 {{ t.seq }} 次交接</span>
              <span>{{ t.from || '—' }} → {{ t.to || '—' }}</span>
              <el-tag size="small" disable-transitions>{{ t.phase }}</el-tag>
            </div>
            <div v-if="t.note" class="dd-note">派单依据：{{ t.note }}</div>
          </el-timeline-item>
        </el-timeline>
        <el-empty v-else description="暂无交接记录" :image-size="60" />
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

/** 长文本与图片整行展示，短字段两列对齐 */
function fieldBlockClass(f) {
    if (f.images && f.images.length) return 'dl-kv-wide';
    const long = ['事项内容', '事件描述', '处置情况', '进度情况'].includes(f.label);
    return long ? 'dl-kv-wide' : '';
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
:deep(.row-focus) > td {
    background: #e6f4ff !important;
}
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
.dd-timeline-item {
    display: flex;
    align-items: center;
    gap: 12px;
    font-size: 13px;
    color: #303133;
}
.dd-note {
    margin-top: 4px;
    font-size: 12px;
    color: #909399;
}
</style>
