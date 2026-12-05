<template>
  <div class="qt-page">
    <!-- 搜索条 -->
    <div class="qt-filter-bar">
      <div class="qt-filter">
        <span class="qt-filter-label">日期范围</span>
        <el-date-picker v-model="query.dateRange" type="daterange" range-separator="至" start-placeholder="开始日期"
          end-placeholder="结束日期" value-format="YYYY-MM-DD" format="YYYY-MM-DD" style="width:260px" />
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">状态</span>
        <el-select v-model="query.status" placeholder="全部" clearable style="width:120px">
          <el-option label="正常" value="normal" />
          <el-option label="迟到" value="late" />
          <el-option label="早退" value="early" />
          <el-option label="迟到+早退" value="late_early" />
          <el-option label="缺卡" value="absent" />
          <el-option label="请假" value="leave" />
          <el-option label="未签到" value="pending" />
          <el-option label="未签退" value="not_out" />
        </el-select>
      </div>
      <div v-if="!isStaff" class="qt-filter">
        <span class="qt-filter-label">人员</span>
        <el-select v-model="query.user_id" placeholder="全部" clearable filterable style="width:160px">
          <el-option v-for="u in userOptions" :key="u.id" :label="u.username" :value="u.id" />
        </el-select>
      </div>
      <el-button type="primary" @click="search"><QtIcon name="search" :size="13" />&nbsp;查询</el-button>
      <el-button @click="handleExport">
        <QtIcon name="download" :size="13" />&nbsp;导出
      </el-button>
      <el-button style="margin-left:auto;" @click="resetQuery">
        <QtIcon name="refresh" :size="13" />&nbsp;重置
      </el-button>
    </div>

    <!-- 列表 -->
    <div class="qt-table-wrap">
      <el-table :data="filteredRows" v-loading="loading" style="width:100%">
        <el-table-column type="index" label="序号" width="70" :index="(i) => (query.page - 1) * query.pageSize + i + 1" />
        <el-table-column prop="date" label="日期" min-width="110" />
        <el-table-column prop="username" label="签到人" min-width="110" />
        <el-table-column prop="shift_name" label="班次名称" min-width="130" />
        <el-table-column prop="plan_check_in" label="计划签到" min-width="110" />
        <el-table-column prop="plan_check_out" label="计划签退" min-width="150" />
        <el-table-column prop="check_in_at" label="签到时间" min-width="150" />
        <el-table-column prop="check_out_at" label="签退时间" min-width="150" />
        <el-table-column label="统计" min-width="200">
          <template #default="{ row }">
            <span v-if="row.late_minutes > 0" class="qt-tag qt-tag-warning" style="margin-right:6px;">迟到 {{ row.late_minutes }} 分钟</span>
            <span v-if="row.early_leave_minutes > 0" class="qt-tag qt-tag-warning" style="margin-right:6px;">早退 {{ row.early_leave_minutes }} 分钟</span>
            <span v-if="row.status === 'normal'" class="qt-tag qt-tag-success">正常</span>
            <span v-if="row.status === 'absent'" class="qt-tag qt-tag-danger">缺卡</span>
            <span v-if="row.status === 'leave'" class="qt-tag qt-tag-info">请假</span>
            <span v-if="row.status === 'pending'" class="qt-tag">未签到</span>
            <span v-if="row.status === 'not_out'" class="qt-tag qt-tag-warning">未签退</span>
          </template>
        </el-table-column>
        <el-table-column label="状态" min-width="120">
          <template #default="{ row }">
            <el-tag :type="statusTagType(row.status)" disable-transitions>{{ row.status_label }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="补卡" min-width="120">
          <template #default="{ row }">
            <el-tag v-if="row.makeup_status" size="small"
              :type="row.makeup_status === 'pending' ? 'warning' : (row.makeup_status === 'approved' ? 'success' : 'danger')"
              disable-transitions>{{ row.makeup_status_label }}</el-tag>
            <span v-else class="qt-muted">—</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" min-width="170" fixed="right">
          <template #default="{ row }">
            <el-button v-if="canMakeup(row)" link type="primary" size="small" @click="openMakeup(row)">
              <QtIcon name="plus" :size="12" />&nbsp;补卡
            </el-button>
            <el-button v-if="row.makeup_status === 'pending' && isAdmin" link type="success" size="small"
              @click="openApprove(row)">
              <QtIcon name="check" :size="12" />&nbsp;审批
            </el-button>
            <el-button v-if="row.makeup_status" link size="small" type="info" @click="openMakeupDetail(row)">详情</el-button>
            <span v-if="!canMakeup(row) && !row.makeup_status" class="qt-muted">—</span>
          </template>
        </el-table-column>
        <template #empty><el-empty description="暂无考勤记录" /></template>
      </el-table>

      <div style="display:flex;justify-content:flex-end;margin-top:14px;">
        <el-pagination background layout="total, sizes, prev, pager, next" :page-sizes="[10, 15, 20, 30]" :total="total"
          :page-size="query.pageSize" :current-page="query.page"
          @size-change="(size) => { query.pageSize = size; query.page = 1; load(1); }" @current-change="(p) => load(p)" />
      </div>
    </div>

    <!-- 补卡申请弹窗 -->
    <el-dialog v-model="makeup.visible" title="补卡申请" width="520px">
      <el-descriptions :column="1" size="small" border style="margin-bottom:14px">
        <el-descriptions-item label="日期">{{ makeup.form.date }}</el-descriptions-item>
        <el-descriptions-item label="班次">{{ makeup.form.shift_name }}</el-descriptions-item>
        <el-descriptions-item label="计划时间">{{ makeup.form.plan_label }}</el-descriptions-item>
        <el-descriptions-item label="当前状态">{{ makeup.form.status_label }}</el-descriptions-item>
      </el-descriptions>

      <el-form label-width="96px">
        <el-form-item label="补签到时间">
          <el-time-picker v-model="makeup.form.check_in_time" placeholder="选择签到时间" value-format="HH:mm:ss"
            style="width:100%" />
          <div class="qt-tip">缺卡时填写；只需补签退可留空</div>
        </el-form-item>
        <el-form-item label="补签退时间">
          <el-time-picker v-model="makeup.form.check_out_time" placeholder="选择签退时间" value-format="HH:mm:ss"
            style="width:100%" />
          <div class="qt-tip">只需补签到可留空；跨天班次的签退自动记为次日</div>
        </el-form-item>
        <el-form-item label="补卡原因" required>
          <el-input v-model="makeup.form.reason" type="textarea" :rows="3" maxlength="200" show-word-limit
            placeholder="请说明缺卡原因，例如：忘打卡、设备没电" />
        </el-form-item>
      </el-form>

      <div class="qt-tip qt-tip-warn">补卡时间将如实按班次的计划时间计算迟到 / 早退，提交后需管理员审批才生效。</div>

      <template #footer>
        <el-button @click="makeup.visible = false">取消</el-button>
        <el-button type="primary" :loading="makeup.saving" @click="submitMakeup">提交申请</el-button>
      </template>
    </el-dialog>

    <!-- 补卡审批弹窗 -->
    <el-dialog v-model="approve.visible" :title="approve.readonly ? '补卡详情' : '补卡审批'" width="520px">
      <el-descriptions :column="1" size="small" border>
        <el-descriptions-item label="申请人">{{ approve.row.username }}</el-descriptions-item>
        <el-descriptions-item label="日期">{{ approve.row.date }}</el-descriptions-item>
        <el-descriptions-item label="班次">{{ approve.row.shift_name }}</el-descriptions-item>
        <el-descriptions-item label="计划时间">
          {{ (approve.row.plan_check_in || '—') + ' ~ ' + (approve.row.plan_check_out || '—') }}
        </el-descriptions-item>
        <el-descriptions-item label="补签到">{{ approve.row.makeup_check_in_at || '—' }}</el-descriptions-item>
        <el-descriptions-item label="补签退">{{ approve.row.makeup_check_out_at || '—' }}</el-descriptions-item>
        <el-descriptions-item label="补卡原因">{{ approve.row.makeup_reason || '—' }}</el-descriptions-item>
        <el-descriptions-item label="状态">
          <el-tag size="small"
            :type="approve.row.makeup_status === 'pending' ? 'warning' : (approve.row.makeup_status === 'approved' ? 'success' : 'danger')"
            disable-transitions>{{ approve.row.makeup_status_label }}</el-tag>
        </el-descriptions-item>
        <el-descriptions-item v-if="approve.row.makeup_status === 'rejected'" label="驳回原因">
          {{ approve.row.makeup_reject_reason || '—' }}
        </el-descriptions-item>
      </el-descriptions>

      <el-form v-if="!approve.readonly" label-width="96px" style="margin-top:14px">
        <el-form-item label="驳回原因">
          <el-input v-model="approve.form.reject_reason" type="textarea" :rows="2" maxlength="200" show-word-limit
            placeholder="驳回时必填" />
        </el-form-item>
      </el-form>

      <template #footer>
        <el-button @click="approve.visible = false">关闭</el-button>
        <template v-if="!approve.readonly">
          <el-button type="danger" :loading="approve.saving" @click="submitDecide('reject')">驳回</el-button>
          <el-button type="primary" :loading="approve.saving" @click="submitDecide('approve')">通过并补卡</el-button>
        </template>
      </template>
    </el-dialog>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { ElMessage } from 'element-plus';
import { attendanceApi } from '../api/attendance';
import { useAuthStore } from '../stores/auth';
import http from '../api';
import QtIcon from '../components/QtIcon.vue';

const auth = useAuthStore();
const isAdmin = computed(() => !!auth.user?.is_admin);
// 数据范围：工作人员只看本人，管理员与主管看全部
const isStaff = computed(() => auth.user?.identity === 'staff');

const rows = ref([]);
const total = ref(0);
const loading = ref(false);
const userOptions = ref([]);

const today = new Date().toISOString().slice(0, 10);
const weekAgo = new Date(Date.now() - 6 * 24 * 60 * 60 * 1000).toISOString().slice(0, 10);

const query = reactive({
    dateRange: [weekAgo, today],
    status: '',
    user_id: '',
    page: 1,
    pageSize: 10,
});

const filteredRows = computed(() => {
    if (!query.status) return rows.value;
    return rows.value.filter((r) => r.status === query.status);
});

async function load(page = 1) {
    query.page = page;
    loading.value = true;
    try {
        const [start_date, end_date] = query.dateRange || [weekAgo, today];
        const params = {
            start_date,
            end_date,
            status: query.status,
            page,
            pageSize: query.pageSize,
        };
        if (!isStaff.value && query.user_id) params.user_id = query.user_id;

        const res = await attendanceApi.list(params);
        rows.value = res.data.list || [];
        total.value = res.data.total || 0;
    } finally {
        loading.value = false;
    }
}

function search() {
    load(1);
}

function resetQuery() {
    query.dateRange = [weekAgo, today];
    query.status = '';
    query.user_id = '';
    load(1);
}

function statusTagType(status) {
    return {
        normal: 'success',
        late: 'warning',
        early: 'warning',
        late_early: 'warning',
        absent: 'danger',
        leave: 'info',
        pending: '',
        not_out: 'warning',
    }[status] || '';
}

async function handleExport() {
    try {
        const [start_date, end_date] = query.dateRange || [weekAgo, today];
        const params = { start_date, end_date };
        if (!isStaff.value && query.user_id) params.user_id = query.user_id;

        const res = await attendanceApi.export(params);
        const blob = new Blob([res], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' });
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = `考勤表_${start_date}_${end_date}.xlsx`;
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        URL.revokeObjectURL(url);
        ElMessage.success('导出成功');
    } catch (e) {
        ElMessage.error('导出失败，请重试');
    }
}

async function loadUsers() {
    try {
        const res = await http.get('/users/options');
        userOptions.value = (res.code === 0 && res.data) || [];
    } catch (e) {
        // handled by interceptor
    }
}

/* ============ 补卡 ============ */

const makeup = reactive({
    visible: false,
    saving: false,
    row: null,
    form: {
        date: '',
        shift_name: '',
        plan_label: '',
        status_label: '',
        schedule_id: null,
        check_in_time: '',
        check_out_time: '',
        reason: '',
    },
});

/** 可补卡：缺卡 / 未签到 / 未签退，且尚未提交过申请（他人排班不可补） */
function canMakeup(row) {
    if (!row.can_makeup) return false;
    if (row.user_id !== auth.user?.id && !isAdmin.value) return false;

    return ['absent', 'pending', 'not_out'].includes(row.status);
}

function openMakeup(row) {
    makeup.row = row;
    Object.assign(makeup.form, {
        date: row.date,
        shift_name: row.shift_name,
        plan_label: `${row.plan_check_in || '—'} ~ ${row.plan_check_out || '—'}`,
        status_label: row.status_label,
        schedule_id: row.schedule_id,
        // 已签到只需要补签退，反之亦然
        check_in_time: row.check_in_at ? '' : '',
        check_out_time: '',
        reason: '',
    });
    makeup.visible = true;
}

async function submitMakeup() {
    if (!makeup.form.reason.trim()) {
        ElMessage.warning('请填写补卡原因');

        return;
    }
    if (!makeup.form.check_in_time && !makeup.form.check_out_time) {
        ElMessage.warning('请至少填写签到或签退时间');

        return;
    }

    makeup.saving = true;
    try {
        const payload = {
            schedule_id: makeup.form.schedule_id,
            reason: makeup.form.reason.trim(),
        };
        if (makeup.form.check_in_time) payload.check_in_at = `${makeup.form.date} ${makeup.form.check_in_time}`;
        if (makeup.form.check_out_time) payload.check_out_at = `${makeup.form.date} ${makeup.form.check_out_time}`;

        const res = await attendanceApi.makeupStore(payload);
        if (res.code === 0) {
            ElMessage.success(res.message || '补卡申请已提交');
            makeup.visible = false;
            await load();
        }
    } finally {
        makeup.saving = false;
    }
}

/* ============ 补卡审批 ============ */

const approve = reactive({
    visible: false,
    readonly: false,
    saving: false,
    row: {},
    form: { reject_reason: '' },
});

function openApprove(row) {
    approve.row = { ...row };
    approve.readonly = false;
    approve.form.reject_reason = '';
    approve.visible = true;
}

function openMakeupDetail(row) {
    approve.row = { ...row };
    approve.readonly = true;
    approve.visible = true;
}

async function submitDecide(decision) {
    if (decision === 'reject' && !approve.form.reject_reason.trim()) {
        ElMessage.warning('驳回时请填写原因');

        return;
    }

    approve.saving = true;
    try {
        // 通过时不传驳回原因（空串会被后端转成 null 触发 string 校验）；驳回时才带
        const payload = { decision };
        if (decision === 'reject') {
            payload.reject_reason = approve.form.reject_reason.trim();
        }
        const res = await attendanceApi.makeupDecide(approve.row.makeup_id, payload);
        if (res.code === 0) {
            ElMessage.success(res.message || '已处理');
            approve.visible = false;
            await load();
        }
    } finally {
        approve.saving = false;
    }
}

onMounted(() => {
    load();
    loadUsers();
});
</script>
