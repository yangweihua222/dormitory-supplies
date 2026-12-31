<template>
  <div class="qt-page">
    <!-- 搜索条（原型：报修地点 / 报修类别 / 日期 + 查询 + 导出 + 新增报修） -->
    <div class="qt-filter-bar">
      <div class="qt-filter">
        <span class="qt-filter-label">报修地点</span>
        <el-input v-model.trim="query.location" placeholder="请输入" clearable style="width:160px" @keyup.enter="search" />
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">报修类别</span>
        <el-select v-model="query.category" placeholder="全部" clearable style="width:140px">
          <el-option v-for="c in categories" :key="c.value" :label="c.label" :value="c.value" />
        </el-select>
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">日期</span>
        <el-date-picker v-model="query.date" type="date" value-format="YYYY-MM-DD" placeholder="请选择" style="width:160px" />
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">维修情况</span>
        <el-select v-model="query.repair_status" placeholder="全部" clearable style="width:140px">
          <el-option v-for="s in filterStatuses" :key="s.value" :label="s.label" :value="s.value" />
        </el-select>
      </div>
      <el-button type="primary" @click="search"><QtIcon name="search" :size="13" />&nbsp;查询</el-button>
      <el-button @click="onExport"><QtIcon name="download" :size="13" />&nbsp;导出</el-button>
      <el-button @click="onExportToday"><QtIcon name="download" :size="13" />&nbsp;当日报修汇总记录</el-button>
      <el-button type="primary" style="margin-left:auto;" @click="openCreate">
        <QtIcon name="plus" :size="13" />&nbsp;新增报修
      </el-button>
    </div>

    <!-- 列表 -->
    <div class="qt-table-wrap">
      <el-table :data="rows" v-loading="loading" style="width:100%">
        <el-table-column type="index" label="序号" width="70" :index="(i) => (query.page - 1) * query.pageSize + i + 1" />
        <el-table-column prop="report_date" label="日期" min-width="80" />
        <el-table-column prop="reporter" label="填报人" min-width="100">
          <template #default="{ row }"><span>{{ row.reporter || '—' }}</span></template>
        </el-table-column>
        <el-table-column prop="location" label="报修地点" min-width="85" />
        <el-table-column label="报修类别" min-width="70">
          <template #default="{ row }">
            <el-tag type="info" disable-transitions>{{ row.category_label }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="sub_category" label="报修项目" min-width="90" />
        <el-table-column prop="description" label="问题描述" min-width="120" show-overflow-tooltip>
          <template #default="{ row }"><span>{{ row.description || '—' }}</span></template>
        </el-table-column>
        <el-table-column prop="repair_date" label="维修日期" min-width="85">
          <template #default="{ row }"><span>{{ row.repair_date || '—' }}</span></template>
        </el-table-column>
        <el-table-column prop="appoint_text" label="预约时间" min-width="105">
          <template #default="{ row }"><span>{{ row.appoint_text || '—' }}</span></template>
        </el-table-column>
        <el-table-column prop="agree_text" label="同意代修" min-width="75" />
        <el-table-column prop="contact" label="报修人联系方式" min-width="115" />
        <el-table-column prop="report_text" label="上报平台" min-width="75" />
        <el-table-column label="跟修人" min-width="75">
          <template #default="{ row }"><span>{{ row.follower || '—' }}</span></template>
        </el-table-column>
        <el-table-column label="维修情况" min-width="80">
          <template #default="{ row }">
            <el-tag :type="row.repair_status_type" disable-transitions>{{ row.repair_status_label }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="created_at" label="创建时间" min-width="115" />
        <el-table-column prop="updated_at" label="修改时间" min-width="115" />
        <el-table-column label="操作" width="150" fixed="right">
          <template #default="{ row }">
            <div class="row-actions">
              <a v-if="canManage(row) || isFollowerOf(row)" class="qt-link" @click="openEdit(row)"><QtIcon name="edit" :size="13" /> {{ canManage(row) ? '编辑' : '维修情况' }}</a>
              <a v-if="isManager" class="qt-link danger" @click="onDelete(row)">
                <QtIcon name="trash" :size="13" /> 删除
              </a>
            </div>
          </template>
        </el-table-column>
        <template #empty><el-empty description="暂无报修记录" /></template>
      </el-table>

      <div style="display:flex;justify-content:flex-end;margin-top:14px;">
        <el-pagination background layout="total, sizes, prev, pager, next" :page-sizes="[10, 15, 20, 30]" :total="total"
          :page-size="query.pageSize" :current-page="query.page"
          @size-change="(size) => { query.pageSize = size; query.page = 1; load(1); }" @current-change="(p) => load(p)" />
      </div>
    </div>

    <!-- 新增/编辑弹窗 -->
    <el-dialog v-model="dialog.visible" :title="dialog.isEdit ? (dialog.statusOnly ? '修改维修情况' : '编辑报修') : '报修登记'"
      width="900px" :close-on-click-modal="false" destroy-on-close>
      <el-alert v-if="dialog.isEdit && dialog.statusOnly" title="跟修人仅可修改该条报修的「维修情况」" type="info" :closable="false" show-icon
        style="margin-bottom:14px;" />
      <el-alert v-else-if="restrictTip" :title="restrictTip" type="warning" :closable="false" show-icon
        style="margin-bottom:14px;" />

      <el-form ref="formRef" class="repair-form" :model="form" :rules="rules" label-width="110px" label-position="left">
        <template v-if="!dialog.statusOnly">
          <div class="form-grid-2 form-grid-top">
          <el-form-item label="报修日期" prop="report_date">
            <el-date-picker v-model="form.report_date" type="date" value-format="YYYY-MM-DD"
              placeholder="请选择" style="width:100%" />
          </el-form-item>
          <el-form-item label="报修地点" prop="location_type">
            <div class="location-fields">
              <el-select v-model="form.location_type" placeholder="请选择" style="width:120px;flex-shrink:0">
                <el-option v-for="item in locationTypes" :key="item" :label="item" :value="item" />
              </el-select>
              <el-input v-if="form.location_type === '房间号'" v-model.trim="form.room_no" placeholder="如：A栋301室" style="flex:1;min-width:0" />
            </div>
          </el-form-item>
          <el-form-item label="报修类别" prop="category">
            <el-select v-model="form.category" placeholder="请选择" style="width:100%"
              @change="onCategoryChange">
              <el-option v-for="c in categories" :key="c.value" :label="c.label" :value="c.value" />
            </el-select>
          </el-form-item>
          <el-form-item label="报修项目" prop="sub_category">
            <el-select v-model="form.sub_category" placeholder="请选择" style="width:100%">
              <el-option v-for="s in subOptions" :key="s" :label="s" :value="s" />
            </el-select>
          </el-form-item>
        </div>

        <el-form-item label="问题描述" prop="description">
          <el-input v-model.trim="form.description" type="textarea" :rows="2"
            placeholder="请详细描述报修问题" />
        </el-form-item>

        <div class="form-grid-2">          <el-form-item label="维修日期" prop="repair_date">
            <el-date-picker v-model="form.repair_date" type="date" value-format="YYYY-MM-DD"
              placeholder="请选择" style="width:100%" />
          </el-form-item>
          <el-form-item label="预约时间" prop="appoint_period">
            <el-radio-group v-model="form.appoint_period">
              <el-radio v-for="p in periods" :key="p.value" :value="p.value">{{ p.label }}</el-radio>
            </el-radio-group>
          </el-form-item>
          <el-form-item label="是否同意代修" prop="is_agree_proxy">
            <el-radio-group v-model="form.is_agree_proxy">
              <el-radio :value="true">同意</el-radio>
              <el-radio :value="false">不同意</el-radio>
            </el-radio-group>
          </el-form-item>
          <el-form-item label="报修人联系方式" prop="contact">
            <el-input v-model.trim="form.contact" placeholder="请输入手机号" />
          </el-form-item>
          <el-form-item label="是否上报平台" prop="is_reported_platform">
            <el-radio-group v-model="form.is_reported_platform">
              <el-radio :value="true">是</el-radio>
              <el-radio :value="false">否</el-radio>
            </el-radio-group>
          </el-form-item>
          <el-form-item label="跟修人" prop="follower_id">
            <el-select v-model="form.follower_id" placeholder="请选择" clearable style="width:100%">
              <el-option v-for="u in followers" :key="u.id" :label="u.name" :value="u.id" />
            </el-select>
          </el-form-item>
        </div>
        </template>

        <el-form-item label="维修情况" prop="repair_status">
          <el-select v-model="form.repair_status" placeholder="请选择" style="width:200px" :disabled="dialog.statusOnly ? false : !canEditStatus">
            <el-option v-for="s in statuses" :key="s.value" :label="s.label" :value="s.value" />
          </el-select>
          <span v-if="!dialog.statusOnly && !canEditStatus" class="field-tip">仅管理员与跟修人可改（跟修人选为自己即可编辑）</span>
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="dialog.visible = false">取 消</el-button>
        <el-button type="primary" :loading="dialog.saving" @click="onSave">保 存</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref, onActivated} from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { repairApi } from '../api/repair';
import { useAuthStore } from '../stores/auth';
import { exportRepairFormPdf } from '../utils/repairPdf';
import QtIcon from '../components/QtIcon.vue';

const auth = useAuthStore();

const rows = ref([]);
const total = ref(0);
const loading = ref(false);
const categories = ref([]);
const subMap = ref({});
const statuses = ref([]);
// 筛选下拉：工作人员不展示「已完成」（后端对工作人员也不返回已完成数据），编辑弹窗仍用全量 statuses
const filterStatuses = computed(() => auth.isAdmin ? statuses.value : statuses.value.filter((s) => s.value !== 'done'));
const periods = ref([]);
/** 跟修人下拉（维修待办只派给所选跟修人本人） */
const followers = ref([]);
/** 能否修改「维修情况」：管理员始终可改；其余人仅当表单当前跟修人是自己时可改（含把跟修人改成自己） */
const canEditStatus = computed(() => {
    if (auth.isAdmin) return true;
    return !!form.follower_id && !!auth.user?.id
        && Number(form.follower_id) === Number(auth.user.id);
});
const restrictTip = computed(() => {
    if (!canEditStatus.value) return '「维修情况」仅管理员与跟修人可修改：把「跟修人」选为自己即可编辑，其余字段可正常编辑。';
    return '';
});

/** 编辑权限（2026-12-31）：管理员/主管任意条；普通人员仅本人填报的记录。删除仅管理员/主管（工作人员无删除按钮） */
const isManager = computed(() => ['admin', 'supervisor'].includes(auth.user?.identity));
function canManage(row) {
    return isManager.value || (!!auth.user?.id && Number(row.reporter_id) === Number(auth.user.id));
}
/** 该条报修的跟修人是否本人（非填报人/管理员时，仅可修改「维修情况」） */
function isFollowerOf(row) {
    return !!row.follower_id && !!auth.user?.id && Number(row.follower_id) === Number(auth.user.id);
}

const query = reactive({ location: '', category: '', date: '', repair_status: '', page: 1, pageSize: 10 });

async function load(page = 1) {
    query.page = page;
    loading.value = true;
    try {
        const res = await repairApi.list(query);
        rows.value = res.data.list || [];
        total.value = res.data.total || 0;
    } finally {
        loading.value = false;
    }
}
function search() { load(1); }

const formRef = ref();
const dialog = reactive({ visible: false, isEdit: false, saving: false, editId: null, statusOnly: false });
const locationTypes = ['房间号', '公共区域', '办公区', '设施'];
const form = reactive({
    report_date: '', location_type: '', room_no: '', category: '', sub_category: '', description: '',
    repair_date: '', appoint_period: 'am', is_agree_proxy: true, contact: '',
    is_reported_platform: false, follower_id: null, repair_status: 'pending',
});

const subOptions = computed(() => (subMap.value[form.category] || []));

const rules = {
    report_date: [{ required: true, message: '请选择报修日期', trigger: 'change' }],
    location_type: [
        { required: true, message: '请选择报修地点', trigger: 'change' },
        { validator: (_rule, value, callback) => {
            if (value === '房间号' && !form.room_no.trim()) callback(new Error('请填写具体房间号'));
            else callback();
        }, trigger: 'blur' },
    ],
    category: [{ required: true, message: '请选择报修类别', trigger: 'change' }],
    sub_category: [{ required: true, message: '请选择报修项目', trigger: 'change' }],
    description: [{ required: true, message: '请填写问题描述', trigger: 'blur' }],
    appoint_period: [{ required: true, message: '请选择预约时间', trigger: 'change' }],
    contact: [{ required: true, message: '请填写报修人联系方式', trigger: 'blur' }],
};

function onCategoryChange() {
    const list = subMap.value[form.category] || [];
    form.sub_category = list[0] || '';
}

function today() {
    return new Date().toISOString().slice(0, 10);
}

function openCreate() {
    dialog.isEdit = false;
    dialog.editId = null;
    dialog.statusOnly = false;
    Object.assign(form, {
        report_date: today(), location_type: '', room_no: '', category: categories.value[0]?.value || '',
        sub_category: '', description: '', repair_date: '', appoint_period: 'am',
        is_agree_proxy: true, contact: '', is_reported_platform: false,
        follower_id: null, repair_status: 'pending',
    });
    onCategoryChange();
    dialog.visible = true;
}

function openEdit(row) {
    dialog.isEdit = true;
    dialog.editId = row.id;
    // 跟修人（非填报人/管理员）只弹「维修情况」小表单，其余字段不可见不可改
    dialog.statusOnly = !canManage(row) && isFollowerOf(row);
    const location = row.location || '';
    const matchedType = locationTypes.find(type => location === type || location.startsWith(`${type}：`));
    const roomNo = matchedType === '房间号' && location.startsWith('房间号：')
        ? location.slice('房间号：'.length)
        : (!matchedType ? location : '');
    Object.assign(form, {
        report_date: row.report_date,
        location_type: matchedType || '房间号',
        room_no: roomNo,
        category: row.category,
        sub_category: row.sub_category,
        description: row.description || '',
        repair_date: row.repair_date || '',
        appoint_period: row.appoint_period || 'am',
        is_agree_proxy: !!row.is_agree_proxy,
        contact: row.contact || '',
        is_reported_platform: !!row.is_reported_platform,
        follower_id: row.follower_id ?? null,
        repair_status: row.repair_status,
    });
    dialog.visible = true;
}

async function onSave() {
    // 跟修人仅改维修情况：提交单字段，不走整体表单校验
    if (dialog.statusOnly) {
        if (!form.repair_status) return;
        dialog.saving = true;
        try {
            await repairApi.update(dialog.editId, { repair_status: form.repair_status });
            ElMessage.success('已保存');
            dialog.visible = false;
            load(query.page);
        } finally { dialog.saving = false; }
        return;
    }

    await formRef.value.validate();

    // 仅管理员与该条跟修人可提交「维修情况」；其余人照常提交其余字段
    const payload = {
        report_date: form.report_date,
        location: form.location_type === '房间号'
            ? `房间号：${form.room_no.trim()}`
            : form.location_type,
        category: form.category,
        sub_category: form.sub_category,
        description: form.description,
        repair_date: form.repair_date || null,
        appoint_period: form.appoint_period,
        is_agree_proxy: form.is_agree_proxy,
        contact: form.contact,
        is_reported_platform: form.is_reported_platform,
        follower_id: form.follower_id ?? null,
        ...(canEditStatus.value ? { repair_status: form.repair_status } : {}),
    };

    dialog.saving = true;
    try {
        if (dialog.isEdit) {
            await repairApi.update(dialog.editId, payload);
            ElMessage.success('已保存');
        } else {
            await repairApi.store(payload);
            const followerName = followers.value.find((item) => item.id === form.follower_id)?.name;
            ElMessage.success(form.follower_id ? `已添加，已向${followerName || '跟修人'}发送待办` : '已添加');
        }
        dialog.visible = false;
        load(query.page);
    } catch (e) {
        if (e?.data?.errors) {
            const errs = e.data.errors;
            formRef.value.fields?.forEach((f) => {
                const msg = errs[f.prop]?.[0];
                if (msg) { f.validateMessage = msg; f.validateState = 'error'; }
            });
        }
    } finally {
        dialog.saving = false;
    }
}

async function onDelete(row) {
    await ElMessageBox.confirm(`确定删除「${row.location}」的报修记录吗？`, '提示', { type: 'warning' });
    await repairApi.destroy(row.id);
    ElMessage.success('已删除');
    load(query.page);
}

async function exportRepairs(params, exportDate) {
    try {
        const res = await repairApi.exportRows(params);
        const rows = res?.data || [];
        await exportRepairFormPdf(rows, `国际学生公寓报修登记表_${exportDate}`);
        ElMessage.success('导出成功');
    } catch {
        ElMessage.error('导出失败，请重试');
    }
}

function onExport() {
    return exportRepairs({
        location: query.location || undefined,
        category: query.category || undefined,
        date: query.date || undefined,
        repair_status: query.repair_status || undefined,
    }, new Date().toISOString().slice(0, 10));
}

function onExportToday() {
    const date = today();
    return exportRepairs({ date }, date);
}

onMounted(async () => {
    const opt = await repairApi.options();
    categories.value = opt.data.categories || [];
    subMap.value = opt.data.sub_categories || {};
    statuses.value = opt.data.statuses || [];
    periods.value = opt.data.periods || [];
    followers.value = opt.data.followers || [];
    load();
});

// keep-alive 缓存页再次激活时静默刷新数据（首次挂载由 onMounted 加载，跳过避免重复请求）
let _qtActivated = false;
onActivated(() => {
    if (!_qtActivated) { _qtActivated = true; return; }
    load();
});
</script>

<style scoped>
.form-grid-2 {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
    gap: 0 16px;
}
.form-grid-top {
    grid-template-columns: minmax(0, 0.8fr) minmax(0, 1.2fr);
}
.location-fields {
    display: flex;
    gap: 8px;
    width: 100%;
}
.row-actions {
    display: flex;
    align-items: center;
    flex-wrap: nowrap;
    gap: 8px;
    white-space: nowrap;
}
.repair-form :deep(.el-form-item__label) {
    justify-content: flex-start;
    text-align: left;
    white-space: nowrap;
}
.field-tip {
    margin-left: 10px;
    font-size: 12px;
    color: var(--text-muted);
}
.field-tip.line {
    display: block;
    margin-left: 0;
    margin-top: 4px;
    line-height: 1.5;
}
.qt-link.muted {
    color: var(--text-muted);
    cursor: not-allowed;
}
</style>
