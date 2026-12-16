<template>
  <div class="qt-page">
    <!-- 按人搜索 -->
    <div class="qt-filter-bar">
      <div class="qt-filter">
        <span class="qt-filter-label">姓名/学号</span>
        <el-input v-model.trim="query.keyword" placeholder="输入姓名或学号" clearable style="width:220px" @keyup.enter="search" />
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">住宿状态</span>
        <el-select v-model="query.stay_status" placeholder="全部" clearable style="width:140px" @change="search">
          <el-option v-for="item in stayStatusOptions" :key="item.value" :label="item.label" :value="item.value" />
        </el-select>
      </div>
      <el-button type="primary" @click="search"><QtIcon name="search" :size="13" />&nbsp;查询</el-button>
    </div>

    <!-- 按人列表 -->
    <div class="qt-table-wrap">
      <el-table :data="rows" v-loading="loading" style="width:100%">
        <el-table-column type="index" label="序号" width="70" :index="(i) => (query.page - 1) * query.pageSize + i + 1" />
        <el-table-column prop="name" label="姓名" min-width="150" show-overflow-tooltip />
        <el-table-column prop="student_no" label="学号" width="130" />
        <el-table-column prop="gender_label" label="性别" width="70" />
        <el-table-column label="房间/床位" width="130">
          <template #default="{ row }">
            <span>{{ row.room_no || '—' }}<template v-if="row.bed_no"> / {{ row.bed_no }}号床</template></span>
          </template>
        </el-table-column>
        <el-table-column label="学生类别" width="100">
          <template #default="{ row }"><span>{{ row.student_category || '—' }}</span></template>
        </el-table-column>
        <el-table-column prop="college" label="学院" min-width="150" show-overflow-tooltip>
          <template #default="{ row }"><span>{{ row.college || '—' }}</span></template>
        </el-table-column>
        <el-table-column prop="major" label="专业" min-width="160" show-overflow-tooltip>
          <template #default="{ row }"><span>{{ row.major || '—' }}</span></template>
        </el-table-column>
        <el-table-column label="入住时间" width="115">
          <template #default="{ row }"><span>{{ row.check_in_at || '—' }}</span></template>
        </el-table-column>
        <el-table-column label="住宿状态" width="110">
          <template #default="{ row }">
            <el-tag :type="row.stay_status === 'normal' ? 'success' : (row.stay_status === 'pending_checkout' ? 'warning' : 'info')" size="small" disableTransitions>
              {{ row.stay_status_label || '—' }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="手续完成" width="100">
          <template #default="{ row }"><ValueTag :value="row.is_procedure_done_label" good="是" /></template>
        </el-table-column>
        <el-table-column label="操作" width="330" fixed="right">
          <template #default="{ row }">
            <a class="qt-link" @click="openShow(row)"><QtIcon name="eye" :size="13" /> 详情</a>
            <template v-if="row.stay_status === 'moved_out'">
              <span class="qt-link muted" title="已退宿，不可办理入住"><QtIcon name="edit" :size="13" /> 入住</span>
              <span class="qt-link muted" title="已退宿，不可调宿"><QtIcon name="refresh" :size="13" /> 调宿</span>
              <span class="qt-link muted" title="已退宿，不可再次退宿"><QtIcon name="check" :size="13" /> 退宿</span>
            </template>
            <template v-else>
              <a class="qt-link" @click="openEdit(row)"><QtIcon name="edit" :size="13" /> 入住</a>
              <a class="qt-link" @click="openTransfer(row)"><QtIcon name="refresh" :size="13" /> 调宿</a>
              <a class="qt-link" @click="openCheckout(row)"><QtIcon name="check" :size="13" /> 退宿</a>
            </template>
            <a v-if="row.can_hand_over" class="qt-link" @click="onHandover(row)">
              <QtIcon name="refresh" :size="13" /> 交接
            </a>
            <span v-else class="qt-link muted"><QtIcon name="refresh" :size="13" /> 交接</span>
          </template>
        </el-table-column>
        <template #empty><el-empty description="暂无住宿记录" /></template>
      </el-table>

      <div style="display:flex;justify-content:flex-end;margin-top:14px;">
        <el-pagination background layout="total, sizes, prev, pager, next" :page-sizes="[10, 15, 20, 30]" :total="total"
          :page-size="query.pageSize" :current-page="query.page"
          @size-change="(size) => { query.pageSize = size; query.page = 1; load(1); }" @current-change="(p) => load(p)" />
      </div>
    </div>

    <!-- 详情 / 编辑弹窗：与房源管理页共用同一组件（同详情、同表单、同校验） -->
    <AccommodationDialogs ref="accDialogs" @saved="load(1)" />
  </div>
</template>

<script setup>
import { h, onMounted, reactive, ref } from 'vue';
import { ElMessage, ElMessageBox, ElTag } from 'element-plus';
import { accommodationApi } from '../api/accommodation';
import QtIcon from '../components/QtIcon.vue';
import AccommodationDialogs from '../components/AccommodationDialogs.vue';

/** 值标签：好值绿、坏值黄、空显示 — */
const ValueTag = (props) => {
    if (!props.value) return h('span', { class: 'cell-muted' }, '—');
    return h(ElTag, {
        type: props.value === props.good ? 'success' : 'warning',
        disableTransitions: true,
        size: 'small',
    }, () => props.value);
};
ValueTag.props = ['value', 'good'];

const rows = ref([]);
const total = ref(0);
const loading = ref(false);
const query = reactive({ keyword: '', stay_status: '', page: 1, pageSize: 10 });
const stayStatusOptions = [
    { value: 'pending_checkin', label: '待入住' },
    { value: 'normal', label: '已入住' },
    { value: 'pending_checkout', label: '待退宿' },
    { value: 'moved_out', label: '已退宿' },
];

async function load(page = 1) {
    query.page = page;
    loading.value = true;
    try {
        const res = await accommodationApi.people(query);
        rows.value = res.data.list || [];
        total.value = res.data.total || 0;
    } finally {
        loading.value = false;
    }
}
function search() { load(1); }

// ============ 详情 / 编辑弹窗：委托共用组件（与房源管理页完全同一套） ============
const accDialogs = ref();
function openShow(row) { accDialogs.value.openDetail(row); }
function openEdit(row) { accDialogs.value.openEdit(row); }
function openTransfer(row) { accDialogs.value.openTransfer(row); }
function openCheckout(row) { accDialogs.value.openCheckout(row); }

async function onHandover(row) {
    await ElMessageBox.confirm(
        `确定交接 ${row.room_no || '—'} ${row.name} 的住宿记录吗？交接后将通知次日值班人员。`,
        '交接确认', { type: 'info' }
    );
    const res = await accommodationApi.handover(row.id);
    ElMessage.success(res.message || '交接完成');
    load(1);
}

onMounted(() => { load(); });
</script>

<style scoped>
.cell-muted { color: var(--text-muted); }
.acm-desc :deep(.el-descriptions__label) { width: 140px; font-weight: 500; }
</style>
