<template>
  <div class="qt-page" v-loading="gridLoading">
    <!-- 顶部统计 -->
    <div class="rg-stats">
      <div class="rg-stat"><div class="rg-stat-n">{{ gridLoading ? '—' : gridStats.total }}</div><div class="rg-stat-l">房间总数</div></div>
      <div class="rg-stat s-full"><div class="rg-stat-n">{{ gridLoading ? '—' : gridStats.full }}</div><div class="rg-stat-l">已住满</div></div>
      <div class="rg-stat s-partial"><div class="rg-stat-n">{{ gridLoading ? '—' : gridStats.partial }}</div><div class="rg-stat-l">未住满</div></div>
      <div class="rg-stat s-empty"><div class="rg-stat-n">{{ gridLoading ? '—' : gridStats.empty }}</div><div class="rg-stat-l">空房</div></div>
    </div>

    <!-- 筛选条 -->
    <div class="qt-filter-bar">
      <div class="qt-filter">
        <span class="qt-filter-label">楼层</span>
        <el-select v-model="gq.floor" placeholder="全部" clearable style="width:120px" @change="loadGrid">
          <el-option v-for="f in floors" :key="f" :label="f + ' 层'" :value="f" />
        </el-select>
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">房间号</span>
        <el-input v-model.trim="gq.room_no" placeholder="搜索" clearable style="width:130px" @keyup.enter="loadGrid" />
      </div>
      <el-button type="primary" @click="loadGrid"><QtIcon name="search" :size="13" />&nbsp;查询</el-button>
      <div class="rg-legend">
        <span><i class="rg-dot s-partial"></i>未住满</span>
        <span><i class="rg-dot s-full"></i>已住满</span>
        <span><i class="rg-dot s-empty"></i>空房</span>
      </div>
    </div>

    <!-- 房间网图 -->
    <div>
      <div v-for="grp in gridFloors" :key="grp.floor" class="rg-floor">
        <div class="rg-floor-h">
          <span class="rg-floor-badge">{{ grp.floor == null ? '未分层' : grp.floor + ' 层' }}</span>
          <span class="rg-floor-cnt">{{ grp.rooms.length }} 间</span>
          <span class="rg-floor-line"></span>
        </div>
        <div class="rg-grid">
          <div v-for="r in grp.rooms" :key="r.id" class="rg-room" :class="'rg-' + r.state" @click="goDetail(r)">
            <span v-if="r.gender" class="rg-gender" :class="r.gender === '女' ? 'f' : 'm'">{{ r.gender }}</span>
            <div class="rg-room-no">{{ r.room_no }}</div>
            <div class="rg-room-type" :title="r.dorm_type || ''">{{ r.dorm_type || '—' }}</div>
            <div class="rg-room-occ">{{ r.occupied + ' / ' + r.beds }}</div>
            <div class="rg-bar"><i :style="{width: r.beds ? Math.min(100, r.occupied / r.beds * 100) + '%' : '0%'}"></i></div>
            <div class="rg-hygiene" :class="'g-' + r.hygiene_grade" v-if="r.hygiene_grade_label">{{ r.hygiene_grade_label }}</div>
          </div>
        </div>
      </div>
      <el-empty v-if="!gridFloors.length && !gridLoading" description="无房间数据" />
    </div>
    <RoomSafetyDetail ref="roomDetail" @saved="loadGrid" />
  </div>
</template>

<script setup>
import { onMounted, reactive, ref, onActivated} from 'vue';
import QtIcon from '../components/QtIcon.vue';
import http from '../api/index';

import RoomSafetyDetail from './RoomSafetyDetail.vue';
const roomDetail = ref();

const gq = reactive({ floor: null, room_no: '' });
const gridFloors = ref([]);
const gridStats = reactive({ total: 0, full: 0, partial: 0, empty: 0 });
const gridLoading = ref(true);
const floors = ref([]);

const loadGrid = async () => {
  gridLoading.value = true;
  try {
    const params = {};
    if (gq.floor !== null && gq.floor !== '') params.floor = gq.floor;
    if (gq.room_no) params.room_no = gq.room_no;
    const res = await http.get('/room-safety/grid', { params });
    gridFloors.value = res.data?.floors || [];
    Object.assign(gridStats, res.data?.stats || {});
    floors.value = [...new Set((res.data?.rooms || []).map((r) => r.floor).filter((f) => f != null))].sort((a, b) => a - b);
  } finally {
    gridLoading.value = false;
  }
};

function goDetail(r) {
  roomDetail.value?.open(r);
}

onMounted(loadGrid);

// keep-alive 缓存页再次激活时静默刷新数据（首次挂载由 onMounted 加载，跳过避免重复请求）
let _qtActivated = false;
onActivated(() => {
    if (!_qtActivated) { _qtActivated = true; return; }
    loadGrid();
});
</script>

<style scoped>
.rg-stats{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:16px}
.rg-stat{background:#fff;border:1px solid var(--line,#ebeef5);border-radius:8px;padding:14px 18px;text-align:center}
.rg-stat-n{font-size:22px;font-weight:700;color:var(--text-primary,#303133)}
.rg-stat-l{font-size:12px;color:var(--text-muted);margin-top:4px}
.rg-stat.s-full .rg-stat-n{color:#e6a23c}.rg-stat.s-partial .rg-stat-n{color:#67c23a}.rg-stat.s-empty .rg-stat-n{color:#909399}
.rg-legend{display:flex;gap:12px;margin-left:auto;align-items:center}
.rg-legend>span{display:flex;align-items:center;gap:5px;font-size:12px;color:var(--text-muted)}
.rg-dot{width:11px;height:11px;border-radius:3px;display:inline-block}
.rg-dot.s-partial{background:#67c23a}.rg-dot.s-full{background:#e6a23c}.rg-dot.s-empty{background:#c0c4cc}
.rg-floor{margin-bottom:20px}
.rg-floor-h{display:flex;align-items:center;gap:10px;margin-bottom:10px}
.rg-floor-badge{background:var(--primary,#409eff);color:#fff;font-size:13px;font-weight:600;padding:3px 12px;border-radius:5px}
.rg-floor-cnt{font-size:12px;color:var(--text-muted)}
.rg-floor-line{flex:1;height:1px;background:var(--line,#ebeef5)}
.rg-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(132px,1fr));gap:10px}
.rg-room{border:1.5px solid #d3d4d6;background:#fff;border-radius:9px;padding:12px;cursor:pointer;transition:.15s;position:relative;overflow:hidden}
.rg-room:hover{transform:translateY(-2px);box-shadow:0 5px 14px rgba(0,0,0,.1)}
.rg-room .rg-room-no{font-size:19px;font-weight:700;letter-spacing:.5px}
.rg-room .rg-room-type{font-size:11px;color:var(--text-muted);margin-top:2px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.rg-room .rg-room-occ{font-size:13px;font-weight:600;margin-top:9px}
.rg-room .rg-bar{height:5px;border-radius:3px;background:#eef0f2;margin-top:6px;overflow:hidden}
.rg-room .rg-bar i{display:block;height:100%;border-radius:3px}
.rg-hygiene{font-size:11px;font-weight:600;color:var(--text-muted);margin-top:7px;padding-top:6px;border-top:1px dashed var(--line,#ebeef5)}
.rg-hygiene.g-excellent{color:#67c23a}.rg-hygiene.g-good{color:#409eff}.rg-hygiene.g-pass{color:#e6a23c}.rg-hygiene.g-fail{color:#f56c6c}
.rg-room .rg-gender{position:absolute;top:9px;right:9px;font-size:10px;padding:1px 6px;border-radius:8px}
.rg-gender.m{background:#e8f2ff;color:#409eff}.rg-gender.f{background:#fdeef5;color:#e65a9e}
.rg-room.rg-full{background:#fdf6ec;border-color:#f5dab1}.rg-room.rg-full .rg-room-no,.rg-room.rg-full .rg-room-occ{color:#e6a23c}.rg-room.rg-full .rg-bar i{background:#e6a23c}
.rg-room.rg-partial{background:#f0f9eb;border-color:#c2e7b0}.rg-room.rg-partial .rg-room-no,.rg-room.rg-partial .rg-room-occ{color:#67c23a}.rg-room.rg-partial .rg-bar i{background:#67c23a}
.rg-room.rg-empty .rg-room-no{color:var(--text-primary,#303133)}.rg-room.rg-empty .rg-room-occ{color:#909399}
@media(max-width:1000px){.rg-stats{grid-template-columns:repeat(2,1fr)}.rg-legend{margin-left:0}}
</style>
