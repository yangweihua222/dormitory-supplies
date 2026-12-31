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
          <el-option v-for="o in filterStatuses" :key="o.value" :label="o.label" :value="o.value" />
        </el-select>
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">日期</span>
        <el-date-picker v-model="query.date" type="date" value-format="YYYY-MM-DD" placeholder="请选择" style="width:150px" />
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">关键词</span>
        <el-input v-model.trim="query.keyword" placeholder="内容/单位/地点/问题" clearable style="width:180px" @keyup.enter="search" />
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
        <el-table-column label="检修时间" min-width="170">
          <template #default="{ row }"><span>{{ formatTime(row.check_at) }}</span></template>
        </el-table-column>
        <el-table-column prop="reporter" label="填报人" min-width="110" />
        <template v-if="query.type === 'pole'">
          <el-table-column prop="maintain_content" label="维护内容" min-width="180" show-overflow-tooltip />
          <el-table-column prop="maintain_unit" label="维护单位" min-width="130" />
          <el-table-column label="维护费用" min-width="110">
            <template #default="{ row }"><span>{{ row.maintain_cost != null ? '¥' + row.maintain_cost : '—' }}</span></template>
          </el-table-column>
        </template>
        <template v-if="query.type === 'facility'">
          <el-table-column prop="location" label="改造地点" min-width="110" />
          <el-table-column prop="problem_desc" label="问题描述" min-width="200" show-overflow-tooltip />
          <el-table-column label="是否提交申请" min-width="110">
            <template #default="{ row }"><span>{{ yesNoLabel(row.submitted) }}</span></template>
          </el-table-column>
          <el-table-column label="申请是否已通过" min-width="120">
            <template #default="{ row }"><span>{{ yesNoLabel(row.approved) }}</span></template>
          </el-table-column>
        </template>
        <el-table-column label="状态" min-width="100">
          <template #default="{ row }"><el-tag :type="row.status_tag" disable-transitions>{{ row.status_label }}</el-tag></template>
        </el-table-column>
        <el-table-column label="操作" width="190" fixed="right">
          <template #default="{ row }">
            <div class="row-actions">
              <a class="qt-link" @click="openDetail(row)"><QtIcon name="eye" :size="13" /> 详情</a>
              <a v-if="canManage(row)" class="qt-link" @click="openEdit(row)"><QtIcon name="edit" :size="13" /> 编辑</a>
              <a v-if="isManager" class="qt-link danger" @click="onDelete(row)"><QtIcon name="trash" :size="13" /> 删除</a>
            </div>
          </template>
        </el-table-column>
        <template #empty><el-empty :description="`暂无${activeTypeLabel}记录`" /></template>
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
        <el-form-item label="填报人">
          <el-input :model-value="form.reporter" disabled placeholder="当前登录人" />
        </el-form-item>
        <el-form-item v-if="dialog.isEdit" label="检修时间">
          <el-input :model-value="formatTime(form.check_at)" disabled />
        </el-form-item>
        <template v-if="form.type === 'pole'">
          <el-form-item label="维护内容" prop="maintain_content">
            <el-input v-model.trim="form.maintain_content" type="textarea" :rows="2" placeholder="选填" />
          </el-form-item>
          <el-form-item label="维护单位" prop="maintain_unit">
            <el-input v-model.trim="form.maintain_unit" placeholder="选填" />
          </el-form-item>
          <el-form-item label="维护费用" prop="maintain_cost">
            <el-input-number v-model="form.maintain_cost" :min="0" :precision="2" :controls="false" align="left" placeholder="选填" style="width:100%" />
          </el-form-item>
        </template>
        <template v-if="form.type === 'facility'">
          <el-form-item label="改造地点" prop="location">
            <el-select v-model="form.location" filterable allow-create default-first-option clearable
              placeholder="选择或输入房间号" style="width:100%">
              <el-option v-for="r in roomOptions" :key="r.room_no" :label="r.room_no" :value="r.room_no" />
            </el-select>
          </el-form-item>
          <el-form-item label="问题描述" prop="problem_desc">
            <el-input v-model.trim="form.problem_desc" type="textarea" :rows="2" placeholder="选填" />
          </el-form-item>
          <el-form-item label="是否提交申请" prop="submitted">
            <el-radio-group v-model="form.submitted">
              <el-radio v-for="o in yesNo" :key="o.value" :value="o.value">{{ o.label }}</el-radio>
            </el-radio-group>
          </el-form-item>
          <el-form-item label="申请是否已通过" prop="approved">
            <el-radio-group v-model="form.approved">
              <el-radio v-for="o in yesNo" :key="o.value" :value="o.value">{{ o.label }}</el-radio>
            </el-radio-group>
          </el-form-item>
        </template>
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
    <el-dialog v-model="detail.visible" title="维修跟修详情" width="540px">
      <el-descriptions :column="2" border v-if="detail.row">
        <el-descriptions-item label="类型">{{ detail.row.type_label }}</el-descriptions-item>
        <el-descriptions-item label="检修时间">{{ formatTime(detail.row.check_at) }}</el-descriptions-item>
        <template v-if="detail.row.type === 'pole'">
          <el-descriptions-item label="维护内容" :span="2">{{ detail.row.maintain_content || '—' }}</el-descriptions-item>
          <el-descriptions-item label="维护单位">{{ detail.row.maintain_unit || '—' }}</el-descriptions-item>
          <el-descriptions-item label="维护费用">{{ detail.row.maintain_cost != null ? '¥' + detail.row.maintain_cost : '—' }}</el-descriptions-item>
        </template>
        <template v-if="detail.row.type === 'facility'">
          <el-descriptions-item label="改造地点">{{ detail.row.location || '—' }}</el-descriptions-item>
          <el-descriptions-item label="是否提交申请">{{ yesNoLabel(detail.row.submitted) }}</el-descriptions-item>
          <el-descriptions-item label="问题描述" :span="2">{{ detail.row.problem_desc || '—' }}</el-descriptions-item>
          <el-descriptions-item label="申请是否已通过">{{ yesNoLabel(detail.row.approved) }}</el-descriptions-item>
        </template>
        <el-descriptions-item label="状态">{{ detail.row.status_label }}</el-descriptions-item>
        <el-descriptions-item label="填报人">{{ detail.row.reporter || '—' }}</el-descriptions-item>
        <el-descriptions-item label="备注" :span="2">{{ detail.row.remark || '—' }}</el-descriptions-item>
      </el-descriptions>
    </el-dialog>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref, onActivated} from 'vue';
import dayjs from 'dayjs';
import { ElMessage, ElMessageBox } from 'element-plus';
import QtIcon from '../components/QtIcon.vue';
import { repairFollowApi } from '../api/repairFollow';
import { roomApi } from '../api/room';
import { useAuthStore } from '../stores/auth';

const auth = useAuthStore();
const types = ref([]);
const statuses = ref([]);
// 筛选下拉：工作人员不展示「已完成」（后端对工作人员也不返回已完成数据），登记表单仍用全量 statuses
const filterStatuses = computed(() => auth.isAdmin ? statuses.value : statuses.value.filter((o) => o.value !== 'done'));
const yesNo = ref([]);
const roomOptions = ref([]);
const rows = ref([]);
const total = ref(0);
const loading = ref(false);
const exporting = ref(false);
const activeTab = ref('pole');
const query = reactive({ type: 'pole', status: '', date: '', keyword: '', page: 1, pageSize: 10 });

function formatTime(v) { return v ? dayjs(v).format('YYYY-MM-DD HH:mm:ss') : '—'; }
function yesNoLabel(v) { return v === 'yes' ? '是' : (v === 'no' ? '否' : '—'); }
const activeTypeLabel = computed(() => types.value.find((t) => t.value === activeTab.value)?.label || '');

/** 编辑权限（2026-12-31）：管理员/主管任意条；普通人员仅本人填报的记录。删除仅管理员/主管（工作人员无删除按钮） */
const isManager = computed(() => ['admin', 'supervisor'].includes(auth.user?.identity));
function canManage(row) {
    return isManager.value || (!!auth.user?.id && Number(row.reporter_id) === Number(auth.user.id));
}

async function load(page = 1) {
    query.page = page;
    loading.value = true;
    try {
        const res = await repairFollowApi.list(query);
        rows.value = res.data.list || [];
        total.value = res.data.total || 0;
    } finally {
        loading.value = false;
    }
}
function onTabChange(name) { query.type = name; load(1); }
function search() { load(1); }
function reset() { query.status = ''; query.date = ''; query.keyword = ''; load(1); }

async function onExport() {
    exporting.value = true;
    try {
        const params = {};
        if (query.type) params.type = query.type;
        if (query.status) params.status = query.status;
        if (query.date) params.date = query.date;
        if (query.keyword) params.keyword = query.keyword;
        const res = await repairFollowApi.export(params);
        const blob = res instanceof Blob ? res : new Blob([res?.data ?? res]);
        const disposition = res?.headers?.['content-disposition'] || '';
        const m = disposition.match(/filename\*=UTF-8''([^;]+)/);
        let name = '维修跟修.xlsx';
        if (m) { try { name = decodeURIComponent(m[1]); } catch { /* fallback */ } }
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
const emptyForm = () => ({
    type: activeTab.value, check_at: '',
    maintain_content: '', maintain_unit: '', maintain_cost: null,
    location: '', problem_desc: '', submitted: '', approved: '',
    status: 'pending', remark: '', reporter: auth.user?.username || '',
});
const form = reactive(emptyForm());
const dialogTitle = computed(() => (dialog.isEdit ? '编辑维修跟修' : `${activeTypeLabel.value}登记`));
const rules = { status: [{ required: true, message: '请选择状态', trigger: 'change' }] };

function openCreate() {
    Object.assign(form, emptyForm());
    dialog.isEdit = false; dialog.editId = null; dialog.visible = true;
}
function openEdit(row) {
    Object.assign(form, emptyForm(), {
        type: row.type, check_at: row.check_at,
        maintain_content: row.maintain_content || '', maintain_unit: row.maintain_unit || '',
        maintain_cost: row.maintain_cost != null ? Number(row.maintain_cost) : null,
        location: row.location || '', problem_desc: row.problem_desc || '',
        submitted: row.submitted || '', approved: row.approved || '',
        status: row.status, remark: row.remark || '',
        reporter: row.reporter || '—',
    });
    dialog.isEdit = true; dialog.editId = row.id; dialog.visible = true;
}

async function onSubmit() {
    await formRef.value.validate();
    dialog.saving = true;
    try {
        const payload = {
            type: form.type,
            maintain_content: form.maintain_content || null,
            maintain_unit: form.maintain_unit || null,
            maintain_cost: form.maintain_cost,
            location: form.location || null,
            problem_desc: form.problem_desc || null,
            submitted: form.submitted || null,
            approved: form.approved || null,
            status: form.status, remark: form.remark || null,
        };
        if (dialog.isEdit) {
            await repairFollowApi.update(dialog.editId, payload);
            ElMessage.success('已保存');
        } else {
            await repairFollowApi.store(payload);
            ElMessage.success('已登记');
        }
        dialog.visible = false;
        load(1);
    } finally {
        dialog.saving = false;
    }
}

const detail = reactive({ visible: false, row: null });
function openDetail(row) { detail.row = row; detail.visible = true; }

async function onDelete(row) {
    try {
        await ElMessageBox.confirm(`确认删除这条「${row.type_label}」记录？`, '提示', { type: 'warning' });
    } catch { return; }
    try {
        await repairFollowApi.destroy(row.id);
        ElMessage.success('已删除');
        load();
    } catch {
        ElMessage.error('删除失败');
    }
}

async function loadOptions() {
    try {
        const res = await repairFollowApi.options();
        types.value = res.data.types || [];
        statuses.value = res.data.statuses || [];
        yesNo.value = res.data.yesNo || [];
    } catch { /* 字典失败不影响主流程 */ }
    try {
        const res = await roomApi.all();
        roomOptions.value = (res.data || []).filter((r) => !!r.room_no);
    } catch { /* 房源加载失败时仍可手输 */ }
}

onMounted(() => { loadOptions(); load(1); });

// keep-alive 缓存页再次激活时静默刷新数据（首次挂载由 onMounted 加载，跳过避免重复请求）
let _qtActivated = false;
onActivated(() => {
    if (!_qtActivated) { _qtActivated = true; return; }
    load(1);
});
</script>
