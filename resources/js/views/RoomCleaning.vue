<template>
  <div class="qt-page">
    <!-- 搜索条 -->
    <div class="qt-filter-bar">
      <div class="qt-filter">
        <span class="qt-filter-label">验收情况</span>
        <el-select v-model="query.acceptance" placeholder="全部" clearable style="width:110px">
          <el-option v-for="o in acceptances" :key="o.value" :label="o.label" :value="o.value" />
        </el-select>
      </div>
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
        <span class="qt-filter-label">房间号</span>
        <el-input v-model.trim="query.room_no" placeholder="房间号" clearable style="width:140px" @keyup.enter="search" />
      </div>
      <el-button type="primary" @click="search"><QtIcon name="search" :size="13" />&nbsp;查询</el-button>
      <el-button @click="reset"><QtIcon name="refresh" :size="13" />&nbsp;重置</el-button>
      <el-button :loading="exporting" @click="onExport"><QtIcon name="download" :size="13" />&nbsp;导出</el-button>
      <el-button type="primary" style="margin-left:auto;" @click="openCreate">
        <QtIcon name="plus" :size="13" />&nbsp;新增
      </el-button>
    </div>

    <!-- 列表 -->
    <div class="qt-table-wrap">
      <el-table :data="rows" v-loading="loading" style="width:100%">
        <el-table-column type="index" label="序号" width="70" :index="(i) => (query.page - 1) * query.pageSize + i + 1" />
        <el-table-column label="保洁时间" min-width="170">
          <template #default="{ row }"><span>{{ formatTime(row.cleaned_at) }}</span></template>
        </el-table-column>
        <el-table-column prop="room_no" label="保洁房间" min-width="130" />
        <el-table-column label="验收情况" min-width="110">
          <template #default="{ row }"><el-tag :type="row.acceptance_tag" disable-transitions>{{ row.acceptance_label }}</el-tag></template>
        </el-table-column>
        <el-table-column label="状态" min-width="100">
          <template #default="{ row }"><el-tag :type="row.status_tag" disable-transitions>{{ row.status_label }}</el-tag></template>
        </el-table-column>
        <el-table-column prop="reporter" label="登记人" min-width="110" />
        <el-table-column label="操作" width="190" fixed="right">
          <template #default="{ row }">
            <div class="row-actions">
              <a class="qt-link" @click="openDetail(row)"><QtIcon name="eye" :size="13" /> 详情</a>
              <a class="qt-link" @click="openEdit(row)"><QtIcon name="edit" :size="13" /> 编辑</a>
              <a class="qt-link danger" @click="onDelete(row)"><QtIcon name="trash" :size="13" /> 删除</a>
            </div>
          </template>
        </el-table-column>
        <template #empty><el-empty description="暂无房间保洁记录" /></template>
      </el-table>

      <div style="display:flex;justify-content:flex-end;margin-top:14px;">
        <el-pagination background layout="total, sizes, prev, pager, next" :total="total"
          :page-sizes="[10, 15, 20, 30]" :page-size="query.pageSize" :current-page="query.page"
          @size-change="(size) => { query.pageSize = size; query.page = 1; load(1); }" @current-change="(p) => load(p)" />
      </div>
    </div>

    <!-- 新增/编辑弹窗 -->
    <el-dialog v-model="dialog.visible" :title="dialogTitle" width="560px" :close-on-click-modal="false" destroy-on-close>
      <el-form ref="formRef" class="ec-form" :model="form" :rules="rules" label-width="110px" label-position="left">
        <el-form-item label="保洁时间" prop="cleaned_at">
          <el-date-picker v-model="form.cleaned_at" type="datetime" format="YYYY-MM-DD HH:mm:ss"
            value-format="YYYY-MM-DD HH:mm:ss" placeholder="选择时间" style="width:100%" />
        </el-form-item>
        <el-form-item label="保洁房间" prop="room_no">
          <el-select v-model="form.room_no" filterable allow-create default-first-option clearable
            placeholder="选择或输入房间号" style="width:100%">
            <el-option v-for="r in roomOptions" :key="r.room_no" :label="r.room_no" :value="r.room_no" />
          </el-select>
        </el-form-item>
        <el-form-item label="验收情况" prop="acceptance">
          <el-radio-group v-model="form.acceptance">
            <el-radio v-for="o in acceptances" :key="o.value" :value="o.value">{{ o.label }}</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item label="状态" prop="status">
          <el-radio-group v-model="form.status">
            <el-radio v-for="o in statuses" :key="o.value" :value="o.value">{{ o.label }}</el-radio>
          </el-radio-group>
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
    <el-dialog v-model="detail.visible" title="房间保洁详情" width="520px">
      <el-descriptions :column="2" border v-if="detail.row">
        <el-descriptions-item label="保洁时间">{{ formatTime(detail.row.cleaned_at) }}</el-descriptions-item>
        <el-descriptions-item label="保洁房间">{{ detail.row.room_no || '—' }}</el-descriptions-item>
        <el-descriptions-item label="验收情况">{{ detail.row.acceptance_label }}</el-descriptions-item>
        <el-descriptions-item label="状态">{{ detail.row.status_label }}</el-descriptions-item>
        <el-descriptions-item label="登记人">{{ detail.row.reporter || '—' }}</el-descriptions-item>
        <el-descriptions-item label="备注" :span="2">{{ detail.row.remark || '—' }}</el-descriptions-item>
      </el-descriptions>
    </el-dialog>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import dayjs from 'dayjs';
import { ElMessage, ElMessageBox } from 'element-plus';
import QtIcon from '../components/QtIcon.vue';
import { roomCleaningApi } from '../api/roomCleaning';
import { roomApi } from '../api/room';

const acceptances = ref([]);
const statuses = ref([]);
const roomOptions = ref([]);
const rows = ref([]);
const total = ref(0);
const loading = ref(false);
const exporting = ref(false);
const query = reactive({ acceptance: '', status: '', date: '', room_no: '', page: 1, pageSize: 10 });

function formatTime(v) { return v ? dayjs(v).format('YYYY-MM-DD HH:mm:ss') : '—'; }

async function load(page = 1) {
    query.page = page;
    loading.value = true;
    try {
        const res = await roomCleaningApi.list(query);
        rows.value = res.data.list || [];
        total.value = res.data.total || 0;
    } finally {
        loading.value = false;
    }
}
function search() { load(1); }
function reset() {
    query.acceptance = ''; query.status = ''; query.date = ''; query.room_no = '';
    load(1);
}

async function onExport() {
    exporting.value = true;
    try {
        const params = {};
        if (query.acceptance) params.acceptance = query.acceptance;
        if (query.status) params.status = query.status;
        if (query.date) params.date = query.date;
        if (query.room_no) params.room_no = query.room_no;
        const res = await roomCleaningApi.export(params);
        const disposition = res.headers?.['content-disposition'] || '';
        const m = disposition.match(/filename\*=UTF-8''([^;]+)/);
        let name = '房间保洁.xlsx';
        if (m) { try { name = decodeURIComponent(m[1]); } catch { /* fallback */ } }
        const blob = res.data instanceof Blob ? res.data : new Blob([res.data]);
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url; link.download = name;
        document.body.appendChild(link); link.click(); document.body.removeChild(link);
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
const form = reactive({ cleaned_at: '', room_no: '', acceptance: '', status: 'pending', remark: '' });

const dialogTitle = computed(() => (dialog.isEdit ? '编辑房间保洁' : '房间保洁登记'));

const rules = {
    cleaned_at: [{ required: true, message: '请选择保洁时间', trigger: 'change' }],
    room_no: [{ required: true, message: '请填写保洁房间', trigger: 'blur' }],
    acceptance: [{ required: true, message: '请选择验收情况', trigger: 'change' }],
    status: [{ required: true, message: '请选择状态', trigger: 'change' }],
};

function nowStr() { return dayjs().format('YYYY-MM-DD HH:mm:ss'); }

function resetForm() {
    Object.assign(form, { cleaned_at: nowStr(), room_no: '', acceptance: '', status: 'pending', remark: '' });
}
function openCreate() {
    resetForm();
    dialog.isEdit = false; dialog.editId = null; dialog.visible = true;
}
function openEdit(row) {
    resetForm();
    Object.assign(form, {
        cleaned_at: row.cleaned_at, room_no: row.room_no || '',
        acceptance: row.acceptance, status: row.status, remark: row.remark || '',
    });
    dialog.isEdit = true; dialog.editId = row.id; dialog.visible = true;
}

async function onSubmit() {
    await formRef.value.validate();
    dialog.saving = true;
    try {
        const payload = {
            cleaned_at: form.cleaned_at, room_no: form.room_no, acceptance: form.acceptance,
            status: form.status, remark: form.remark || null,
        };
        if (dialog.isEdit) {
            await roomCleaningApi.update(dialog.editId, payload);
            ElMessage.success('已保存');
        } else {
            await roomCleaningApi.store(payload);
            ElMessage.success('已登记');
        }
        dialog.visible = false;
        load(1);
    } finally {
        dialog.saving = false;
    }
}

function openDetail(row) {
    detail.row = row;
    detail.visible = true;
}
const detail = reactive({ visible: false, row: null });

async function onDelete(row) {
    try {
        await ElMessageBox.confirm(`确认删除「${row.room_no}」这条保洁记录？`, '提示', { type: 'warning' });
    } catch { return; }
    try {
        await roomCleaningApi.destroy(row.id);
        ElMessage.success('已删除');
        load();
    } catch {
        ElMessage.error('删除失败');
    }
}

async function loadOptions() {
    try {
        const res = await roomCleaningApi.options();
        acceptances.value = res.data.acceptances || [];
        statuses.value = res.data.statuses || [];
    } catch { /* 字典失败不影响主流程 */ }
    try {
        const res = await roomApi.all();
        roomOptions.value = (res.data || []).filter((r) => !!r.room_no);
    } catch { /* 房源加载失败时仍可手输房间号 */ }
}

onMounted(() => { loadOptions(); load(1); });
</script>
