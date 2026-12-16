<template>
  <div class="qt-page">
    <!-- 顶部统计 -->
    <div class="rg-stats">
      <div class="rg-stat"><div class="rg-stat-n">{{ gridStats.total }}</div><div class="rg-stat-l">房间总数</div></div>
      <div class="rg-stat s-full"><div class="rg-stat-n">{{ gridStats.full }}</div><div class="rg-stat-l">已住满</div></div>
      <div class="rg-stat s-partial"><div class="rg-stat-n">{{ gridStats.partial }}</div><div class="rg-stat-l">未住满</div></div>
      <div class="rg-stat s-empty"><div class="rg-stat-n">{{ gridStats.empty }}</div><div class="rg-stat-l">空房</div></div>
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
    <div v-loading="gridLoading">
      <div v-for="grp in gridFloors" :key="grp.floor" class="rg-floor">
        <div class="rg-floor-h">
          <span class="rg-floor-badge">{{ grp.floor == null ? '未分层' : grp.floor + ' 层' }}</span>
          <span class="rg-floor-cnt">{{ grp.rooms.length }} 间</span>
          <span class="rg-floor-line"></span>
        </div>
        <div class="rg-grid">
          <div v-for="r in grp.rooms" :key="r.id" class="rg-room" :class="'rg-' + r.state" @click="openBeds(r)">
            <span v-if="r.gender" class="rg-gender" :class="r.gender === '女' ? 'f' : 'm'">{{ r.gender }}</span>
            <div class="rg-room-no">{{ r.room_no }}</div>
            <div class="rg-room-type" :title="r.dorm_type || ''">{{ r.dorm_type || '—' }}</div>
            <div class="rg-room-occ">{{ r.occupied + ' / ' + r.beds }}</div>
            <div class="rg-bar"><i :style="{width: r.beds ? Math.min(100, r.occupied / r.beds * 100) + '%' : '0%'}"></i></div>
          </div>
        </div>
      </div>
      <el-empty v-if="!gridFloors.length && !gridLoading" description="无房间数据" />
    </div>

    <!-- 房间详情窗：入住人 + 检查信息列表 -->
    <el-dialog v-model="bedsDialog.visible" width="820px" top="4vh" :close-on-click-modal="false" destroy-on-close>
      <template #header>
        <div class="rg-beds-title">
          <span>房间 {{ bedsInfo.room_no }}</span>
          <el-tag size="small" type="info">{{ bedsInfo.occupied }} / {{ bedsInfo.beds }} 已住</el-tag>
          <span class="rg-beds-ops">
            <el-button size="small" type="success" plain @click="openCreateCheck">
              <QtIcon name="plus" :size="13" />&nbsp;新增检查
            </el-button>
          </span>
        </div>
      </template>
      <div v-loading="bedsDialog.loading">
        <!-- 入住人（只读，仅详情） -->
        <div class="rg-beds-grid">
          <div v-for="b in bedsInfo.bed_list" :key="b.bed_no" class="rg-bed"
               :class="b.occupied ? 'used' : 'free'">
            <template v-if="b.occupied && b.student">
              <div class="rg-bed-no">床位 {{ b.bed_no }} · {{ b.student.stay_status_label || '待入住' }}</div>
              <div class="rg-bed-name">{{ b.student.name }}
                <span class="rg-bed-sex">{{ b.student.gender_label || b.student.gender }}</span></div>
              <div class="rg-bed-line">{{ b.student.student_no }}</div>
              <div class="rg-bed-line" v-if="b.student.nationality">国籍：{{ b.student.nationality }}</div>
              <div class="rg-bed-ops">
                <a @click="openPersonShow(b.student)">详情</a>
              </div>
            </template>
            <template v-else-if="b.occupied">
              <div class="rg-bed-no">床位 {{ b.bed_no }} · 办理中</div>
              <div class="rg-bed-name">已占用</div>
            </template>
            <template v-else>
              <div class="rg-bed-free">○ 床位 {{ b.bed_no }} · 空闲</div>
            </template>
          </div>
        </div>

        <!-- 检查信息列表 -->
        <div class="rg-room-info">
          <div class="rs-check-head">
            <div class="rg-sec-t">检查信息</div>
            <div class="rs-check-filter">
              <el-date-picker v-model="checkQuery.date" type="date" value-format="YYYY-MM-DD"
                placeholder="检查日期" clearable style="width:150px" @change="loadChecks" />
              <el-select v-model="checkQuery.rectify" placeholder="状态" clearable style="width:110px" @change="loadChecks">
                <el-option label="已整改" value="done" />
                <el-option label="未整改" value="pending" />
              </el-select>
              <el-input v-model.trim="checkQuery.keyword" placeholder="关键字" clearable style="width:150px" @keyup.enter="loadChecks" />
              <el-button size="small" @click="loadChecks"><QtIcon name="search" :size="12" />&nbsp;搜索</el-button>
            </div>
          </div>
          <el-table :data="checkRows" size="small" v-loading="checkLoading" style="width:100%">
            <el-table-column prop="check_date" label="检查日期" width="110" />
            <el-table-column label="用电/违规/隐患" min-width="240">
              <template #default="{ row }">
                <div class="rs-tags">
                  <el-tag v-for="t in checkTags(row)" :key="t" size="small" type="danger" disable-transitions>{{ t }}</el-tag>
                  <span v-if="!checkTags(row).length" class="rs-none">无异常</span>
                </div>
              </template>
            </el-table-column>
            <el-table-column prop="remark" label="隐患问题描述" min-width="160" show-overflow-tooltip />
            <el-table-column prop="rectify_measure" label="整改措施" min-width="160" show-overflow-tooltip />
            <el-table-column label="状态" width="100">
              <template #default="{ row }">
                <el-tag :type="row.rectify === 'done' ? 'success' : 'warning'" size="small" disable-transitions>
                  {{ row.rectify_label || (row.rectify === 'done' ? '已整改' : '未整改') || '—' }}
                </el-tag>
              </template>
            </el-table-column>
            <el-table-column prop="images" label="图片" width="90">
              <template #default="{ row }">
                <el-image v-if="row.images?.length" :src="row.images[0]" :preview-src-list="row.images"
                  fit="cover" class="rs-thumb" :preview-teleported="true" />
                <span v-else>—</span>
              </template>
            </el-table-column>
            <el-table-column label="操作" width="150" fixed="right">
              <template #default="{ row }">
                <a class="qt-link" @click="openCheckShow(row)">详情</a>
                <a class="qt-link" @click="openCheckEdit(row)">编辑</a>
                <a class="qt-link danger" @click="onCheckDelete(row)">删除</a>
              </template>
            </el-table-column>
            <template #empty><el-empty description="该房间暂无检查记录" :image-size="60" /></template>
          </el-table>
          <div class="rs-pager">
            <el-pagination background layout="total, prev, pager, next" :total="checkTotal"
              :page-size="checkQuery.pageSize" :current-page="checkQuery.page"
              @current-change="(p) => { checkQuery.page = p; loadChecks(); }" />
          </div>
        </div>
      </div>
    </el-dialog>

    <!-- 新增 / 编辑检查 -->
    <el-dialog v-model="checkDialog.visible" :title="checkDialog.isEdit ? '编辑检查' : '新增检查'"
      width="760px" top="4vh" :close-on-click-modal="false" destroy-on-close>
      <el-form ref="checkFormRef" :model="checkForm" :rules="checkRules" label-width="120px">
        <div class="form-grid-2">
          <el-form-item label="房间号">
            <el-input :value="bedsInfo.room_no" disabled />
          </el-form-item>
          <el-form-item label="检查日期" prop="check_date">
            <el-date-picker v-model="checkForm.check_date" type="date" value-format="YYYY-MM-DD" placeholder="请选择" style="width:100%" />
          </el-form-item>
        </div>
        <el-form-item label="检查人员" prop="inspector_ids">
          <el-select v-model="checkForm.inspector_ids" multiple collapse-tags collapse-tags-tooltip
            placeholder="可多选" style="width:100%">
            <el-option v-for="u in users" :key="u.id" :label="u.name" :value="u.id" />
          </el-select>
        </el-form-item>

        <div class="check-list-title">用电安全检查</div>
        <div class="check-list">
          <div v-for="it in electricItems" :key="it.key" class="check-row">
            <span class="check-label">{{ it.label }}</span>
            <el-radio-group v-model="checkForm[it.key]">
              <el-radio :value="true">是</el-radio>
              <el-radio :value="false">否</el-radio>
            </el-radio-group>
          </div>
        </div>

        <div class="check-list-title">违规电器</div>
        <div class="check-list">
          <div class="check-row">
            <span class="check-label">使用大于或等于1000瓦的电器设备</span>
            <el-radio-group v-model="checkForm.high_wattage">
              <el-radio :value="true">是</el-radio><el-radio :value="false">否</el-radio>
            </el-radio-group>
          </div>
          <div class="check-row">
            <span class="check-label">其他</span>
            <el-radio-group v-model="checkForm.other_appliance">
              <el-radio :value="true">是</el-radio><el-radio :value="false">否</el-radio>
            </el-radio-group>
          </div>
        </div>

        <div class="check-list-title">安全隐患</div>
        <div class="check-list">
          <div v-for="it in hazardItems" :key="it.key" class="check-row">
            <span class="check-label">{{ it.label }}</span>
            <el-radio-group v-model="checkForm[it.key]">
              <el-radio :value="true">是</el-radio><el-radio :value="false">否</el-radio>
            </el-radio-group>
          </div>
        </div>

        <el-form-item label="图片" style="margin-top:12px">
          <el-upload list-type="picture-card" :file-list="fileList" :http-request="uploadImage"
            :on-remove="removeImage" accept="image/jpeg,image/png">
            <QtIcon name="plus" :size="16" />
          </el-upload>
          <div class="hint">支持 jpg / png，最多 9 张</div>
        </el-form-item>
        <el-form-item label="隐患问题描述">
          <el-input v-model.trim="checkForm.remark" type="textarea" :rows="2" placeholder="选填" />
        </el-form-item>
        <el-form-item label="整改措施">
          <el-input v-model.trim="checkForm.rectify_measure" type="textarea" :rows="2" placeholder="选填" />
        </el-form-item>
        <el-form-item label="状态">
          <el-radio-group v-model="checkForm.rectify">
            <el-radio value="done">已整改</el-radio>
            <el-radio value="pending">未整改</el-radio>
          </el-radio-group>
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="checkDialog.visible = false">取消</el-button>
        <el-button type="primary" :loading="checkDialog.saving" @click="onSaveCheck">保存</el-button>
      </template>
    </el-dialog>

    <!-- 检查详情（只读） -->
    <el-dialog v-model="showDialog.visible" title="检查详情" width="700px" top="6vh" destroy-on-close>
      <el-descriptions :column="1" border v-if="showRow">
        <el-descriptions-item label="检查日期">{{ showRow.check_date }}</el-descriptions-item>
        <el-descriptions-item label="检查人员">{{ showRow.inspectors_text || '—' }}</el-descriptions-item>
        <el-descriptions-item label="用电安全检查">
          <span v-for="it in electricItems" :key="it.key" class="rs-detail-item">{{ it.label }}：{{ showRow.fire_items?.[it.key]?.text || '—' }}</span>
        </el-descriptions-item>
        <el-descriptions-item label="违规电器">
          ≥1000瓦：{{ showRow.high_wattage ? '是' : '否' }}；其他：{{ showRow.other_appliance ? '是' : '否' }}
        </el-descriptions-item>
        <el-descriptions-item label="安全隐患">
          <span v-for="it in hazardItems" :key="it.key" class="rs-detail-item">{{ it.label }}：{{ showRow.fire_items?.[it.key]?.text || '—' }}</span>
        </el-descriptions-item>
        <el-descriptions-item label="隐患问题描述">{{ showRow.remark || '—' }}</el-descriptions-item>
        <el-descriptions-item label="整改措施">{{ showRow.rectify_measure || '—' }}</el-descriptions-item>
        <el-descriptions-item label="状态">{{ showRow.rectify_label || '—' }}</el-descriptions-item>
        <el-descriptions-item label="现场图片">
          <el-image v-for="(img, i) in showRow.images || []" :key="i" :src="img" :preview-src-list="showRow.images"
            fit="cover" class="rs-thumb" :preview-teleported="true" />
          <span v-if="!showRow.images?.length">—</span>
        </el-descriptions-item>
      </el-descriptions>
    </el-dialog>

    <!-- 住宿人员详情（复用共用组件） -->
    <AccommodationDialogs ref="accDialogs" @saved="() => {}" />
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import QtIcon from '../components/QtIcon.vue';
import AccommodationDialogs from '../components/AccommodationDialogs.vue';
import { roomApi } from '../api/room';
import { safetyApi } from '../api/safety';
import http from '../api/index';
import { useAuthStore } from '../stores/auth';

const auth = useAuthStore();

const electricItems = [
  { key: 'private_wiring', label: '是否私拉乱接' },
  { key: 'strip_overload', label: '插线板过载' },
  { key: 'power_off', label: '人走断电' },
];
const hazardItems = [
  { key: 'trash_at_door', label: '是否存放垃圾、废旧物品' },
  { key: 'smoke_blocked', label: '遮挡烟感报警器' },
];

// ---------- 网图 ----------
const gq = reactive({ floor: null, room_no: '' });
const gridFloors = ref([]);
const gridStats = reactive({ total: 0, full: 0, partial: 0, empty: 0 });
const gridLoading = ref(false);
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

// ---------- 房间详情 ----------
const bedsDialog = reactive({ visible: false, loading: false });
const bedsInfo = reactive({ room: null, room_id: null, room_no: '', beds: 0, occupied: 0, bed_list: [] });
async function openBeds(r) {
  Object.assign(bedsInfo, { room: r, room_id: r.id, room_no: r.room_no, beds: r.beds, occupied: r.occupied, bed_list: [] });
  bedsDialog.visible = true;
  Object.assign(checkQuery, { date: '', rectify: '', keyword: '', page: 1, pageSize: 10 });
  await Promise.all([loadBeds(), loadChecks()]);
}
async function loadBeds() {
  bedsDialog.loading = true;
  try {
    const res = await roomApi.beds(bedsInfo.room_id);
    Object.assign(bedsInfo, res.data || {});
    bedsInfo.room = bedsInfo.room || null;
  } finally {
    bedsDialog.loading = false;
  }
}
const accDialogs = ref();
function openPersonShow(student) { accDialogs.value.openDetail(student); }

// ---------- 检查记录列表 ----------
const checkQuery = reactive({ date: '', rectify: '', keyword: '', page: 1, pageSize: 10 });
const checkRows = ref([]);
const checkTotal = ref(0);
const checkLoading = ref(false);

async function loadChecks() {
  if (!bedsInfo.room_id) return;
  checkLoading.value = true;
  try {
    const params = { room_id: bedsInfo.room_id, page: checkQuery.page, pageSize: checkQuery.pageSize };
    if (checkQuery.date) params.date = checkQuery.date;
    if (checkQuery.rectify) params.rectify = checkQuery.rectify;
    if (checkQuery.keyword) params.keyword = checkQuery.keyword;
    const res = await safetyApi.roomChecks(params);
    checkRows.value = res.data?.list || [];
    checkTotal.value = res.data?.total || 0;
  } finally {
    checkLoading.value = false;
  }
}

function checkTags(row) {
  const f = row.fire_items || {};
  const out = [];
  electricItems.forEach((it) => { if (f[it.key]?.value === true) out.push(it.label); });
  if (row.high_wattage) out.push('≥1000瓦电器');
  if (row.other_appliance) out.push('其他违规电器');
  hazardItems.forEach((it) => { if (f[it.key]?.value === true) out.push(it.label); });
  return out;
}

// ---------- 新增 / 编辑检查 ----------
const checkDialog = reactive({ visible: false, isEdit: false, editId: null, saving: false });
const checkFormRef = ref();
const users = ref([]);
const fileList = ref([]);
const checkForm = reactive({});

function blankCheck() {
  const f = {
    check_date: today(), inspector_ids: auth.user?.id ? [auth.user.id] : [],
    high_wattage: false, other_appliance: false,
    remark: '', rectify_measure: '', rectify: 'pending', images: [],
  };
  electricItems.forEach((it) => { f[it.key] = false; });
  hazardItems.forEach((it) => { f[it.key] = false; });
  return f;
}
const checkRules = {
  check_date: [{ required: true, message: '请选择检查日期', trigger: 'change' }],
  inspector_ids: [{ required: true, type: 'array', min: 1, message: '请选择检查人员', trigger: 'change' }],
};

function today() {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

async function openCreateCheck() {
  checkDialog.isEdit = false;
  checkDialog.editId = null;
  Object.assign(checkForm, blankCheck());
  fileList.value = [];
  checkDialog.visible = true;
}

async function openCheckEdit(row) {
  const res = await safetyApi.roomShow(row.id);
  const d = res.data || row;
  const f = blankCheck();
  f.check_date = d.check_date;
  f.inspector_ids = d.inspector_ids || [];
  f.high_wattage = !!d.high_wattage;
  f.other_appliance = !!d.other_appliance;
  f.remark = d.remark || '';
  f.rectify_measure = d.rectify_measure || '';
  f.rectify = d.rectify || 'pending';
  f.images = d.images || [];
  electricItems.concat(hazardItems).forEach((it) => {
    f[it.key] = d.fire_items?.[it.key]?.value ?? false;
  });
  checkDialog.isEdit = true;
  checkDialog.editId = row.id;
  Object.assign(checkForm, f);
  fileList.value = (f.images || []).map((url, i) => ({ name: `图片${i + 1}`, url }));
  checkDialog.visible = true;
}

async function onSaveCheck() {
  await checkFormRef.value.validate();
  const payload = {
    category: 'dorm_fire',
    check_date: checkForm.check_date,
    room_id: bedsInfo.room_id,
    inspector_ids: checkForm.inspector_ids,
    high_wattage: !!checkForm.high_wattage,
    other_appliance: !!checkForm.other_appliance,
    remark: checkForm.remark || null,
    rectify_measure: checkForm.rectify_measure || null,
    rectify: checkForm.rectify || null,
    result: 'normal',
    images: (checkForm.images || []).slice(-9),
  };
  electricItems.concat(hazardItems).forEach((it) => { payload[it.key] = !!checkForm[it.key]; });
  checkDialog.saving = true;
  try {
    if (checkDialog.isEdit) {
      await safetyApi.update(checkDialog.editId, payload);
      ElMessage.success('已保存');
    } else {
      await safetyApi.store(payload);
      ElMessage.success('已添加检查');
    }
    checkDialog.visible = false;
    await loadChecks();
  } finally {
    checkDialog.saving = false;
  }
}

async function onCheckDelete(row) {
  await ElMessageBox.confirm('确定删除这条检查记录吗？', '提示', { type: 'warning' });
  await safetyApi.destroy(row.id);
  ElMessage.success('已删除');
  loadChecks();
}

// ---------- 检查详情 ----------
const showDialog = reactive({ visible: false });
const showRow = ref(null);
async function openCheckShow(row) {
  const res = await safetyApi.roomShow(row.id);
  showRow.value = res.data || row;
  showDialog.visible = true;
}

// ---------- 图片上传 ----------
async function uploadImage({ file, onSuccess }) {
  const fd = new FormData();
  fd.append('file', file);
  const res = await safetyApi.upload(fd);
  const url = res.data?.url;
  if (!checkForm.images) checkForm.images = [];
  checkForm.images.push(res.data?.name || url);
  onSuccess?.({ name: file.name, url });
}
function removeImage(_file, fileListNew) {
  const names = (fileListNew || []).map((f) => f.url?.split('name=')[1] || f.name).filter(Boolean);
  checkForm.images = (checkForm.images || []).filter((n) => names.includes(n));
}

onMounted(async () => {
  loadGrid();
  try {
    const res = await http.get('/users/options');
    users.value = res.data || [];
  } catch { users.value = []; }
});
</script>

<style scoped>
/* 复用房源网图样式 */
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
.rg-room .rg-gender{position:absolute;top:9px;right:9px;font-size:10px;padding:1px 6px;border-radius:8px}
.rg-gender.m{background:#e8f2ff;color:#409eff}.rg-gender.f{background:#fdeef5;color:#e65a9e}
.rg-room.rg-full{background:#fdf6ec;border-color:#f5dab1}.rg-room.rg-full .rg-room-no,.rg-room.rg-full .rg-room-occ{color:#e6a23c}.rg-room.rg-full .rg-bar i{background:#e6a23c}
.rg-room.rg-partial{background:#f0f9eb;border-color:#c2e7b0}.rg-room.rg-partial .rg-room-no,.rg-room.rg-partial .rg-room-occ{color:#67c23a}.rg-room.rg-partial .rg-bar i{background:#67c23a}
.rg-room.rg-empty .rg-room-no{color:var(--text-primary,#303133)}.rg-room.rg-empty .rg-room-occ{color:#909399}
.rg-beds-title{display:flex;align-items:center;gap:10px;font-size:17px;font-weight:700}
.rg-beds-ops{margin-left:auto;display:flex;gap:8px}
.rg-beds-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:10px}
.rg-bed{border:1px solid var(--line,#ebeef5);border-radius:8px;padding:11px 12px;font-size:12px;line-height:1.7}
.rg-bed.used{background:#f0f9eb;border-color:#c2e7b0}
.rg-bed.free{background:#fafafa;border:1px dashed #e4e4e4;display:flex;flex-direction:column;align-items:center;justify-content:center;min-height:76px}
.rg-bed-no{font-weight:700;font-size:12px;color:var(--text-muted)}
.rg-bed-name{font-weight:700;font-size:15px;color:#303133}
.rg-bed-sex{font-size:11px;font-weight:400;color:#67c23a;margin-left:4px}
.rg-bed-line{font-size:11px;color:var(--text-muted)}
.rg-bed-free{font-size:12px;color:var(--text-muted)}
.rg-bed-ops{display:flex;flex-wrap:wrap;gap:8px;margin-top:8px;padding-top:7px;border-top:1px dashed var(--line,#ebeef5)}
.rg-bed-ops a{font-size:11px;color:var(--primary,#409eff);cursor:pointer}
.rg-bed-ops a:hover{text-decoration:underline}
.rg-room-info{margin-top:18px}
.rg-sec-t{font-size:14px;font-weight:700;padding-left:9px;border-left:3px solid var(--primary,#409eff);line-height:1.2}
.rs-check-head{display:flex;align-items:center;justify-content:space-between;margin-bottom:12px}
.rs-check-filter{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.rs-tags{display:flex;flex-wrap:wrap;gap:4px}
.rs-none{color:var(--text-muted);font-size:12px}
.rs-thumb{width:40px;height:40px;border-radius:4px;cursor:pointer}
.rs-pager{display:flex;justify-content:flex-end;margin-top:12px}
.rs-detail-item{display:block;font-size:12px;line-height:1.9}
.qt-link{color:var(--primary,#409eff);cursor:pointer;font-size:12px;margin-right:10px}
.qt-link.danger{color:#f56c6c}
.qt-link:hover{text-decoration:underline}
.form-grid-2{display:grid;grid-template-columns:1fr 1fr;gap:0 16px}
.check-list-title{font-size:13px;font-weight:700;color:var(--text-primary,#303133);margin:14px 0 6px;padding-left:8px;border-left:3px solid var(--primary,#409eff)}
.check-list{border:1px solid var(--line,#ebeef5);border-radius:6px;padding:6px 12px;background:#fafafa}
.check-row{display:flex;align-items:center;justify-content:space-between;min-height:34px;font-size:13px}
.check-label{color:var(--text-primary,#303133)}
.hint{font-size:11px;color:var(--text-muted);margin-top:4px}
@media(max-width:1000px){.rg-stats{grid-template-columns:repeat(2,1fr)}.rg-legend{margin-left:0}}
</style>
