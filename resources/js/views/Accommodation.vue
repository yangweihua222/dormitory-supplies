<template>
  <div class="qt-page">
    <!-- 顶部搜索：搜在住学生 → 弹学生信息卡片；申请类型筛选申请单列表 -->
    <div class="qt-filter-bar">
      <div class="qt-filter">
        <span class="qt-filter-label">姓名/学号</span>
        <el-input v-model.trim="studentKeyword" placeholder="搜索在住学生" clearable style="width:220px" @keyup.enter="searchStudent" />
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">申请类型</span>
        <el-select v-model="query.type" placeholder="全部" clearable style="width:150px" @change="load(1)">
          <el-option v-for="t in typeOptions" :key="t.value" :label="t.label" :value="t.value" />
        </el-select>
      </div>
      <div v-if="canSeeAll" class="qt-filter">
        <span class="qt-filter-label">办理状态</span>
        <el-select v-model="query.status" placeholder="全部" clearable style="width:120px" @change="load(1)">
          <el-option label="待办理" value="pending" />
          <el-option label="已办理" value="processed" />
        </el-select>
      </div>
      <el-button @click="load(1)">刷新</el-button>
      <el-button type="primary" @click="searchStudent"><QtIcon name="search" :size="13" />&nbsp;查询学生</el-button>
      <el-button @click="openAccommodationHistory"><QtIcon name="history" :size="13" />&nbsp;查询记录</el-button>
      <el-button @click="onExport"><QtIcon name="download" :size="13" />&nbsp;导出申请</el-button>
    </div>

    <!-- 预操作单列表：管理员/主管看全部（含已办理）；工作人员/内保只看待办理 -->
    <div class="qt-table-wrap">
      <el-table :data="rows" v-loading="loading" style="width:100%">
        <el-table-column type="index" label="序号" width="70" :index="(i) => (query.page - 1) * query.pageSize + i + 1" />
        <el-table-column label="申请类型" min-width="120">
          <template #default="{ row }">
            <el-tag size="small" :type="row.type === 'checkin' ? 'success' : (row.type === 'transfer' ? 'primary' : 'warning')" disableTransitions>
              {{ row.type_label }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="student_no" label="学号" min-width="140" />
        <el-table-column prop="name" label="姓名" min-width="120" />
        <el-table-column prop="gender_label" label="性别" width="70" />
        <el-table-column label="原房间号" min-width="110">
          <template #default="{ row }"><span>{{ row.from_room_no || '—' }}</span></template>
        </el-table-column>
        <el-table-column label="目标房间/床位" min-width="150">
          <template #default="{ row }">
            <span>{{ row.type === 'checkout' ? '—' : (row.room_no || '—') }}<template v-if="row.type !== 'checkout' && row.bed_no"> / {{ row.bed_no }}号床</template></span>
          </template>
        </el-table-column>
        <el-table-column prop="created_by_name" label="创建人" min-width="110">
          <template #default="{ row }"><span>{{ row.created_by_name || '—' }}</span></template>
        </el-table-column>
        <el-table-column prop="created_at" label="创建时间" min-width="150" />
        <el-table-column v-if="canSeeAll" label="办理状态" min-width="100">
          <template #default="{ row }">
            <el-tag size="small" :type="row.status === 'processed' ? 'info' : 'warning'" disableTransitions>
              {{ row.status_label || (row.status === 'processed' ? '已办理' : '待办理') }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column v-if="canSeeAll" prop="processed_at" label="办理完成时间" min-width="170">
          <template #default="{ row }"><span>{{ row.processed_at || '—' }}</span></template>
        </el-table-column>
        <el-table-column label="操作" width="180">
          <template #default="{ row }">
            <a v-if="row.status !== 'processed'" class="qt-link" @click="onProcess(row)"><QtIcon name="check" :size="13" /> {{ processLabel(row.type) }}</a>
            <span v-else class="qt-muted">已办理</span>
          </template>
        </el-table-column>
        <template #empty><el-empty description="暂无住宿申请" /></template>
      </el-table>

      <div style="display:flex;justify-content:flex-end;margin-top:14px;">
        <el-pagination background layout="total, sizes, prev, pager, next" :page-sizes="[10, 15, 20, 30]" :total="total"
          :page-size="query.pageSize" :current-page="query.page"
          @size-change="(size) => { query.pageSize = size; query.page = 1; load(1); }" @current-change="(p) => load(p)" />
      </div>
    </div>

    <!-- 搜索命中的在住学生（多条时选择，点选后弹住宿详情卡片） -->
    <el-dialog v-model="studentDialog.visible" title="在住学生" width="560px" destroy-on-close>
      <el-table :data="studentHits" size="small">
        <el-table-column prop="name" label="姓名" width="110" />
        <el-table-column prop="student_no" label="学号" width="150" />
        <el-table-column label="房间/床位" width="130">
          <template #default="{ row }"><span>{{ row.room_no || '—' }}<template v-if="row.bed_no"> / {{ row.bed_no }}号床</template></span></template>
        </el-table-column>
        <el-table-column prop="stay_status_label" label="住宿状态" width="100" />
        <el-table-column label="操作" width="90">
          <template #default="{ row }"><a class="qt-link" @click="openStudentDetail(row)">详情</a></template>
        </el-table-column>
      </el-table>
      <template #footer><el-button @click="studentDialog.visible = false">关 闭</el-button></template>
    </el-dialog>

    <!-- 学生住宿详情 / 办理弹窗（办理复用完整表单） -->
    <AccommodationDialogs ref="accDialogs" @saved="onSaved" />
    <AccommodationHistoryDialog ref="accommodationHistoryRef" />
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref, onActivated} from 'vue';
import { ElMessage } from 'element-plus';
import { useAuthStore } from '../stores/auth';
import { accommodationRequestApi } from '../api/accommodationRequest';
import QtIcon from '../components/QtIcon.vue';
import AccommodationDialogs from '../components/AccommodationDialogs.vue';
import AccommodationHistoryDialog from '../components/AccommodationHistoryDialog.vue';

const auth = useAuthStore();
// 与后端 User::canSeeFullHistory() 一致：管理员、主管看全部（含已办理）；工作人员、内保只看待办理
const canSeeAll = computed(() => ['admin', 'supervisor'].includes(auth.user?.identity));

const rows = ref([]);
const total = ref(0);
const loading = ref(false);
const query = reactive({ type: '', status: '', page: 1, pageSize: 10 });
const typeOptions = [
    { value: 'checkin', label: '预安排入住' },
    { value: 'transfer', label: '预调宿' },
    { value: 'checkout', label: '预退宿' },
];

async function load(page = 1) {
    query.page = page;
    loading.value = true;
    try {
        const res = await accommodationRequestApi.list(query);
        rows.value = res.data.list || [];
        total.value = res.data.total || 0;
    } finally {
        loading.value = false;
    }
}

// ---------- 顶部搜索：在住学生 → 弹住宿详情卡片 ----------
const studentKeyword = ref('');
const studentDialog = reactive({ visible: false });
const studentHits = ref([]);
const accDialogs = ref();
// 查询记录 = 住宿历史流水（与房源管理「住宿历史」同款，共用组件）
// 与「查询学生」共用顶部搜索框：用输入的姓名/学号去搜住宿历史后弹窗
const accommodationHistoryRef = ref();
function openAccommodationHistory() {
    const kw = studentKeyword.value.trim();
    if (!kw) { ElMessage.info('请输入姓名或学号'); return; }
    accommodationHistoryRef.value?.open(kw);
}

async function searchStudent() {
    const kw = studentKeyword.value.trim();
    if (!kw) { ElMessage.info('请输入姓名或学号'); return; }
    const res = await accommodationRequestApi.search({ keyword: kw });
    const list = res.data.list || [];
    if (list.length === 1) {
        accDialogs.value.openDetail(list[0]);
    } else if (list.length > 1) {
        studentHits.value = list;
        studentDialog.visible = true;
    } else {
        ElMessage.info('未找到在住学生');
    }
}
function openStudentDetail(student) {
    studentDialog.visible = false;
    accDialogs.value.openDetail(student);
}

// ---------- 办理：按申请类型打开对应完整表单 ----------
function processLabel(type) {
    return type === 'checkin' ? '办理入住' : (type === 'transfer' ? '办理调宿' : '办理退宿');
}
function onProcess(row) { accDialogs.value.openProcess(row); }
async function onSaved() {
    await Promise.all([load(1), auth.refreshPendingCounts()]);
}

// ---------- 导出（申请单口径） ----------
async function onExport() {
    try {
        const res = await accommodationRequestApi.export({});
        const blob = res instanceof Blob ? res : new Blob([res]);
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = '住宿申请导出.xlsx';
        document.body.appendChild(link); link.click(); document.body.removeChild(link);
        URL.revokeObjectURL(url);
        ElMessage.success('导出成功');
    } catch { ElMessage.error('导出失败，请重试'); }
}

onMounted(() => { load(); });

// keep-alive 缓存页再次激活时静默刷新数据（首次挂载由 onMounted 加载，跳过避免重复请求）
let _qtActivated = false;
onActivated(() => {
    if (!_qtActivated) { _qtActivated = true; return; }
    onSaved();
    // 详情弹窗若还开着（切去其他页办理后切回），静默重拉最新状态
    accDialogs.value?.refreshDetail();
});
</script>
