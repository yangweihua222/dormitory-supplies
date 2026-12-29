<template>
  <div class="qt-page">
    <!-- 筛选栏：状态默认「未整改」，可切「已整改」 -->
    <div class="qt-filter-bar">
      <div class="qt-filter">
        <span class="qt-filter-label">状态</span>
        <el-select v-model="query.rectify" placeholder="未整改" clearable style="width:120px" @change="reloadFromStart">
          <el-option label="未整改" value="pending" />
          <el-option label="已整改" value="done" />
        </el-select>
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">房间号</span>
        <el-select v-model="query.room_id" placeholder="全部" clearable filterable style="width:150px" @change="reloadFromStart">
          <el-option v-for="r in roomOptions" :key="r.id" :label="r.room_no" :value="r.id" />
        </el-select>
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">检查日期</span>
        <el-date-picker v-model="query.date" type="date" value-format="YYYY-MM-DD"
          placeholder="请选择" clearable style="width:150px" @change="reloadFromStart" />
      </div>
      <el-button type="primary" @click="load"><QtIcon name="search" :size="13" />&nbsp;查询</el-button>
      <el-button @click="reset"><QtIcon name="refresh" :size="13" />&nbsp;重置</el-button>
      <el-button :loading="exporting" @click="onExport"><QtIcon name="download" :size="13" />&nbsp;导出</el-button>
    </div>

    <div class="qt-table-wrap">
      <el-table :data="rows" v-loading="loading" style="width:100%" row-key="id">
        <el-table-column type="index" label="序号" width="70" :index="(i) => (query.page - 1) * query.pageSize + i + 1" />
        <el-table-column prop="room_no" label="房间号" min-width="110">
          <template #default="{ row }">{{ row.room_no || '—' }}</template>
        </el-table-column>
        <el-table-column prop="check_date" label="检查日期" width="120" />
        <el-table-column label="检查人员" min-width="140" show-overflow-tooltip>
          <template #default="{ row }">{{ row.inspectors_text || '—' }}</template>
        </el-table-column>
        <el-table-column label="隐患问题描述" min-width="180" show-overflow-tooltip>
          <template #default="{ row }">{{ row.remark || '—' }}</template>
        </el-table-column>
        <el-table-column label="采取措施" min-width="150" show-overflow-tooltip>
          <template #default="{ row }">{{ row.rectify_measure || '—' }}</template>
        </el-table-column>
        <el-table-column label="状态" width="100" align="center">
          <template #default="{ row }">
            <el-tag :type="row.rectify === 'done' ? 'success' : 'warning'" size="small" disable-transitions>
              {{ row.rectify_label || (row.rectify === 'done' ? '已整改' : '未整改') }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="图片" width="80" align="center">
          <template #default="{ row }">
            <el-image v-if="row.images?.length" :src="row.images[0]" :preview-src-list="row.images"
              fit="cover" class="ir-thumb" :preview-teleported="true" />
            <span v-else>—</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="90" align="center" fixed="right">
          <template #default="{ row }">
            <a class="qt-link" @click="openShow(row)"><QtIcon name="eye" :size="13" /> 详情</a>
          </template>
        </el-table-column>
        <template #empty><el-empty description="没有符合条件的检查问题" :image-size="70" /></template>
      </el-table>
      <div class="ir-pager">
        <el-pagination background layout="total, sizes, prev, pager, next" :total="total"
          :page-sizes="[10, 15, 20, 50]" :page-size="query.pageSize" :current-page="query.page"
          @size-change="(s) => { query.pageSize = s; reloadFromStart(); }"
          @current-change="(p) => { query.page = p; load(); }" />
      </div>
    </div>

    <!-- 详情（只读） -->
    <el-dialog v-model="showDialog.visible" title="检查问题详情" width="900px" top="5vh"
      destroy-on-close append-to-body class="ir-detail-dialog">
      <div v-if="showRow" class="ir-detail">
        <div class="ir-meta-bar">
          <span>房间号：<b>{{ showRow.room_no || '—' }}</b></span>
          <span>检查日期：<b>{{ showRow.check_date || '—' }}</b></span>
          <span>检查人员：<b>{{ showRow.inspectors_text || '—' }}</b></span>
          <span>状态：<b :class="showRow.rectify === 'done' ? 'txt-ok' : 'txt-warn'">{{ showRow.rectify_label || '—' }}</b></span>
        </div>
        <div class="ir-sec-title">用电安全检查</div>
        <div class="ir-items">
          <div v-for="(val, key) in showRow.fire_items || {}" :key="key" class="ir-item">
            <span class="ir-item-label">{{ val.label }}</span>
            <b :class="val.value === true ? 'txt-warn' : (val.value === false ? 'txt-ok' : '')">{{ val.text || '—' }}</b>
          </div>
        </div>
        <div class="ir-sec-title">违规电器</div>
        <div class="ir-items">
          <div class="ir-item"><span class="ir-item-label">使用大于或等于1000瓦的电器设备</span><b :class="showRow.high_wattage ? 'txt-warn' : ''">{{ showRow.high_wattage ? '是' : '否' }}</b></div>
          <div class="ir-item"><span class="ir-item-label">其他</span><b :class="showRow.other_appliance ? 'txt-warn' : ''">{{ showRow.other_appliance ? '是' : '否' }}</b></div>
        </div>
        <div class="ir-sec-title">采取措施 / 隐患描述</div>
        <div class="ir-readonly">
          <div><span class="ir-rl">是否没收违规物品</span><span class="ir-rv">{{ showRow.rectify_measure || '—' }}</span></div>
          <div v-if="showRow.rectify_measure === '是'"><span class="ir-rl">没收了什么违禁物品</span><span class="ir-rv">{{ showRow.confiscated_items || '—' }}</span></div>
          <div><span class="ir-rl">隐患问题描述</span><span class="ir-rv">{{ showRow.remark || '—' }}</span></div>
        </div>
        <div class="ir-sec-title">现场图片</div>
        <div class="ir-images">
          <template v-if="showRow.images?.length">
            <el-image v-for="(img, i) in showRow.images" :key="i" :src="img" :preview-src-list="showRow.images"
              fit="cover" class="ir-detail-thumb" :preview-teleported="true" />
          </template>
          <span v-else class="muted">—</span>
        </div>
      </div>
    </el-dialog>
  </div>
</template>

<script setup>
import { onMounted, reactive, ref, onActivated} from 'vue';
import { ElMessage } from 'element-plus';
import QtIcon from '../components/QtIcon.vue';
import { safetyApi } from '../api/safety';

const query = reactive({ rectify: 'pending', room_id: null, date: '', page: 1, pageSize: 10 });
const rows = ref([]);
const total = ref(0);
const loading = ref(false);
const exporting = ref(false);
const roomOptions = ref([]);

function loadRooms() {
  safetyApi.options().then((res) => {
    roomOptions.value = res.data?.rooms || [];
  }).catch(() => {});
}

async function load() {
  loading.value = true;
  try {
    const params = { page: query.page, pageSize: query.pageSize };
    // 状态默认未整改；清空下拉时 rectify 为空串 → 后端不按状态过滤（查全部）
    params.rectify = query.rectify ?? '';
    if (query.room_id) params.room_id = query.room_id;
    if (query.date) params.date = query.date;
    const res = await safetyApi.rectifyList(params);
    rows.value = res.data?.list || [];
    total.value = res.data?.total || 0;
  } finally {
    loading.value = false;
  }
}

function reloadFromStart() {
  query.page = 1;
  load();
}

function reset() {
  query.rectify = 'pending';
  query.room_id = null;
  query.date = '';
  reloadFromStart();
}

/** 导出：按当前筛选条件导出全部记录（不分页），文件名取响应 content-disposition */
async function onExport() {
  exporting.value = true;
  try {
    const params = { rectify: query.rectify ?? '' };
    if (query.room_id) params.room_id = query.room_id;
    if (query.date) params.date = query.date;
    const res = await safetyApi.rectifyExport(params);
    const blob = res instanceof Blob ? res : new Blob([res?.data ?? res]);
    const disposition = res?.headers?.['content-disposition'] || '';
    const m = disposition.match(/filename\*=UTF-8''([^;]+)/);
    let name = '检查问题清单.xlsx';
    if (m) { try { name = decodeURIComponent(m[1]); } catch { /* keep fallback */ } }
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

const showDialog = reactive({ visible: false });
const showRow = ref(null);
async function openShow(row) {
  try {
    const res = await safetyApi.rectifyShow(row.id);
    showRow.value = res.data || row;
  } catch {
    showRow.value = row;
  }
  showDialog.visible = true;
}

onMounted(() => { loadRooms(); load(); });

// keep-alive 缓存页再次激活时静默刷新数据（首次挂载由 onMounted 加载，跳过避免重复请求）
let _qtActivated = false;
onActivated(() => {
    if (!_qtActivated) { _qtActivated = true; return; }
    load();
});
</script>

<style scoped>
.ir-pager { display: flex; justify-content: flex-end; margin-top: 12px; }
.ir-thumb { width: 38px; height: 38px; border-radius: 4px; cursor: pointer; }
.qt-link { color: var(--primary, #409eff); cursor: pointer; font-size: 12px; }
.qt-link:hover { text-decoration: underline; }
.muted { color: var(--text-muted, #909399); }
.ir-meta-bar { display: flex; flex-wrap: wrap; gap: 8px 28px; padding: 0 0 12px; margin-bottom: 14px; border-bottom: 1px solid var(--line, #ebeef5); font-size: 13px; color: var(--text-muted, #909399); }
.ir-meta-bar b { color: var(--text-primary, #303133); font-weight: 600; margin-left: 4px; }
.txt-ok { color: #67c23a !important; }
.txt-warn { color: #e6a23c !important; }
.ir-sec-title { font-size: 13px; font-weight: 700; padding-left: 9px; border-left: 3px solid var(--primary, #409eff); line-height: 1.2; margin: 14px 0 10px; }
.ir-items { display: flex; flex-wrap: wrap; gap: 8px; }
.ir-item { flex: 1 1 300px; display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 7px 10px; border: 1px solid var(--line, #ebeef5); border-radius: 6px; font-size: 12px; }
.ir-item-label { color: var(--text-primary, #303133); }
.ir-readonly > div { display: flex; gap: 12px; padding: 7px 0; border-bottom: 1px dashed var(--line, #ebeef5); font-size: 13px; }
.ir-rl { flex: 0 0 140px; color: var(--text-muted, #909399); }
.ir-rv { flex: 1; color: var(--text-primary, #303133); white-space: pre-wrap; word-break: break-word; }
.ir-images { display: flex; flex-wrap: wrap; gap: 8px; }
.ir-detail-thumb { width: 72px; height: 72px; border-radius: 4px; cursor: pointer; }
</style>
