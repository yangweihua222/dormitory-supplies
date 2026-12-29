<template>
  <div class="qt-page">
    <div class="qt-filter-bar">
      <div class="qt-filter" v-if="canSeeAll">
        <span class="qt-filter-label">内保人员</span>
        <el-select v-model="query.user_id" placeholder="全部" clearable style="width:150px" @change="reloadFromStart">
          <el-option v-for="u in securityUsers" :key="u.id" :label="u.name" :value="u.id" />
        </el-select>
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">日期</span>
        <el-date-picker v-model="dateRange" type="daterange" value-format="YYYY-MM-DD"
          start-placeholder="开始" end-placeholder="结束" style="width:240px" @change="onDateChange" />
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">状态</span>
        <el-select v-model="query.status" placeholder="全部" clearable style="width:110px" @change="reloadFromStart">
          <el-option label="完成" value="done" />
          <el-option label="未完成" value="pending" />
        </el-select>
      </div>
      <el-button type="primary" @click="load"><QtIcon name="search" :size="13" />&nbsp;查询</el-button>
      <el-button @click="reset"><QtIcon name="refresh" :size="13" />&nbsp;重置</el-button>
    </div>

    <div class="qt-table-wrap">
      <el-table :data="rows" v-loading="loading" style="width:100%">
        <el-table-column type="index" label="序号" width="70" :index="(i) => (query.page - 1) * query.pageSize + i + 1" />
        <el-table-column prop="record_date" label="日期" min-width="120" />
        <el-table-column label="内保人员" min-width="140" v-if="canSeeAll">
          <template #default="{ row }">{{ row.user_name || '—' }}</template>
        </el-table-column>
        <el-table-column label="早巡" width="90" align="center">
          <template #default="{ row }">
            <el-checkbox v-model="row.morning" @change="(v) => toggle(row, 'morning', v)" />
          </template>
        </el-table-column>
        <el-table-column label="中巡" width="90" align="center">
          <template #default="{ row }">
            <el-checkbox v-model="row.noon" @change="(v) => toggle(row, 'noon', v)" />
          </template>
        </el-table-column>
        <el-table-column label="晚巡" width="90" align="center">
          <template #default="{ row }">
            <el-checkbox v-model="row.evening" @change="(v) => toggle(row, 'evening', v)" />
          </template>
        </el-table-column>
        <el-table-column label="状态" width="110">
          <template #default="{ row }">
            <el-tag :type="row.status === 'done' ? 'success' : 'warning'" disable-transitions>{{ row.status_label }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="updated_at" label="修改时间" min-width="150" />
        <template #empty><el-empty description="暂无巡查记录" /></template>
      </el-table>
      <div class="po-pager">
        <el-pagination background layout="total, sizes, prev, pager, next" :total="total"
          :page-sizes="[10, 15, 20, 50]" :page-size="query.pageSize" :current-page="query.page"
          @size-change="(s) => { query.pageSize = s; reloadFromStart(); }"
          @current-change="(p) => { query.page = p; load(); }" />
      </div>
    </div>
  </div>
</template>

<script setup>
import { onMounted, reactive, ref, onActivated} from 'vue';
import { ElMessage } from 'element-plus';
import QtIcon from '../components/QtIcon.vue';
import http from '../api/index';

const rows = ref([]);
const securityUsers = ref([]);
const canSeeAll = ref(false);
const loading = ref(false);
const dateRange = ref([]);
const total = ref(0);
const query = reactive({ user_id: null, status: '', date_from: '', date_to: '', page: 1, pageSize: 15 });

async function load() {
  loading.value = true;
  try {
    const params = { page: query.page, pageSize: query.pageSize };
    if (query.user_id) params.user_id = query.user_id;
    if (query.status) params.status = query.status;
    if (query.date_from) params.date_from = query.date_from;
    if (query.date_to) params.date_to = query.date_to;
    const res = await http.get('/public-order/records', { params });
    rows.value = res.data?.list || [];
    total.value = res.data?.total ?? rows.value.length;
    securityUsers.value = res.data?.security_users || [];
    canSeeAll.value = !!res.data?.can_see_all;
  } finally {
    loading.value = false;
  }
}

function reloadFromStart() { query.page = 1; load(); }

function onDateChange(val) {
  query.date_from = val?.[0] || '';
  query.date_to = val?.[1] || '';
  reloadFromStart();
}

function reset() {
  dateRange.value = [];
  Object.assign(query, { user_id: null, status: '', date_from: '', date_to: '', page: 1, pageSize: 15 });
  load();
}

async function toggle(row, field, value) {
  try {
    const res = await http.put(`/public-order/records/${row.id}`, { [field]: value });
    Object.assign(row, res.data || {});
    // 用后端返回的状态为准（派生值），避免出现前端乐观更新与后端不一致
    ElMessage.success('已保存');
  } catch {
    row[field] = !value;
    ElMessage.error('保存失败');
  }
}

onMounted(load);

// keep-alive 缓存页再次激活时静默刷新数据（首次挂载由 onMounted 加载，跳过避免重复请求）
let _qtActivated = false;
onActivated(() => {
    if (!_qtActivated) { _qtActivated = true; return; }
    load();
});
</script>

<style scoped>
.po-pager{display:flex;justify-content:flex-end;margin-top:12px}
</style>
