<template>
  <div class="qt-page">
    <!-- 顶部统计（与安全检查宿舍网图一致） -->
    <div class="rg-stats">
      <div class="rg-stat"><div class="rg-stat-n">{{ gridStats.total }}</div><div class="rg-stat-l">房间总数</div></div>
      <div class="rg-stat s-need"><div class="rg-stat-n">{{ gridStats.needs_cleaning }}</div><div class="rg-stat-l">待保洁</div></div>
      <div class="rg-stat s-partial"><div class="rg-stat-n">{{ gridStats.living }}</div><div class="rg-stat-l">在住房间</div></div>
      <div class="rg-stat s-empty"><div class="rg-stat-n">{{ gridStats.empty }}</div><div class="rg-stat-l">空房</div></div>
    </div>

    <!-- 筛选条 -->
    <div class="qt-filter-bar">
      <div class="qt-filter">
        <span class="qt-filter-label">楼层</span>
        <el-select v-model="gq.floor" placeholder="全部" clearable style="width:120px">
          <el-option v-for="f in floors" :key="f" :label="f + ' 层'" :value="f" />
        </el-select>
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">房间号</span>
        <el-input v-model.trim="gq.room_no" placeholder="搜索" clearable style="width:130px" @keyup.enter="loadGrid" />
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">保洁情况</span>
        <el-select v-model="gq.cleaning" placeholder="全部" clearable style="width:120px">
          <el-option label="待保洁" value="need" />
          <el-option label="已保洁" value="cleaned" />
        </el-select>
      </div>
      <el-button type="primary" @click="loadGrid"><QtIcon name="search" :size="13" />&nbsp;查询</el-button>
      <el-button @click="resetFilter"><QtIcon name="refresh" :size="13" />&nbsp;重置</el-button>
    </div>

    <!-- 房间网图（按楼层展示全部房间；仅待保洁房间带相机小图标且可点击拍照） -->
    <div v-loading="gridLoading">
      <div v-for="grp in gridFloors" :key="grp.floor" class="rg-floor">
        <div class="rg-floor-h">
          <span class="rg-floor-badge">{{ grp.floor == null ? '未分层' : grp.floor + ' 层' }}</span>
          <span class="rg-floor-cnt">{{ grp.rooms.length }} 间</span>
          <span class="rg-floor-line"></span>
        </div>
        <div class="rg-grid">
          <div v-for="r in grp.rooms" :key="r.id" class="rg-room"
               :class="r.needs_cleaning ? 'rg-need' : 'rg-' + r.state"
               :title="r.needs_cleaning ? '点击拍照完成保洁' : ''"
               @click="openPhoto(r)">
            <span v-if="r.needs_cleaning" class="rc-need-badge" title="待保洁：全员退宿后尚未拍照">
              <QtIcon name="camera" :size="15" />
            </span>
            <span v-else-if="r.gender" class="rg-gender" :class="r.gender === '女' ? 'f' : 'm'">{{ r.gender }}</span>
            <div class="rg-room-no">{{ r.room_no }}</div>
            <div class="rg-room-type" :title="r.dorm_type || ''">{{ r.dorm_type || '—' }}</div>
            <div class="rg-room-occ">{{ r.occupied + ' / ' + r.beds }}</div>
            <div class="rg-bar"><i :style="{width: r.beds ? Math.min(100, r.occupied / r.beds * 100) + '%' : '0%'}"></i></div>
            <div v-if="r.needs_cleaning" class="rg-clean-tip">待保洁 · 点击拍照</div>
          </div>
        </div>
      </div>
      <el-empty v-if="!gridFloors.length && !gridLoading" description="无房间数据" />
    </div>

    <!-- 拍照记录弹窗：仅待保洁房间可打开，至少 1 张照片，拍照完成即保洁完成 -->
    <el-dialog v-model="photoDialog.visible" :title="'拍照记录 · 房间 ' + photoDialog.room_no" width="620px" destroy-on-close>
      <div class="rc-photo-tip">房间人员全部退宿后需拍照完成保洁；上传至少 1 张照片并保存，即代表保洁已完成（验收默认合格）。</div>
      <el-upload :auto-upload="false" v-model:file-list="photoDialog.fileList"
        list-type="picture-card" accept=".jpg,.jpeg,.png" :limit="9"
        :on-change="onFileChange" :before-upload="beforeUpload">
        <QtIcon name="plus" :size="20" />
      </el-upload>
      <template #footer>
        <el-button @click="photoDialog.visible = false">取 消</el-button>
        <el-button type="primary" :loading="photoDialog.saving" @click="onPhotoSubmit">完成保洁</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref, onActivated} from 'vue';
import { ElMessage } from 'element-plus';
import QtIcon from '../components/QtIcon.vue';
import { roomCleaningApi } from '../api/roomCleaning';

const gridLoading = ref(false);
const allRooms = ref([]);
const gq = reactive({ floor: null, room_no: '', cleaning: '' });

const filteredRooms = computed(() => allRooms.value.filter((r) => {
    if (gq.floor !== null && gq.floor !== '' && r.floor !== gq.floor) return false;
    if (gq.room_no && !String(r.room_no).includes(gq.room_no)) return false;
    if (gq.cleaning === 'need' && !r.needs_cleaning) return false;
    if (gq.cleaning === 'cleaned' && !r.cleaned) return false;
    return true;
}));

const gridFloors = computed(() => {
    const groups = new Map();
    filteredRooms.value.forEach((r) => {
        const key = r.floor == null ? null : r.floor;
        if (!groups.has(key)) groups.set(key, []);
        groups.get(key).push(r);
    });
    return [...groups.entries()]
        .sort((a, b) => (a[0] == null ? 1 : b[0] == null ? -1 : a[0] - b[0]))
        .map(([floor, rooms]) => ({ floor, rooms }));
});

const gridStats = computed(() => {
    const list = filteredRooms.value;
    return {
        total: list.length,
        needs_cleaning: list.filter((r) => r.needs_cleaning).length,
        living: list.filter((r) => r.occupied > 0).length,
        empty: list.filter((r) => r.occupied === 0).length,
    };
});

const floors = computed(() =>
    [...new Set(allRooms.value.map((r) => r.floor).filter((f) => f != null))].sort((a, b) => a - b));

function resetFilter() { gq.floor = null; gq.room_no = ''; gq.cleaning = ''; loadGrid(); }

async function loadGrid() {
    gridLoading.value = true;
    try {
        const res = await roomCleaningApi.grid();
        allRooms.value = res.data.rooms || [];
    } finally {
        gridLoading.value = false;
    }
}

// ---------- 房间网图拍照：仅待保洁房间可打开 ----------
const photoDialog = reactive({ visible: false, room: null, room_no: '', fileList: [], saving: false });

function openPhoto(room) {
    if (!room.needs_cleaning) return;
    photoDialog.room = room;
    photoDialog.room_no = room.room_no;
    photoDialog.fileList = [];
    photoDialog.visible = true;
}
function onFileChange() { /* v-model:file-list 自动同步，提交时统一上传 */ }
function beforeUpload(file) {
    if (!['image/jpeg', 'image/png'].includes(file.type)) { ElMessage.error('仅支持 jpg / png 格式'); return false; }
    if (file.size > 5 * 1024 * 1024) { ElMessage.error('单张图片不能超过 5MB'); return false; }
    return true;
}

async function onPhotoSubmit() {
    const items = photoDialog.fileList || [];
    if (!items.length) { ElMessage.warning('请至少上传 1 张保洁照片'); return; }
    photoDialog.saving = true;
    try {
        const photos = [];
        for (const f of items) {
            if (f.response?.name) {
                photos.push(f.response.name);
            } else if (f.raw) {
                const res = await roomCleaningApi.upload(f.raw);
                f.response = res.data;
                f.name = res.data.name;
                photos.push(res.data.name);
            }
        }
        if (!photos.length) { ElMessage.warning('请至少上传 1 张保洁照片'); return; }
        await roomCleaningApi.photo({ room_id: photoDialog.room.id, photos });
        ElMessage.success('保洁拍照已完成');
        photoDialog.visible = false;
        loadGrid();
    } finally {
        photoDialog.saving = false;
    }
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
/* 布局与安全检查宿舍网图保持一致 */
.rg-stats{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:16px}
.rg-stat{background:#fff;border:1px solid var(--line,#ebeef5);border-radius:8px;padding:14px 18px;text-align:center}
.rg-stat-n{font-size:22px;font-weight:700;color:var(--text-primary,#303133)}
.rg-stat-l{font-size:12px;color:var(--text-muted);margin-top:4px}
.rg-stat.s-need .rg-stat-n{color:#409eff}.rg-stat.s-partial .rg-stat-n{color:#67c23a}.rg-stat.s-empty .rg-stat-n{color:#909399}
.rg-floor{margin-bottom:20px}
.rg-floor-h{display:flex;align-items:center;gap:10px;margin-bottom:10px}
.rg-floor-badge{background:var(--primary,#409eff);color:#fff;font-size:13px;font-weight:600;padding:3px 12px;border-radius:5px}
.rg-floor-cnt{font-size:12px;color:var(--text-muted)}
.rg-floor-line{flex:1;height:1px;background:var(--line,#ebeef5)}
.rg-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(132px,1fr));gap:10px}
.rg-room{border:1.5px solid #d3d4d6;background:#fff;border-radius:9px;padding:12px;position:relative;overflow:hidden;transition:.15s}
.rg-room.rg-need{cursor:pointer}
.rg-room.rg-need:hover{transform:translateY(-2px);box-shadow:0 5px 14px rgba(64,158,255,.2)}
.rg-room .rg-room-no{font-size:19px;font-weight:700;letter-spacing:.5px}
.rg-room .rg-room-type{font-size:11px;color:var(--text-muted);margin-top:2px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.rg-room .rg-room-occ{font-size:13px;font-weight:600;margin-top:9px}
.rg-room .rg-bar{height:5px;border-radius:3px;background:#eef0f2;margin-top:6px;overflow:hidden}
.rg-room .rg-bar i{display:block;height:100%;border-radius:3px}
.rg-room.rg-full{background:#fdf6ec;border-color:#f5dab1}.rg-room.rg-full .rg-room-no,.rg-room.rg-full .rg-room-occ{color:#e6a23c}.rg-room.rg-full .rg-bar i{background:#e6a23c}
.rg-room.rg-partial{background:#f0f9eb;border-color:#c2e7b0}.rg-room.rg-partial .rg-room-no,.rg-room.rg-partial .rg-room-occ{color:#67c23a}.rg-room.rg-partial .rg-bar i{background:#67c23a}
.rg-room.rg-empty .rg-room-no{color:var(--text-primary,#303133)}.rg-room.rg-empty .rg-room-occ{color:#909399}
.rg-room .rg-gender{position:absolute;top:9px;right:9px;font-size:10px;padding:1px 6px;border-radius:8px}
.rg-gender.m{background:#e8f2ff;color:#409eff}.rg-gender.f{background:#fdeef5;color:#e65a9e}
.rg-room.rg-need{background:#ecf5ff;border-color:#b3d8ff}
.rg-room.rg-need .rg-room-no,.rg-room.rg-need .rg-room-occ{color:#409eff}
.rg-room.rg-need .rg-bar i{background:#409eff}
.rc-need-badge{position:absolute;top:8px;right:8px;width:24px;height:24px;border-radius:50%;background:#409eff;color:#fff;display:flex;align-items:center;justify-content:center;box-shadow:0 2px 6px rgba(64,158,255,.4)}
.rg-clean-tip{font-size:11px;font-weight:600;color:#409eff;margin-top:7px;padding-top:6px;border-top:1px dashed #b3d8ff}
.rc-photo-tip{font-size:13px;color:var(--text-muted);margin-bottom:12px;line-height:1.6}
@media(max-width:1000px){.rg-stats{grid-template-columns:repeat(2,1fr)}}
</style>
