<template>
  <div class="qt-page">
    <el-tabs v-model="activeTab" class="ec-tabs" @tab-change="onTabChange">
      <el-tab-pane v-for="t in types" :key="t.value" :label="t.label" :name="t.value" />
    </el-tabs>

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
        <el-table-column v-if="query.type === 'disinfect'" label="消杀区域" min-width="150">
          <template #default="{ row }"><span>{{ row.area || '—' }}</span></template>
        </el-table-column>
        <el-table-column v-if="query.type === 'disinfect'" label="消杀面积（平方米）" min-width="140">
          <template #default="{ row }"><span>{{ row.disinfection_area ?? '—' }}</span></template>
        </el-table-column>
        <el-table-column v-if="query.type === 'disinfect'" label="消杀内容" min-width="120">
          <template #default="{ row }"><span>{{ row.disinfection_content || '—' }}</span></template>
        </el-table-column>
        <el-table-column v-if="query.type === 'hood'" label="清洗楼层" min-width="130">
          <template #default="{ row }"><span>{{ row.floor || '—' }}</span></template>
        </el-table-column>
        <el-table-column v-if="query.type === 'hood'" label="清洗公司" min-width="150">
          <template #default="{ row }"><span>{{ row.cleaning_company || '—' }}</span></template>
        </el-table-column>
        <el-table-column v-if="query.type === 'hood'" label="清洗数量（台）" min-width="120">
          <template #default="{ row }"><span>{{ row.cleaning_count ?? '—' }}</span></template>
        </el-table-column>
        <el-table-column v-if="query.type === 'hood'" label="金额（元）" min-width="110">
          <template #default="{ row }"><span>{{ row.amount != null ? '¥' + row.amount : '—' }}</span></template>
        </el-table-column>
        <template v-if="query.type === 'curtain'">
          <el-table-column label="清洗公司" min-width="150">
            <template #default="{ row }"><span>{{ row.cleaning_company || '—' }}</span></template>
          </el-table-column>
          <el-table-column label="金额（元）" min-width="110">
            <template #default="{ row }"><span>{{ row.amount != null ? '¥' + row.amount : '—' }}</span></template>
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
        </template>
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
    <el-dialog v-model="dialog.visible" :title="dialogTitle"
      width="640px" :close-on-click-modal="false" destroy-on-close>
      <el-form ref="formRef" class="ec-form" :model="form" :rules="rules" label-width="110px" label-position="left">
        <!-- 环境消杀 -->
        <el-form-item v-if="form.type === 'disinfect'" label="消杀区域" prop="area">
          <el-input v-model.trim="form.area" placeholder="如：1号楼三层、食堂后厨" />
        </el-form-item>
        <el-form-item v-if="form.type === 'disinfect'" label="消杀面积" prop="disinfection_area">
          <el-input-number v-model="form.disinfection_area" :min="0" :precision="2" :controls="false" placeholder="单位：平方米" style="width:180px" />
        </el-form-item>
        <el-form-item v-if="form.type === 'disinfect'" label="消杀内容" prop="disinfection_content">
          <el-select v-model="form.disinfection_content" placeholder="请选择" clearable style="width:180px">
            <el-option v-for="item in disinfectionContents" :key="item.value" :label="item.label" :value="item.value" />
          </el-select>
        </el-form-item>

        <!-- 窗帘清洗 -->
        <template v-if="form.type === 'curtain'">
          <el-form-item label="清洗公司" prop="cleaning_company">
            <el-input v-model.trim="form.cleaning_company" placeholder="请输入清洗公司" />
          </el-form-item>
          <el-form-item label="金额" prop="amount">
            <el-input-number v-model="form.amount" :min="0" :precision="2" :controls="false" placeholder="单位：元" style="width:180px" />
          </el-form-item>
          <el-form-item label="清洗房间数" prop="room_count">
            <el-input-number v-model="form.room_count" :min="0" :max="9999" controls-position="right" style="width:180px" />
          </el-form-item>
          <el-form-item label="清洗床帘数" prop="curtain_count">
            <el-input-number v-model="form.curtain_count" :min="0" :max="9999" controls-position="right" style="width:180px" />
          </el-form-item>
          <el-form-item label="安装时间" prop="install_at">
            <el-date-picker v-model="form.install_at" type="date" value-format="YYYY-MM-DD" placeholder="选填" style="width:180px" />
          </el-form-item>
        </template>

        <!-- 油烟机清洗：楼层既可输入也可从房源楼层下拉选择 -->
        <el-form-item v-if="form.type === 'hood'" label="清洗楼层" prop="floor">
          <el-select v-model="form.floor" filterable allow-create default-first-option clearable
            placeholder="选择或输入楼层，如：2层 / 1-3层" style="width:100%">
            <el-option v-for="f in floorOptions" :key="f" :label="f" :value="f" />
          </el-select>
        </el-form-item>
        <el-form-item v-if="form.type === 'hood'" label="清洗公司" prop="cleaning_company">
          <el-input v-model.trim="form.cleaning_company" placeholder="请输入清洗公司" />
        </el-form-item>
        <el-form-item v-if="form.type === 'hood'" label="清洗数量" prop="cleaning_count">
          <el-input-number v-model="form.cleaning_count" :min="0" :precision="0" controls-position="right" placeholder="单位：台" style="width:180px" />
        </el-form-item>
        <el-form-item v-if="form.type === 'hood'" label="金额" prop="amount">
          <el-input-number v-model="form.amount" :min="0" :precision="2" :controls="false" placeholder="单位：元" style="width:180px" />
        </el-form-item>

        <el-form-item label="状态" prop="status">
          <el-select v-model="form.status" placeholder="请选择" style="width:180px">
            <el-option v-for="o in statuses" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item v-if="form.type !== 'disinfect'" label="备注" prop="remark">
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
        <el-descriptions-item v-if="detail.row.type === 'disinfect'" label="消杀区域">{{ detail.row.area || '—' }}</el-descriptions-item>
        <el-descriptions-item v-if="detail.row.type === 'disinfect'" label="消杀面积（平方米）">{{ detail.row.disinfection_area ?? '—' }}</el-descriptions-item>
        <el-descriptions-item v-if="detail.row.type === 'disinfect'" label="消杀内容">{{ detail.row.disinfection_content || '—' }}</el-descriptions-item>
        <el-descriptions-item v-if="detail.row.type === 'hood'" label="清洗楼层">{{ detail.row.floor || '—' }}</el-descriptions-item>
        <el-descriptions-item v-if="detail.row.type === 'hood'" label="清洗公司">{{ detail.row.cleaning_company || '—' }}</el-descriptions-item>
        <el-descriptions-item v-if="detail.row.type === 'hood'" label="清洗数量（台）">{{ detail.row.cleaning_count ?? '—' }}</el-descriptions-item>
        <el-descriptions-item v-if="detail.row.type === 'hood'" label="金额（元）">{{ detail.row.amount != null ? '¥' + detail.row.amount : '—' }}</el-descriptions-item>
        <el-descriptions-item v-if="detail.row.type === 'curtain'" label="清洗公司">{{ detail.row.cleaning_company || '—' }}</el-descriptions-item>
        <el-descriptions-item v-if="detail.row.type === 'curtain'" label="金额（元）">{{ detail.row.amount != null ? '¥' + detail.row.amount : '—' }}</el-descriptions-item>
        <el-descriptions-item v-if="detail.row.type === 'curtain'" label="清洗房间数">{{ detail.row.room_count ?? '—' }}</el-descriptions-item>
        <el-descriptions-item v-if="detail.row.type === 'curtain'" label="清洗床帘数">{{ detail.row.curtain_count ?? '—' }}</el-descriptions-item>
        <el-descriptions-item v-if="detail.row.type === 'curtain'" label="安装时间">{{ detail.row.install_at || '—' }}</el-descriptions-item>
        <el-descriptions-item label="状态">{{ detail.row.status_label }}</el-descriptions-item>
        <el-descriptions-item label="登记人">{{ detail.row.reporter || '—' }}</el-descriptions-item>
        <el-descriptions-item v-if="detail.row.type !== 'disinfect'" label="备注" :span="2">{{ detail.row.remark || '—' }}</el-descriptions-item>
      </el-descriptions>
    </el-dialog>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import dayjs from 'dayjs';
import { ElMessage, ElMessageBox } from 'element-plus';
import QtIcon from '../components/QtIcon.vue';
import { envCleaningApi } from '../api/envCleaning';
import { roomApi } from '../api/room';

const types = ref([]);
const statuses = ref([]);
const disinfectionContents = ref([]);
const houseFloors = ref([]);
const rows = ref([]);
const total = ref(0);
const loading = ref(false);
const exporting = ref(false);
const activeTab = ref('disinfect');

const query = reactive({ type: 'disinfect', status: '', date: '', keyword: '', page: 1, pageSize: 10 });

function formatTime(v) { return v ? dayjs(v).format('YYYY-MM-DD HH:mm:ss') : '—'; }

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
function onTabChange(name) {
    query.type = name;
    load(1);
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
        const blob = res instanceof Blob ? res : new Blob([res?.data ?? res]);
        const disposition = res?.headers?.['content-disposition'] || '';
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
    install_at: '', floor: '', cleaning_company: '', cleaning_count: 0, amount: null,
    disinfection_area: null, disinfection_content: '', status: 'pending', remark: '',
});

/** 弹窗标题跟随当前类型，避免三类共用"环境卫生登记"看不出是哪个 */
const dialogTitle = computed(() => {
    const t = types.value.find((x) => x.value === form.type);
    const label = t?.label || '环境卫生';
    return dialog.isEdit ? `编辑${label}` : `${label}登记`;
});
/** 房源楼层（整数）转成"N层"选项，配合 allow-create 仍可手输任意楼层 */
const floorOptions = computed(() => houseFloors.value.map((f) => `${f}层`));

const rules = {
    type: [{ required: true, message: '请选择类型', trigger: 'change' }],
    status: [{ required: true, message: '请选择状态', trigger: 'change' }],
};

function resetForm(type = 'disinfect') {
    Object.assign(form, {
        type, start_at: '', area: '', room_count: 0, curtain_count: 0,
        install_at: '', floor: '', cleaning_company: '', cleaning_count: 0, amount: null,
        disinfection_area: null, disinfection_content: '', status: 'pending', remark: '',
    });
}
function openCreate() {
    resetForm(activeTab.value);
    dialog.isEdit = false; dialog.editId = null; dialog.visible = true;
}
function openEdit(row) {
    resetForm();
    Object.assign(form, {
        type: row.type, start_at: row.start_at, area: row.area || '',
        room_count: Number(row.room_count) || 0, curtain_count: Number(row.curtain_count) || 0,
        install_at: row.install_at || '', floor: row.floor || '',
        cleaning_company: row.cleaning_company || '', cleaning_count: Number(row.cleaning_count) || 0,
        amount: row.amount != null ? Number(row.amount) : null,
        disinfection_area: row.disinfection_area != null ? Number(row.disinfection_area) : null,
        disinfection_content: row.disinfection_content || '',
        status: row.status, remark: row.remark || '',
    });
    dialog.isEdit = true; dialog.editId = row.id; dialog.visible = true;
}

async function onSubmit() {
    await formRef.value.validate();
    dialog.saving = true;
    try {
        const payload = {
            type: form.type, area: form.area || null,
            room_count: form.type === 'curtain' ? (form.room_count ?? null) : null,
            curtain_count: form.type === 'curtain' ? (form.curtain_count ?? null) : null,
            install_at: form.type === 'curtain' ? (form.install_at || null) : null,
            floor: form.type === 'hood' ? (form.floor || null) : null,
            cleaning_company: ['hood', 'curtain'].includes(form.type) ? (form.cleaning_company || null) : null,
            cleaning_count: form.type === 'hood' ? (form.cleaning_count ?? null) : null,
            amount: ['hood', 'curtain'].includes(form.type) ? (form.amount ?? null) : null,
            disinfection_area: form.type === 'disinfect' ? (form.disinfection_area ?? null) : null,
            disinfection_content: form.type === 'disinfect' ? (form.disinfection_content || null) : null,
            status: form.status, remark: form.remark || null,
        };
        if (dialog.isEdit) {
            await envCleaningApi.update(dialog.editId, payload);
            ElMessage.success('已保存');
        } else {
            await envCleaningApi.store(payload);
            ElMessage.success('已登记');
        }
        dialog.visible = false;
        load(1);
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
    } catch { /* 用户取消 */ }
}

const detail = reactive({ visible: false, row: null });
function openDetail(row) { detail.row = row; detail.visible = true; }

onMounted(async () => {
    const opt = await envCleaningApi.options();
    types.value = opt.data.types || [];
    statuses.value = opt.data.statuses || [];
    disinfectionContents.value = opt.data.disinfection_contents || [];
    // 房源楼层供油烟机清洗下拉用；失败不影响主流程
    try {
        const roomOpt = await roomApi.options();
        houseFloors.value = roomOpt.data?.floors || [];
    } catch { /* 房源楼层加载失败时仍可手输 */ }
    load();
});
</script>

<style scoped>
.ec-tabs { margin-bottom: 12px; }
.row-actions { display: flex; align-items: center; flex-wrap: nowrap; gap: 8px; white-space: nowrap; }
</style>
