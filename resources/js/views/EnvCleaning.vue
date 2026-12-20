<template>
  <div class="qt-page">
    <el-tabs v-model="activeTab" class="ec-tabs" @tab-change="onTabChange">
      <el-tab-pane label="全部" name="all" />
      <el-tab-pane v-for="t in types" :key="t.value" :label="t.label" :name="t.value" />
    </el-tabs>

    <!-- 窗帘清洗进度（全院总量参考） -->
    <div v-if="activeTab === 'curtain'" class="ec-progress">
      <span>累计清洗进度：</span>
      <span>房间 {{ progress.rooms }} / {{ totals.rooms }} 间</span>
      <el-progress :percentage="pct(progress.rooms, totals.rooms)" :stroke-width="12" style="width:160px" />
      <span style="margin-left:12px">床帘 {{ progress.curtains }} / {{ totals.curtains }} 个</span>
      <el-progress :percentage="pct(progress.curtains, totals.curtains)" :stroke-width="12" style="width:160px" />
      <span class="muted">（累计按已完成记录统计）</span>
    </div>

    <!-- 搜索条 -->
    <div class="qt-filter-bar">
      <div class="qt-filter">
        <span class="qt-filter-label">状态</span>
        <el-select v-model="query.status" placeholder="全部" clearable style="width:110px">
          <el-option v-for="o in statuses" :key="o.value" :label="o.label" :value="o.value" />
        </el-select>
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">日期</span>
        <el-date-picker v-model="query.date" type="date" value-format="YYYY-MM-DD" placeholder="请选择" style="width:150px" />
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">关键词</span>
        <el-input v-model.trim="query.keyword" placeholder="区域/楼层/备注" clearable style="width:170px" @keyup.enter="search" />
      </div>
      <el-button type="primary" @click="search"><QtIcon name="search" :size="13" />&nbsp;查询</el-button>
      <el-button @click="reset"><QtIcon name="refresh" :size="13" />&nbsp;重置</el-button>
      <el-button :loading="exporting" @click="onExport"><QtIcon name="download" :size="13" />&nbsp;导出</el-button>
      <el-button type="primary" style="margin-left:auto;" @click="openCreate">
        <QtIcon name="plus" :size="13" />&nbsp;新增登记
      </el-button>
    </div>

    <!-- 列表 -->
    <div class="qt-table-wrap">
      <el-table :data="rows" v-loading="loading" style="width:100%">
        <el-table-column type="index" label="序号" width="70" :index="(i) => (query.page - 1) * query.pageSize + i + 1" />
        <el-table-column label="开始时间" min-width="150">
          <template #default="{ row }"><span>{{ formatTime(row.start_at) }}</span></template>
        </el-table-column>
        <el-table-column label="类型" min-width="100">
          <template #default="{ row }"><el-tag :type="row.type_tag" disable-transitions>{{ row.type_label }}</el-tag></template>
        </el-table-column>
        <el-table-column label="区域/楼层" min-width="120">
          <template #default="{ row }"><span>{{ row.area || row.floor || '—' }}</span></template>
        </el-table-column>
        <el-table-column label="房间数" min-width="90">
          <template #default="{ row }"><span>{{ row.room_count ?? '—' }}</span></template>
        </el-table-column>
        <el-table-column label="床帘数" min-width="90">
          <template #default="{ row }"><span>{{ row.curtain_count ?? '—' }}</span></template>
        </el-table-column>
        <el-table-column label="安装时间" min-width="120">
          <template #default="{ row }"><span>{{ row.install_at || '—' }}</span></template>
        </el-table-column>
        <el-table-column label="状态" min-width="90">
          <template #default="{ row }"><el-tag :type="row.status_tag" disable-transitions>{{ row.status_label }}</el-tag></template>
        </el-table-column>
        <el-table-column prop="reporter" label="登记人" min-width="100" />
        <el-table-column label="操作" width="190" fixed="right">
          <template #default="{ row }">
            <div class="row-actions">
              <a class="qt-link" @click="openDetail(row)"><QtIcon name="eye" :size="13" /> 详情</a>
              <a class="qt-link" @click="openEdit(row)"><QtIcon name="edit" :size="13" /> 编辑</a>
              <a class="qt-link danger" @click="onDelete(row)"><QtIcon name="trash" :size="13" /> 删除</a>
            </div>
          </template>
        </el-table-column>
        <template #empty><el-empty description="暂无环境卫生记录" /></template>
      </el-table>

      <div style="display:flex;justify-content:flex-end;margin-top:14px;">
        <el-pagination background layout="total, sizes, prev, pager, next" :page-sizes="[10, 15, 20, 30]" :total="total"
          :page-size="query.pageSize" :current-page="query.page"
          @size-change="(size) => { query.pageSize = size; query.page = 1; load(1); }" @current-change="(p) => load(p)" />
      </div>
    </div>

    <!-- 新增/编辑弹窗 -->
    <el-dialog v-model="dialog.visible" :title="dialog.isEdit ? '编辑环境卫生' : '环境卫生登记'"
      width="640px" :close-on-click-modal="false" destroy-on-close>
      <el-form ref="formRef" class="ec-form" :model="form" :rules="rules" label-width="110px" label-position="left">
        <el-form-item label="类型" prop="type">
          <el-radio-group v-model="form.type" :disabled="dialog.isEdit" @change="onTypeChange">
            <el-radio v-for="t in types" :key="t.value" :value="t.value">{{ t.label }}</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item label="开始时间">
          <el-input :model-value="dialog.isEdit ? formatTime(form.start_at) : '保存时自动取系统时间'" disabled />
        </el-form-item>

        <!-- 环境消杀 -->
        <el-form-item v-if="form.type === 'disinfect'" label="消杀区域" prop="area">
          <el-input v-model.trim="form.area" placeholder="如：1号楼三层、食堂后厨" />
        </el-form-item>

        <!-- 窗帘清洗 -->
        <template v-if="form.type === 'curtain'">
          <el-form-item label="清洗房间数" prop="room_count">
            <el-input-number v-model="form.room_count" :min="0" :max="9999" controls-position="right" style="width:180px" />
            <span class="ec-hint">全院共 {{ totals.rooms }} 间</span>
          </el-form-item>
          <el-form-item label="清洗床帘数" prop="curtain_count">
            <el-input-number v-model="form.curtain_count" :min="0" :max="9999" controls-position="right" style="width:180px" />
            <span class="ec-hint">全院共 {{ totals.curtains }} 个</span>
          </el-form-item>
          <el-form-item label="安装时间" prop="install_at">
            <el-date-picker v-model="form.install_at" type="date" value-format="YYYY-MM-DD" placeholder="选填" style="width:180px" />
          </el-form-item>
        </template>

        <!-- 油烟机清洗 -->
        <el-form-item v-if="form.type === 'hood'" label="清洗楼层" prop="floor">
          <el-input v-model.trim="form.floor" placeholder="如：2层 / 1-3层" />
        </el-form-item>

        <el-form-item label="状态" prop="status">
          <el-select v-model="form.status" placeholder="请选择" style="width:180px">
            <el-option v-for="o in statuses" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="备注" prop="remark">
          <el-input v-model.trim="form.remark" type="textarea" :rows="2" placeholder="选填" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="dialog.visible = false">取消</el-button>
        <el-button type="primary" :loading="dialog.saving" @click="onSubmit">保存</el-button>
      </template>
    </el-dialog>

    <!-- 详情弹窗（只读） -->
    <el-dialog v-model="detail.visible" title="环境卫生详情" width="560px">
      <el-descriptions :column="2" border v-if="detail.row">
        <el-descriptions-item label="开始时间">{{ formatTime(detail.row.start_at) }}</el-descriptions-item>
        <el-descriptions-item label="类型">{{ detail.row.type_label }}</el-descriptions-item>
        <el-descriptions-item label="消杀区域">{{ detail.row.area || '—' }}</el-descriptions-item>
        <el-descriptions-item label="清洗楼层">{{ detail.row.floor || '—' }}</el-descriptions-item>
        <el-descriptions-item label="清洗房间数">{{ detail.row.room_count ?? '—' }}</el-descriptions-item>
        <el-descriptions-item label="清洗床帘数">{{ detail.row.curtain_count ?? '—' }}</el-descriptions-item>
        <el-descriptions-item label="安装时间">{{ detail.row.install_at || '—' }}</el-descriptions-item>
        <el-descriptions-item label="状态">{{ detail.row.status_label }}</el-descriptions-item>
        <el-descriptions-item label="登记人">{{ detail.row.reporter || '—' }}</el-descriptions-item>
        <el-descriptions-item label="备注" :span="2">{{ detail.row.remark || '—' }}</el-descriptions-item>
      </el-descriptions>
    </el-dialog>
  </div>
</template>

<script setup>
import { onMounted, reactive, ref } from 'vue';
import dayjs from 'dayjs';
import { ElMessage, ElMessageBox } from 'element-plus';
import QtIcon from '../components/QtIcon.vue';
import { envCleaningApi } from '../api/envCleaning';

const types = ref([]);
const statuses = ref([]);
const totals = reactive({ rooms: 400, curtains: 800 });
const progress = reactive({ rooms: 0, curtains: 0 });
const rows = ref([]);
const total = ref(0);
const loading = ref(false);
const exporting = ref(false);
const activeTab = ref('all');

const query = reactive({ type: '', status: '', date: '', keyword: '', page: 1, pageSize: 10 });

function formatTime(v) { return v ? dayjs(v).format('YYYY-MM-DD HH:mm:ss') : '—'; }
function pct(part, whole) { return whole ? Math.min(100, Math.round((part / whole) * 100)) : 0; }

async function load(page = 1) {
    query.page = page;
    loading.value = true;
    try {
        const res = await envCleaningApi.list(query);
        rows.value = res.data.list || [];
        total.value = res.data.total || 0;
    } finally {
        loading.value = false;
    }
}
async function loadProgress() {
    // 累计已完成（done）的窗帘清洗记录求和，作为进度分母参考
    const res = await envCleaningApi.list({ type: 'curtain', status: 'done', pageSize: 10000 });
    const list = res.data.list || [];
    progress.rooms = list.reduce((s, r) => s + (Number(r.room_count) || 0), 0);
    progress.curtains = list.reduce((s, r) => s + (Number(r.curtain_count) || 0), 0);
}
function onTabChange(name) {
    query.type = name === 'all' ? '' : name;
    load(1);
    if (name === 'curtain') loadProgress();
}
function search() { load(1); }
function reset() {
    query.status = ''; query.date = ''; query.keyword = '';
    load(1);
}

async function onExport() {
    exporting.value = true;
    try {
        const params = {};
        if (query.type) params.type = query.type;
        if (query.status) params.status = query.status;
        if (query.date) params.date = query.date;
        if (query.keyword) params.keyword = query.keyword;
        const res = await envCleaningApi.export(params);
        const blob = res.data instanceof Blob ? res.data : new Blob([res.data]);
        const disposition = res.headers?.['content-disposition'] || '';
        const m = disposition.match(/filename\*=UTF-8''([^;]+)/);
        let name = '环境卫生.xlsx';
        if (m) { try { name = decodeURIComponent(m[1]); } catch { /* fallback */ } }
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = name;
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        URL.revokeObjectURL(url);
        ElMessage.success('导出成功');
    } catch {
        ElMessage.error('导出失败，请重试');
    } finally {
        exporting.value = false;
    }
}

const formRef = ref();
const dialog = reactive({ visible: false, isEdit: false, saving: false, editId: null });
const form = reactive({
    type: 'disinfect', start_at: '', area: '', room_count: 0, curtain_count: 0,
    install_at: '', floor: '', status: 'pending', remark: '',
});

const rules = {
    type: [{ required: true, message: '请选择类型', trigger: 'change' }],
    status: [{ required: true, message: '请选择状态', trigger: 'change' }],
};

function resetForm(type = 'disinfect') {
    Object.assign(form, {
        type, start_at: '', area: '', room_count: 0, curtain_count: 0,
        install_at: '', floor: '', status: 'pending', remark: '',
    });
}
function onTypeChange() {
    // 切换类型时清空其他类型专用字段，避免脏数据
    form.area = ''; form.room_count = 0; form.curtain_count = 0;
    form.install_at = ''; form.floor = '';
}
function openCreate() {
    resetForm(activeTab.value === 'all' ? 'disinfect' : activeTab.value);
    dialog.isEdit = false; dialog.editId = null; dialog.visible = true;
}
function openEdit(row) {
    resetForm();
    Object.assign(form, {
        type: row.type, start_at: row.start_at, area: row.area || '',
        room_count: Number(row.room_count) || 0, curtain_count: Number(row.curtain_count) || 0,
        install_at: row.install_at || '', floor: row.floor || '',
        status: row.status, remark: row.remark || '',
    });
    dialog.isEdit = true; dialog.editId = row.id; dialog.visible = true;
}

async function onSubmit() {
    await formRef.value.validate();
    dialog.saving = true;
    try {
        const payload = { type: form.type, area: form.area || null, room_count: form.room_count || null,
            curtain_count: form.curtain_count || null, install_at: form.install_at || null,
            floor: form.floor || null, status: form.status, remark: form.remark || null };
        if (dialog.isEdit) {
            await envCleaningApi.update(dialog.editId, payload);
            ElMessage.success('已保存');
        } else {
            await envCleaningApi.store(payload);
            ElMessage.success('已登记');
        }
        dialog.visible = false;
        load(1);
        if (activeTab.value === 'curtain') loadProgress();
    } finally {
        dialog.saving = false;
    }
}

async function onDelete(row) {
    try {
        await ElMessageBox.confirm(`确认删除这条${row.type_label}记录吗？`, '提示', { type: 'warning' });
        await envCleaningApi.destroy(row.id);
        ElMessage.success('已删除');
        load();
        if (activeTab.value === 'curtain') loadProgress();
    } catch { /* 用户取消 */ }
}

const detail = reactive({ visible: false, row: null });
function openDetail(row) { detail.row = row; detail.visible = true; }

onMounted(async () => {
    const opt = await envCleaningApi.options();
    types.value = opt.data.types || [];
    statuses.value = opt.data.statuses || [];
    if (opt.data.totals) {
        totals.rooms = opt.data.totals.rooms ?? totals.rooms;
        totals.curtains = opt.data.totals.curtains ?? totals.curtains;
    }
    load();
});
</script>

<style scoped>
.ec-tabs { margin-bottom: 4px; }
.ec-progress { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; background: #f6f8fa; border-radius: 4px; padding: 8px 12px; margin-bottom: 12px; font-size: 12px; }
.ec-hint { font-size: 12px; color: var(--text-muted); margin-left: 10px; }
.row-actions { display: flex; align-items: center; flex-wrap: nowrap; gap: 8px; white-space: nowrap; }
.muted { color: var(--text-muted); }
</style>
