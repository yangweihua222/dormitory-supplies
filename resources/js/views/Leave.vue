<template>
  <div class="qt-page">
    <!-- 审批状态 tab：待审批 / 已审批（已审批=同意+拒绝） -->
    <el-tabs v-model="query.tab" class="lv-tabs" @tab-change="onTabChange">
      <el-tab-pane label="待审批" name="pending" />
      <el-tab-pane label="已审批" name="approved" />
    </el-tabs>

    <!-- 筛选条（原型：请假人 + 状态 + 申请时间 + 查询 + 申请请假） -->
    <div class="qt-filter-bar">
      <!-- 请假人筛选：工作人员的数据范围固定为本人，筛选无意义，不对其显示 -->
      <div v-if="!isStaff" class="qt-filter">
        <span class="qt-filter-label">请假人</span>
        <el-select v-model="query.user_id" placeholder="全部" clearable filterable style="width:150px">
          <el-option v-for="u in users" :key="u.id" :label="u.username" :value="u.id" />
        </el-select>
      </div>
      <!-- 状态筛选：仅在「已审批」tab 下展示（细分同意/拒绝），待审批 tab 全是待审批无需再筛 -->
      <div v-if="query.tab === 'approved'" class="qt-filter">
        <span class="qt-filter-label">状态</span>
        <el-select v-model="query.status" placeholder="全部" clearable style="width:130px">
          <el-option v-for="s in approvedStatuses" :key="s.value" :label="s.label" :value="s.value" />
        </el-select>
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">申请时间</span>
        <el-date-picker v-model="query.applied_date" type="date" placeholder="选择日期"
          value-format="YYYY-MM-DD" clearable style="width:180px" />
      </div>
      <el-button type="primary" @click="search"><QtIcon name="search" :size="13" />&nbsp;查询</el-button>
      <el-button @click="onExport"><QtIcon name="download" :size="13" />&nbsp;导出 Excel</el-button>
      <el-button type="primary" style="margin-left:auto;" @click="openCreate">
        <QtIcon name="plus" :size="13" />&nbsp;申请请假
      </el-button>
    </div>

    <!-- 列表（原型：请假人 | 类型 | 申请时间 | 理由 | 请假时间范围 | 图片 | 替班人员 | 审批人 | 状态 | 审批时间 | 创建/修改时间 | 操作） -->
    <div class="qt-table-wrap">
      <el-table class="lv-table" :data="rows" v-loading="loading" style="width:100%">
        <el-table-column type="index" label="序号" width="70" :index="(i) => (query.page - 1) * query.pageSize + i + 1" />
        <el-table-column prop="username" label="请假人" min-width="90" />
        <el-table-column label="类型" min-width="80">
          <template #default="{ row }">
            <el-tag type="primary" disable-transitions>{{ row.type_label }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="applied_at" label="申请时间" min-width="125" />
        <el-table-column prop="time_range" label="请假时间范围" min-width="160" />
        <el-table-column label="图片" min-width="80">
          <template #default="{ row }">
            <template v-if="row.images && row.images.length">
              <el-image v-for="(u, i) in row.images" :key="u" :src="u"
                :preview-src-list="row.images" :initial-index="i"
                fit="cover" class="lv-thumb" hide-on-click-modal preview-teleported />
            </template>
            <el-tag v-else type="info" disable-transitions>无</el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="substitute" label="替班人员" min-width="85">
          <template #default="{ row }"><span>{{ row.substitute || '—' }}</span></template>
        </el-table-column>
        <el-table-column prop="approver" label="审批人" min-width="85">
          <template #default="{ row }"><span>{{ row.approver || '—' }}</span></template>
        </el-table-column>
        <el-table-column label="状态" min-width="80">
          <template #default="{ row }">
            <el-tag :type="row.status_tag" disable-transitions>{{ row.status_label }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="approved_at" label="审批时间" min-width="125">
          <template #default="{ row }"><span>{{ row.approved_at || '—' }}</span></template>
        </el-table-column>
        <el-table-column prop="created_at" label="创建时间" min-width="125" />
        <el-table-column label="操作" width="260" fixed="right" class-name="lv-ops-col">
          <template #default="{ row }">
            <a class="qt-link" @click="openDetail(row)"><QtIcon name="eye" :size="13" /> 详情</a>
            <a class="qt-link" @click="openEdit(row)"><QtIcon name="edit" :size="13" /> 编辑</a>
            <template v-if="row.status === 'pending' && isAdmin">
              <a class="qt-link" @click="onApprove(row)">同意</a>
              <a class="qt-link danger" @click="onReject(row)">拒绝</a>
            </template>
            <a class="qt-link danger" @click="onDelete(row)"><QtIcon name="trash" :size="13" /> 删除</a>
          </template>
        </el-table-column>
        <template #empty><el-empty description="暂无请假记录" /></template>
      </el-table>

      <div style="display:flex;justify-content:flex-end;margin-top:14px;">
        <el-pagination background layout="total, sizes, prev, pager, next" :page-sizes="[10, 15, 20, 30]" :total="total"
          :page-size="query.pageSize" :current-page="query.page"
          @size-change="(size) => { query.pageSize = size; query.page = 1; load(1); }" @current-change="(p) => load(p)" />
      </div>
    </div>

    <LeaveFormDialog ref="leaveFormRef" @saved="load(query.page)" />

    <!-- 请假详情（只读） -->
    <el-dialog v-model="detailDialog.visible" title="请假详情" width="640px" destroy-on-close>
      <el-descriptions :column="2" border size="small" class="lv-detail-desc">
        <el-descriptions-item label="请假人">{{ detailRow?.username || '—' }}</el-descriptions-item>
        <el-descriptions-item label="类型">{{ detailRow?.type_label || '—' }}</el-descriptions-item>
        <el-descriptions-item label="申请时间">{{ detailRow?.applied_at || '—' }}</el-descriptions-item>
        <el-descriptions-item label="请假时间范围">{{ detailRow?.time_range || '—' }}</el-descriptions-item>
        <el-descriptions-item label="替班人员">{{ detailRow?.substitute || '—' }}</el-descriptions-item>
        <el-descriptions-item label="审批人">{{ detailRow?.approver || '—' }}</el-descriptions-item>
        <el-descriptions-item label="状态">{{ detailRow?.status_label || '—' }}</el-descriptions-item>
        <el-descriptions-item label="审批时间">{{ detailRow?.approved_at || '—' }}</el-descriptions-item>
        <el-descriptions-item label="创建时间">{{ detailRow?.created_at || '—' }}</el-descriptions-item>
        <el-descriptions-item label="理由" :span="2">{{ detailRow?.reason || '—' }}</el-descriptions-item>
        <el-descriptions-item label="图片" :span="2">
          <template v-if="detailRow?.images?.length">
            <el-image v-for="(u, i) in detailRow.images" :key="u" :src="u"
              :preview-src-list="detailRow.images" :initial-index="i"
              fit="cover" class="lv-thumb" hide-on-click-modal preview-teleported />
          </template>
          <span v-else>无</span>
        </el-descriptions-item>
      </el-descriptions>
      <template #footer>
        <el-button type="primary" @click="detailDialog.visible = false">关 闭</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref, onActivated} from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { leaveApi } from '../api/leave';
import { useAuthStore } from '../stores/auth';
import QtIcon from '../components/QtIcon.vue';
import LeaveFormDialog from '../components/LeaveFormDialog.vue';

const auth = useAuthStore();
const leaveFormRef = ref();
const isAdmin = computed(() => !!auth.user?.is_admin);
// 数据范围：工作人员只看本人，管理员与主管看全部
const isStaff = computed(() => auth.user?.identity === 'staff');

const rows = ref([]);
const total = ref(0);
const loading = ref(false);
const users = ref([]);
const statuses = ref([]);
const query = reactive({ tab: 'pending', user_id: '', status: '', applied_date: '', page: 1, pageSize: 10 });
// 「已审批」tab 的状态下拉只给同意/拒绝（待审批由 tab 本身表达）
const approvedStatuses = computed(() => statuses.value.filter((s) => s.value !== 'pending'));
// tab 决定状态过滤：待审批=pending；已审批=同意+拒绝（可再被状态下拉细分）
const statusParam = computed(() => query.tab === 'pending'
    ? 'pending'
    : (query.status || 'approved,rejected'));

async function load(page = 1) {
    query.page = page;
    loading.value = true;
    try {
        const res = await leaveApi.list({
            page: query.page,
            pageSize: query.pageSize,
            user_id: (!isStaff.value && query.user_id) || undefined,
            status: statusParam.value,
            applied_date: query.applied_date || undefined,
        });
        rows.value = res.data.list || [];
        total.value = res.data.total || 0;
    } finally {
        loading.value = false;
    }
}

function onTabChange() {
    query.status = '';
    load(1);
}

function search() {
    load(1);
}

async function onExport() {
    try {
        const res = await leaveApi.export({
            user_id: (!isStaff.value && query.user_id) || undefined,
            status: statusParam.value,
            applied_date: query.applied_date || undefined,
        });
        const blob = new Blob([res], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' });
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = `请假导出_${new Date().toISOString().slice(0, 10)}.xlsx`;
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        URL.revokeObjectURL(url);
        ElMessage.success('导出成功');
    } catch {
        ElMessage.error('导出失败，请重试');
    }
}

async function loadOptions() {
    const res = await leaveApi.options();
    users.value = res.data.users || [];
    statuses.value = res.data.statuses || [];
}

function openCreate() { leaveFormRef.value?.openCreate(); }
function openEdit(row) { leaveFormRef.value?.openEdit(row); }

const detailDialog = reactive({ visible: false });
const detailRow = ref(null);

function openDetail(row) {
    detailRow.value = row;
    detailDialog.visible = true;
}
async function onApprove(row) {
    await ElMessageBox.confirm(
        `同意 ${row.username} 的${row.type_label}（${row.time_range}）？通过后其排班状态将置为「请假」。`,
        '审批确认', { type: 'warning' }
    );
    const res = await leaveApi.approve(row.id);
    ElMessage.success(res.message || '已同意');
    load(query.page);
    auth.refreshPendingCounts(); // 待审批数变化，刷新侧边栏请假角标
}

async function onReject(row) {
    await ElMessageBox.confirm(`拒绝 ${row.username} 的${row.type_label}申请吗？`, '审批确认', { type: 'warning' });
    const res = await leaveApi.reject(row.id);
    ElMessage.success(res.message || '已拒绝');
    load(query.page);
    auth.refreshPendingCounts();
}

async function onDelete(row) {
    await ElMessageBox.confirm(`确定删除 ${row.username} ${row.time_range} 的请假申请吗？`, '提示', { type: 'warning' });
    await leaveApi.destroy(row.id);
    ElMessage.success('已删除');
    load(query.page);
    auth.refreshPendingCounts();
}

onMounted(async () => {
    await loadOptions();
    load();
});

// keep-alive 缓存页再次激活时静默刷新数据
let _qtActivated = false;
onActivated(() => {
    if (!_qtActivated) { _qtActivated = true; return; }
    load();
});
</script>

<style scoped>
.lv-tabs { margin-bottom: 4px; }
.lv-tabs :deep(.el-tabs__header) { margin-bottom: 0; }

.lv-thumb {
    width: 34px;
    height: 34px;
    border-radius: 4px;
    margin-right: 4px;
    vertical-align: middle;
}

/* 请假列表：隐藏横向滚动条视觉（保留滚动能力，小屏仍可横向滑动看全列） */
.lv-table :deep(.el-scrollbar__bar.is-horizontal) { display: none; }
.lv-table :deep(.el-scrollbar__wrap) { scrollbar-width: none; -ms-overflow-style: none; }
.lv-table :deep(.el-scrollbar__wrap::-webkit-scrollbar) { display: none; }
/* 操作列按钮排成一行：缩小间距、禁止换行 */
.lv-table :deep(.lv-ops-col .cell) { white-space: nowrap; }
.lv-table :deep(.lv-ops-col .qt-link) { margin-right: 6px; }
.lv-table :deep(.lv-ops-col .qt-link:last-child) { margin-right: 0; }
</style>
