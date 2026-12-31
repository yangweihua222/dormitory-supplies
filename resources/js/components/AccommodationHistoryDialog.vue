<template>
  <!-- 住宿历史：一条流水一行，预安排与正式办理分别展示（房源管理 / 住宿办理两页共用） -->
  <el-dialog v-model="visible" title="住宿历史" width="1080px" :close-on-click-modal="false" destroy-on-close>
    <div class="th-filter">
      <el-input v-model.trim="q.keyword" placeholder="学号 / 姓名 / 房间号 / 操作人" clearable style="width:240px" @keyup.enter="load(1)" />
      <el-select v-model="q.type" placeholder="全部环节" clearable style="width:150px">
        <el-option label="预安排入住" value="pre_checkin" />
        <el-option label="预安排调宿" value="pre_transfer" />
        <el-option label="预安排退宿" value="pre_checkout" />
        <el-option label="办理入住" value="complete_checkin" />
        <el-option label="办理调宿" value="complete_transfer" />
        <el-option label="办理退宿" value="complete_checkout" />
      </el-select>
      <el-button type="primary" @click="load(1)"><QtIcon name="search" :size="13" />&nbsp;查询</el-button>
      <el-button style="margin-left:auto" @click="onExport"><QtIcon name="download" :size="13" />&nbsp;导出</el-button>
    </div>
    <el-table :data="rows" v-loading="loading" size="small" border>
      <el-table-column prop="student_no" label="学号" width="160" />
      <el-table-column prop="name" label="姓名" width="120" show-overflow-tooltip />
      <el-table-column prop="action_label" label="业务环节" width="120">
        <template #default="{ row }">
          <el-tag size="small" :type="row.stage === 'pre' ? 'warning' : 'success'">{{ row.action_label }}</el-tag>
        </template>
      </el-table-column>
      <el-table-column label="原房间" width="100">
        <template #default="{ row }">{{ row.from_room_no || '—' }}</template>
      </el-table-column>
      <el-table-column label="目标房间" width="100">
        <template #default="{ row }">{{ row.room_no || '—' }}</template>
      </el-table-column>
      <el-table-column prop="bed_no" label="床位" width="70" />
      <el-table-column prop="action_at" label="发生时间" width="160" />
      <el-table-column prop="operator" label="操作人" width="110" show-overflow-tooltip />
      <el-table-column prop="remark" label="备注" min-width="160" show-overflow-tooltip />
    </el-table>
    <div class="th-pager">
      <el-pagination layout="total, prev, pager, next" :total="total" :page-size="q.pageSize" :current-page="q.page" @current-change="load" />
    </div>
  </el-dialog>
</template>

<script setup>
import { reactive, ref } from 'vue';
import { ElMessage } from 'element-plus';
import { accommodationFlowApi } from '../api/accommodationFlow';
import QtIcon from './QtIcon.vue';

const visible = ref(false);
const loading = ref(false);
const rows = ref([]);
const total = ref(0);
const q = reactive({ keyword: '', type: '', page: 1, pageSize: 10 });

function open(keyword = '') {
    visible.value = true;
    // 支持外部带入关键词（如住宿办理页顶部搜索框），打开即按关键词查询
    q.keyword = keyword || '';
    load(1);
}

async function load(page = 1) {
    q.page = page;
    loading.value = true;
    try {
        const params = { ...q };
        if (!params.type) delete params.type;
        const res = await accommodationFlowApi.index(params);
        const data = res.data || {};
        rows.value = data.list || [];
        total.value = data.total || 0;
    } catch { ElMessage.error('加载住宿历史失败'); } finally { loading.value = false; }
}

async function onExport() {
    try {
        const params = { ...q };
        delete params.page; delete params.pageSize;
        if (!params.type) delete params.type;
        const res = await accommodationFlowApi.export(params);
        const blob = res instanceof Blob ? res : new Blob([res]);
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = '住宿历史.xlsx';
        document.body.appendChild(link); link.click(); document.body.removeChild(link);
        URL.revokeObjectURL(url);
        ElMessage.success('导出成功');
    } catch { ElMessage.error('导出失败，请重试'); }
}

defineExpose({ open });
</script>

<style scoped>
.th-filter { display: flex; gap: 8px; align-items: center; margin-bottom: 12px; flex-wrap: wrap; }
.th-pager { display: flex; justify-content: flex-end; margin-top: 12px; }
</style>
