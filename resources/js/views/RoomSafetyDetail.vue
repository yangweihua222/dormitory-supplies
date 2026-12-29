<template>
  <el-dialog v-model="visible" title="房间检查" width="1100px" top="3vh"
    style="--el-dialog-width:1100px;width:1100px;max-width:calc(100vw - var(--qt-sidebar-w) - 32px)"
    :close-on-click-modal="false" :before-close="onRoomBeforeClose" destroy-on-close append-to-body class="rsd-dialog rsd-layer-dialog">
    <template #header>
      <div class="rsd-head-left">
        <span class="rsd-title">房间 {{ bedsInfo.room_no }}</span>
        <el-tag size="small" type="info">{{ bedsInfo.occupied }} / {{ bedsInfo.beds }} 已住</el-tag>
        <el-button v-if="!checkDialog.isEdit" size="small" type="primary" @click="openHistory">当次未整改记录</el-button>
        <el-button v-else size="small" @click="cancelEdit"><QtIcon name="back" :size="13" />&nbsp;返回</el-button>
      </div>
    </template>

    <!-- 学生信息 -->
    <div class="rsd-section">
      <div class="rsd-sec-title">学生信息</div>
      <div v-loading="bedsLoading" class="rsd-beds-grid">
        <div v-for="b in bedsInfo.bed_list" :key="b.bed_no" class="rg-bed"
             :class="b.occupied ? 'used' : 'free'">
          <template v-if="b.occupied && b.student">
            <div class="rg-bed-no">床位 {{ b.bed_no }} · {{ b.student.stay_status_label || '待入住' }}</div>
            <div class="rg-bed-name">{{ b.student.name }}
              <span class="rg-bed-sex">{{ b.student.gender_label || b.student.gender }}</span></div>
            <div class="rg-bed-line">{{ b.student.student_no }}<span v-if="b.student.nationality"> · {{ b.student.nationality }}</span></div>
          </template>
          <template v-else-if="b.occupied">
            <div class="rg-bed-no">床位 {{ b.bed_no }} · 办理中</div>
            <div class="rg-bed-name">已占用</div>
          </template>
          <template v-else>
            <div class="rg-bed-free">○ 床位 {{ b.bed_no }} · 空闲</div>
          </template>
        </div>
        <el-empty v-if="!bedsInfo.bed_list?.length && !bedsLoading" description="暂无床位数据" :image-size="50" />
      </div>
    </div>

    <!-- 检查信息：新增与编辑共用 -->
    <div class="rsd-section">
      <div class="rsd-sec-title">检查信息</div>
      <el-form ref="checkFormRef" :model="checkForm" :rules="checkRules" label-position="top">
        <div class="rs-check-layout">
        <div class="rs-check-groups">
          <div v-for="sec in checkSections" :key="sec.title" class="rs-check-section">
            <div class="rs-check-sec-title">{{ sec.title }}</div>
            <div class="rs-check-items">
              <div v-for="it in sec.items" :key="it.key" class="rs-check-item rs-check-item-form">
                <span class="rs-check-item-label">{{ it.label }}</span>
                <el-radio-group v-model="checkForm[it.key]" size="small">
                  <el-radio :value="true">是</el-radio>
                  <el-radio :value="false">否</el-radio>
                </el-radio-group>
              </div>
            </div>
          </div>
        </div>
        <div class="rs-form-fields">
          <div class="rs-check-section rs-section-hygiene">
            <div class="rs-check-sec-title">房间卫生<span class="rs-hygiene-clear" v-if="hasHygieneScore" @click="clearHygiene">清空评分</span></div>
            <div class="rs-check-items">
              <div v-for="it in hygieneItems" :key="it.key" class="rs-check-item rs-check-item-form rs-hygiene-item">
                <span class="rs-check-item-label">{{ it.label }}</span>
                <el-radio-group v-model="checkForm.hygiene_items[it.key]" size="small">
                  <el-radio v-for="g in hygieneGrades" :key="g.value" :value="g.value">{{ g.label }}</el-radio>
                </el-radio-group>
              </div>
            </div>
          </div>
          <div class="rs-check-section rs-section-measure">
            <div class="rs-check-sec-title">采取措施</div>
            <div class="rs-check-items">
              <div class="rs-check-item rs-check-item-form">
                <span class="rs-check-item-label">是否没收违规物品</span>
                <el-radio-group v-model="checkForm.rectify_measure" size="small" @change="onMeasureChange">
                  <el-radio value="是">是</el-radio>
                  <el-radio value="否">否</el-radio>
                </el-radio-group>
              </div>
              <div v-if="checkForm.rectify_measure === '是'" class="rs-confiscated-field">
                <span class="rs-check-item-label">没收了什么违禁物品</span>
                <el-input v-model.trim="checkForm.confiscated_items" type="textarea" :rows="2"
                  maxlength="500" placeholder="选填，请填写没收的违禁物品" />
              </div>
            </div>
          </div>
          <el-form-item label="隐患问题描述">
            <el-input v-model.trim="checkForm.remark" type="textarea" :rows="2" placeholder="选填" />
          </el-form-item>
          <el-form-item label="现场图片" class="rs-field-image">
            <el-upload list-type="picture-card" :file-list="fileList" :http-request="uploadImage"
              :on-remove="removeImage" accept="image/jpeg,image/png">
              <QtIcon name="plus" :size="16" />
            </el-upload>
          </el-form-item>
          <el-form-item label="状态" class="rs-field-status">
            <el-select v-model="checkForm.rectify" placeholder="请选择" style="width:240px">
              <el-option label="已整改" value="done" />
              <el-option label="未整改" value="pending" />
            </el-select>
          </el-form-item>
        </div>
        </div>
      </el-form>
      <div class="rs-form-actions">
        <el-button type="primary" :loading="checkDialog.saving" @click="onSaveCheck">保存</el-button>
      </div>
    </div>

    <Teleport to="body">
      <el-dialog v-model="historyDialog.visible" width="1100px" top="3vh"
        style="--el-dialog-width:1100px;width:1100px;max-width:calc(100vw - var(--qt-sidebar-w) - 32px)"
        destroy-on-close append-to-body class="rsd-history-dialog rsd-layer-dialog">
        <template #header>
          <div class="rsd-head-left">
            <span class="rsd-title">当次未整改记录</span>
            <el-button size="small" @click="closeHistory"><QtIcon name="back" :size="13" />&nbsp;返回</el-button>
          </div>
        </template>
    <div class="qt-filter-bar">
      <div class="qt-filter">
        <span class="qt-filter-label">检查日期</span>
        <el-date-picker v-model="checkQuery.date" type="date" value-format="YYYY-MM-DD"
          placeholder="请选择" clearable style="width:150px" @change="loadChecks" />
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">状态</span>
        <el-select v-model="checkQuery.rectify" placeholder="全部" clearable style="width:110px" @change="loadChecks">
          <el-option label="已整改" value="done" />
          <el-option label="未整改" value="pending" />
        </el-select>
      </div>
      <el-button type="primary" @click="loadChecks"><QtIcon name="search" :size="13" />&nbsp;查询</el-button>
      <el-button :loading="exporting" @click="onExportChecks"><QtIcon name="download" :size="13" />&nbsp;导出</el-button>
    </div>
    <div class="qt-table-wrap rs-history-table">
      <el-table :data="checkRows" size="small" v-loading="checkLoading" style="width:100%">
        <el-table-column type="index" label="序号" width="70" :index="(i) => (checkQuery.page - 1) * checkQuery.pageSize + i + 1" />
        <el-table-column prop="check_date" label="检查日期" width="110" />
        <el-table-column label="检查人员" min-width="130" show-overflow-tooltip>
          <template #default="{ row }">{{ row.inspectors_text || '—' }}</template>
        </el-table-column>
        <el-table-column prop="remark" label="隐患问题描述" min-width="150" show-overflow-tooltip />
        <el-table-column label="采取措施" min-width="160" show-overflow-tooltip>
          <template #default="{ row }">{{ row.rectify_measure }}{{ row.confiscated_items ? '（没收：' + row.confiscated_items + '）' : '' }}</template>
        </el-table-column>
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
        <el-table-column label="操作" width="190" fixed="right">
          <template #default="{ row }">
            <div class="row-actions">
              <a class="qt-link" @click="openCheckShow(row)"><QtIcon name="eye" :size="13" /> 详情</a>
              <a class="qt-link" @click="openCheckEdit(row)"><QtIcon name="edit" :size="13" /> 编辑</a>
              <a class="qt-link danger" @click="onCheckDelete(row)"><QtIcon name="trash" :size="13" /> 删除</a>
            </div>
          </template>
        </el-table-column>
        <template #empty><el-empty description="该房间暂无检查记录" :image-size="60" /></template>
      </el-table>
      <div class="rs-pager">
        <el-pagination background layout="total, sizes, prev, pager, next" :total="checkTotal"
          :page-sizes="[10, 15, 20, 50]" :page-size="checkQuery.pageSize" :current-page="checkQuery.page"
          @size-change="(s) => { checkQuery.pageSize = s; checkQuery.page = 1; loadChecks(); }"
          @current-change="(p) => { checkQuery.page = p; loadChecks(); }" />
      </div>
    </div>
      </el-dialog>
    </Teleport>

    <!-- 检查详情（只读） -->
    <el-dialog v-model="showDialog.visible" width="1100px" top="3vh"
      style="--el-dialog-width:1100px;width:1100px;max-width:calc(100vw - var(--qt-sidebar-w) - 32px)"
      destroy-on-close append-to-body class="rsd-detail-dialog rsd-layer-dialog">
      <template #header>
        <div class="rsd-head-left">
          <span class="rsd-title">检查详情</span>
          <el-button size="small" @click="backFromDetail"><QtIcon name="back" :size="13" />&nbsp;返回</el-button>
        </div>
      </template>
      <div class="rsd-section rs-detail-section" v-if="showRow">
        <div class="rsd-sec-title">学生信息</div>
        <div class="rsd-beds-grid">
          <div v-for="b in bedsInfo.bed_list" :key="b.bed_no" class="rg-bed" :class="b.occupied ? 'used' : 'free'">
            <template v-if="b.occupied && b.student">
              <div class="rg-bed-no">床位 {{ b.bed_no }} · {{ b.student.stay_status_label || '待入住' }}</div>
              <div class="rg-bed-name">{{ b.student.name }} <span class="rg-bed-sex">{{ b.student.gender_label || b.student.gender }}</span></div>
              <div class="rg-bed-line">{{ b.student.student_no }}<span v-if="b.student.nationality"> · {{ b.student.nationality }}</span></div>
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
      </div>
      <div class="rsd-section rs-detail-section" v-if="showRow">
        <div class="rsd-sec-title">检查信息</div>
        <div class="rs-detail-meta-bar">
          <span>检查日期：<b>{{ showRow.check_date || '—' }}</b></span>
          <span>检查人员：<b>{{ showRow.inspectors_text || '—' }}</b></span>
        </div>
        <div class="rs-check-layout">
          <div class="rs-check-groups">
            <div v-for="sec in checkSections" :key="sec.title" class="rs-check-section">
              <div class="rs-check-sec-title">{{ sec.title }}</div>
              <div class="rs-check-items">
                <div v-for="it in sec.items" :key="it.key" class="rs-check-item rs-check-item-form">
                  <span class="rs-check-item-label">{{ it.label }}</span>
                  <el-radio-group :model-value="detailValue(showRow, it.key)" disabled size="small">
                    <el-radio :value="true">是</el-radio>
                    <el-radio :value="false">否</el-radio>
                  </el-radio-group>
                </div>
              </div>
            </div>
          </div>
          <div class="rs-form-fields">
            <div class="rs-check-section rs-section-hygiene">
              <div class="rs-check-sec-title">房间卫生<span class="rs-hygiene-overall" v-if="showRow.hygiene_grade_label">综合：{{ showRow.hygiene_grade_label }}</span></div>
              <div class="rs-check-items">
                <div v-for="it in hygieneItems" :key="it.key" class="rs-check-item rs-check-item-form rs-hygiene-item">
                  <span class="rs-check-item-label">{{ it.label }}</span>
                  <el-radio-group :model-value="showRow.hygiene_items?.[it.key]" disabled size="small">
                    <el-radio v-for="g in hygieneGrades" :key="g.value" :value="g.value">{{ g.label }}</el-radio>
                  </el-radio-group>
                </div>
              </div>
            </div>
            <div class="rs-check-section rs-section-measure">
              <div class="rs-check-sec-title">采取措施</div>
              <div class="rs-check-items">
                <div class="rs-check-item rs-check-item-form">
                  <span class="rs-check-item-label">是否没收违规物品</span>
                  <el-radio-group :model-value="showRow.rectify_measure" disabled size="small">
                    <el-radio value="是">是</el-radio>
                    <el-radio value="否">否</el-radio>
                  </el-radio-group>
                </div>
                <div v-if="showRow.rectify_measure === '是'" class="rs-confiscated-readonly">
                  <span class="rs-check-item-label">没收了什么违禁物品</span>
                  <div class="rs-readonly-text">{{ showRow.confiscated_items || '—' }}</div>
                </div>
              </div>
            </div>
            <el-form-item label="隐患问题描述">
              <div class="rs-readonly-text">{{ showRow.remark || '—' }}</div>
            </el-form-item>
            <el-form-item label="现场图片" class="rs-field-image">
              <div class="rs-readonly-images">
                <el-image v-for="(img, i) in showRow.images || []" :key="i" :src="img" :preview-src-list="showRow.images" fit="cover" class="rs-thumb" :preview-teleported="true" />
                <span v-if="!showRow.images?.length">—</span>
              </div>
            </el-form-item>
            <el-form-item label="状态" class="rs-field-status">
              <el-select :model-value="showRow.rectify || 'pending'" disabled style="width:100%">
                <el-option label="已整改" value="done" />
                <el-option label="未整改" value="pending" />
              </el-select>
            </el-form-item>
          </div>
        </div>
      </div>
    </el-dialog>

    <AccommodationDialogs ref="accDialogs" @saved="() => {}" />
  </el-dialog>
</template>

<script setup>
import { computed, reactive, ref } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import QtIcon from '../components/QtIcon.vue';
import AccommodationDialogs from '../components/AccommodationDialogs.vue';
import { roomApi } from '../api/room';
import { safetyApi } from '../api/safety';
import { useAuthStore } from '../stores/auth';

const emit = defineEmits(['saved']);
const auth = useAuthStore();
const visible = ref(false);

const electricItems = [
  { key: 'private_wiring', label: '是否私拉乱接' },
  { key: 'strip_overload', label: '插线板过载' },
  { key: 'power_off', label: '人走断电' },
];
const hazardItems = [
  { key: 'trash_at_door', label: '是否存放垃圾、废旧物品' },
  { key: 'smoke_blocked', label: '遮挡烟感报警器' },
];

// 房间卫生 5 项评分（选填；综合等级由后端按 5 项分值求平均后四舍五入得出）
const hygieneItems = [
  { key: 'desk_floor_clean', label: '室内桌面、地面干净整洁，物品摆放整齐' },
  { key: 'garbage_sort', label: '做好房间垃圾分类，房间无异味' },
  { key: 'no_bed_move', label: '不私自挪动床位，不妨碍他人正常生活' },
  { key: 'bed_tidy', label: '床面整洁、衣被叠放整齐' },
  { key: 'bathroom_clean', label: '卫生间地面、台面、马桶、洗手池干净' },
];
const hygieneGrades = [
  { value: 'excellent', label: '优秀' },
  { value: 'good', label: '良好' },
  { value: 'pass', label: '合格' },
  { value: 'fail', label: '不合格' },
];

// ---------- 房间 / 床位 ----------
const bedsLoading = ref(false);
const bedsInfo = reactive({ room_id: null, room_no: '', beds: 0, occupied: 0, bed_list: [] });
async function loadBeds() {
  if (!bedsInfo.room_id) return;
  bedsLoading.value = true;
  try {
    const res = await roomApi.beds(bedsInfo.room_id);
    Object.assign(bedsInfo, res.data || {});
  } finally {
    bedsLoading.value = false;
  }
}
const accDialogs = ref();
function openPersonShow(student) { accDialogs.value.openDetail(student); }

// ---------- 检查记录列表 ----------
const checkQuery = reactive({ date: '', rectify: '', page: 1, pageSize: 10 });
const checkRows = ref([]);
const checkTotal = ref(0);
const checkLoading = ref(false);
const exporting = ref(false);
const historyDialog = reactive({ visible: false });

function openHistory() {
  checkQuery.page = 1;
  historyDialog.visible = true;
  loadChecks();
}

async function loadChecks() {
  if (!bedsInfo.room_id) return;
  checkLoading.value = true;
  try {
    const params = { room_id: bedsInfo.room_id, page: checkQuery.page, pageSize: checkQuery.pageSize };
    if (checkQuery.date) params.date = checkQuery.date;
    if (checkQuery.rectify) params.rectify = checkQuery.rectify;
    const res = await safetyApi.roomChecks(params);
    checkRows.value = res.data?.list || [];
    checkTotal.value = res.data?.total || 0;
  } finally {
    checkLoading.value = false;
  }
}

/** 历史检查导出：按当前房间 + 当前筛选条件，导出全部记录（不分页） */
async function onExportChecks() {
  exporting.value = true;
  try {
    const params = { room_id: bedsInfo.room_id, room_no: bedsInfo.room_no };
    if (checkQuery.date) params.date = checkQuery.date;
    if (checkQuery.rectify) params.rectify = checkQuery.rectify;
    const res = await safetyApi.roomChecksExport(params);
    const blob = res instanceof Blob ? res : new Blob([res?.data ?? res]);
    const disposition = res?.headers?.['content-disposition'] || '';
    const m = disposition.match(/filename\*=UTF-8''([^;]+)/);
    let name = `${bedsInfo.room_no || '房间'}历史检查.xlsx`;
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

// ---------- 新增 / 编辑检查 ----------
const checkDialog = reactive({ isEdit: false, editId: null, saving: false, fromHistory: false });
const checkFormRef = ref();
const fileList = ref([]);
const checkForm = reactive({});
const checkSections = [
  { title: '用电安全检查', items: electricItems },
  { title: '违规电器', items: [
    { key: 'high_wattage', label: '使用大于或等于1000瓦的电器设备' },
    { key: 'other_appliance', label: '其他' },
  ] },
  { title: '安全隐患', items: hazardItems },
];

function blankCheck() {
  const f = {
    check_date: today(), inspector_ids: auth.user?.id ? [auth.user.id] : [],
    high_wattage: null, other_appliance: null,
    remark: '', rectify_measure: '', confiscated_items: '', rectify: 'pending', images: [],
    hygiene_items: {},
  };
  electricItems.forEach((it) => { f[it.key] = null; });
  hazardItems.forEach((it) => { f[it.key] = null; });
  return f;
}
const checkRules = {};
function onMeasureChange(val) { if (val !== '是') checkForm.confiscated_items = ''; }
const hasHygieneScore = computed(() => hygieneItems.some((it) => checkForm.hygiene_items?.[it.key]));
function clearHygiene() { checkForm.hygiene_items = {}; }

function today() {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

async function openCheckEdit(row) {
  historyDialog.visible = false;
  const res = await safetyApi.roomShow(row.id);
  const d = res.data || row;
  const f = blankCheck();
  f.check_date = d.check_date || today();
  f.inspector_ids = d.inspector_ids?.length ? d.inspector_ids : (auth.user?.id ? [auth.user.id] : []);
  f.high_wattage = d.high_wattage ?? null;
  f.other_appliance = d.other_appliance ?? null;
  f.remark = d.remark || '';
  f.rectify_measure = d.rectify_measure || '';
  f.confiscated_items = d.confiscated_items || '';
  f.rectify = d.rectify || 'pending';
  f.images = d.images || [];
  f.hygiene_items = { ...(d.hygiene_items || {}) };
  electricItems.concat(hazardItems).forEach((it) => {
    f[it.key] = d.fire_items?.[it.key]?.value ?? null;
  });
  checkDialog.isEdit = true;
  checkDialog.fromHistory = true;
  checkDialog.editId = row.id;
  Object.assign(checkForm, f);
  fileList.value = (f.images || []).map((url, i) => ({ name: `图片${i + 1}`, url }));
}

async function onSaveCheck() {
  await checkFormRef.value.validate();
  const sysDate = checkForm.check_date || today();
  const sysInspectors = checkForm.inspector_ids?.length ? checkForm.inspector_ids : (auth.user?.id ? [auth.user.id] : []);
  if (!sysInspectors.length) { ElMessage.error('未获取到当前登录人，无法保存'); return; }
  // 任一隐患项勾选即为 abnormal，否则 normal；后端在 normal 时会清空整改状态，
  // 若写死 normal 会导致用户选的状态存不进去。
  const hasIssue = ['private_wiring', 'strip_overload', 'power_off', 'trash_at_door', 'smoke_blocked']
    .some((k) => !!checkForm[k]) || !!checkForm.high_wattage || !!checkForm.other_appliance;
  const payload = {
    category: 'dorm_fire',
    check_date: sysDate,
    room_id: bedsInfo.room_id,
    inspector_ids: sysInspectors,
    high_wattage: checkForm.high_wattage ?? null,
    other_appliance: checkForm.other_appliance ?? null,
    remark: checkForm.remark || null,
    rectify_measure: checkForm.rectify_measure || null,
    confiscated_items: checkForm.rectify_measure === '是' ? (checkForm.confiscated_items || null) : null,
    rectify: checkForm.rectify || null,
    result: hasIssue ? 'abnormal' : 'normal',
    hygiene_items: checkForm.hygiene_items || {},
    images: (checkForm.images || []).slice(-9),
  };
  electricItems.concat(hazardItems).forEach((it) => { payload[it.key] = checkForm[it.key] ?? null; });
  checkDialog.saving = true;
  try {
    if (checkDialog.isEdit) {
      await safetyApi.update(checkDialog.editId, payload);
      ElMessage.success('已保存');
    } else {
      await safetyApi.store(payload);
      ElMessage.success('已添加检查');
    }
    const fromHistory = checkDialog.fromHistory;
    resetCheckForm();
    emit('saved');
    if (fromHistory) {
      historyDialog.visible = true;
      await loadChecks();
    } else {
      visible.value = false;
    }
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

function resetCheckForm() {
  checkDialog.isEdit = false;
  checkDialog.editId = null;
  checkDialog.fromHistory = false;
  Object.assign(checkForm, blankCheck());
  fileList.value = [];
}

function cancelEdit() {
  const fromHistory = checkDialog.fromHistory;
  resetCheckForm();
  if (fromHistory) {
    historyDialog.visible = true;
    loadChecks();
  }
}

function closeHistory() {
  historyDialog.visible = false;
}

function backFromDetail() {
  showDialog.visible = false;
}

function onRoomBeforeClose(done) {
  if (checkDialog.isEdit && checkDialog.fromHistory) {
    cancelEdit();
    return;
  }
  historyDialog.visible = false;
  showDialog.visible = false;
  done();
}

// ---------- 检查详情 ----------
function detailValue(row, key) {
  if (key === 'high_wattage' || key === 'other_appliance') return row[key] ?? null;
  return row.fire_items?.[key]?.value ?? null;
}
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

function open(room) {
  visible.value = true;
  bedsInfo.room_id = room.id;
  bedsInfo.room_no = room.room_no || '';
  bedsInfo.beds = Number(room.beds) || 0;
  bedsInfo.occupied = Number(room.occupied) || 0;
  checkQuery.page = 1;
  checkQuery.date = '';
  checkQuery.rectify = '';
  historyDialog.visible = false;
  resetCheckForm();
  loadBeds();
}
defineExpose({ open });
</script>

<style>
/* 三个房间检查弹窗共用同一外壳尺寸：宽高固定，小屏仅整体等比缩减宽度。 */
.rsd-layer-dialog{width:1100px!important;max-width:calc(100vw - var(--qt-sidebar-w) - 32px)!important;height:800px!important;max-height:calc(100vh - 48px)!important;display:flex;flex-direction:column}
.rsd-layer-dialog .el-dialog__header{flex:0 0 auto}
.rsd-layer-dialog .el-dialog__body{flex:1 1 auto;min-height:0;overflow-y:auto;scrollbar-width:none}
.rsd-layer-dialog .el-dialog__body::-webkit-scrollbar{display:none}
.rsd-layer-dialog .el-dialog__footer{flex:0 0 auto}
.rsd-history-dialog .el-dialog__body{display:flex!important;flex-direction:column;overflow:hidden!important}
.rsd-history-dialog .rs-history-table{flex:1 1 auto!important;min-height:0;overflow:hidden;position:relative}
.rsd-history-dialog .rs-history-table>.el-table{position:absolute;inset:0 0 52px;height:calc(100% - 52px)!important}
.rsd-history-dialog .rs-pager{position:absolute;left:0;right:0;bottom:0;height:42px;margin-top:0;padding-top:10px;border-top:1px solid var(--line,#ebeef5);box-sizing:border-box}
</style>

<style scoped>
.rsd-dialog .el-dialog__body{padding:8px 16px 14px;max-height:90vh;overflow-y:auto}
.rsd-history-dialog :deep(.el-dialog__body){display:flex;flex-direction:column;padding:12px 16px 14px;overflow:hidden}
.rsd-history-dialog .qt-filter-bar{flex:0 0 auto}
.rs-history-table{flex:1 1 auto;min-height:0;display:flex;flex-direction:column;margin-top:12px}
.rs-history-table :deep(.el-table){flex:1 1 auto}
.rs-history-table :deep(.el-table__body-wrapper),.rs-history-table :deep(.el-table__empty-block){min-height:180px}
.rs-history-table .rs-pager{flex:0 0 auto;margin-top:10px}
.rsd-detail-dialog :deep(.el-dialog__body){padding:12px 16px 14px}
.rs-detail-section{margin-bottom:0}
.rs-detail-meta-bar{display:flex;gap:28px;padding:0 0 12px;margin-bottom:12px;border-bottom:1px solid var(--line,#ebeef5);font-size:13px;color:var(--text-muted)}
.rs-detail-meta-bar b{color:var(--text-primary,#303133);font-weight:600;margin-left:4px}
.rsd-detail-dialog :deep(.el-form-item__content){display:block;width:100%}
.rs-readonly-text{width:100%;box-sizing:border-box;min-height:44px;padding:6px 9px;border:1px solid var(--line,#ebeef5);border-radius:4px;background:#fafafa;color:var(--text-primary,#303133);font-size:13px;line-height:1.6;white-space:pre-wrap;word-break:break-word}
.rs-readonly-images{width:100%;display:flex;flex-wrap:wrap;gap:8px;min-height:44px;align-items:center;color:var(--text-muted)}
.rsd-detail-dialog :deep(.el-checkbox.is-disabled),.rsd-detail-dialog :deep(.el-select.is-disabled),.rsd-detail-dialog :deep(.el-radio.is-disabled){opacity:1}
.rsd-detail-dialog :deep(.el-checkbox__input.is-disabled+span.el-checkbox__label),.rsd-detail-dialog :deep(.el-radio__input.is-disabled+span.el-radio__label){color:var(--text-primary,#303133)}
.rsd-detail-dialog :deep(.el-select .el-input.is-disabled .el-input__wrapper){background:#fafafa;box-shadow:0 0 0 1px var(--line,#ebeef5) inset}
.rs-form-actions{display:flex;justify-content:flex-end;gap:8px;margin-top:8px}
.rsd-head-left{display:flex;align-items:center;gap:12px;width:100%;padding-right:36px;box-sizing:border-box}
.rsd-head-left .el-button{margin-left:auto}
.rsd-title{font-size:18px;font-weight:700;color:var(--text-primary,#303133)}
.rsd-section{background:#fff;border:1px solid var(--line,#ebeef5);border-radius:8px;padding:8px 14px;margin-bottom:8px}
.rsd-sec-title{font-size:14px;font-weight:700;padding-left:9px;border-left:3px solid var(--primary,#409eff);line-height:1.2;margin-bottom:6px}
.rsd-beds-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:6px}
.rg-bed{border:1px solid var(--line,#ebeef5);border-radius:6px;padding:3px 8px;font-size:11px;line-height:1.2}
.rg-bed.used{background:#f0f9eb;border-color:#c2e7b0}
.rg-bed.free{background:#fafafa;border:1px dashed #e4e4e4;display:flex;flex-direction:column;align-items:center;justify-content:center;min-height:38px}
.rg-bed-no{font-weight:700;font-size:11px;color:var(--text-muted)}
.rg-bed-name{font-weight:700;font-size:12px;color:#303133}
.rg-bed-sex{font-size:11px;font-weight:400;color:#67c23a;margin-left:4px}
.rg-bed-line{font-size:11px;color:var(--text-muted)}
.rg-bed-free{font-size:12px;color:var(--text-muted)}
.rg-bed-ops{display:flex;flex-wrap:wrap;gap:8px;margin-top:4px;padding-top:4px;border-top:1px dashed var(--line,#ebeef5)}
.rg-bed-ops a{font-size:11px;color:var(--primary,#409eff);cursor:pointer}
.rg-bed-ops a:hover{text-decoration:underline}
.rs-thumb{width:40px;height:40px;border-radius:4px;cursor:pointer}
.rs-pager{display:flex;justify-content:flex-end;margin-top:12px}
.rs-detail-item{display:block;font-size:12px;line-height:1.9}
.qt-link{color:var(--primary,#409eff);cursor:pointer;font-size:12px;margin-right:10px;display:inline-flex;align-items:center;gap:2px}
.qt-link.danger{color:#f56c6c}
.qt-link:hover{text-decoration:underline}
.row-actions{display:flex;flex-wrap:nowrap;align-items:center;gap:10px}
.row-actions .qt-link{margin-right:0}
.rs-form-body{padding:4px 2px 8px}
.rs-check-layout{display:grid;grid-template-columns:1fr;gap:8px;align-items:start}
/* 三组检查项横向三列：用电安全检查 | 违规电器 | 安全隐患 */
.rs-check-groups{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;margin-bottom:0}
.rs-detail-head{display:flex;flex-wrap:wrap;gap:8px 24px;padding:10px 14px;background:#f5f7fa;border-radius:8px;margin-bottom:16px;font-size:13px}
.rs-detail-meta{color:var(--text-muted)}
.rs-detail-meta b{color:var(--text-primary,#303133);font-weight:600;margin-left:4px}
.rs-detail-val{font-size:12px;color:var(--text-muted)}
.rs-detail-val.val-yes{color:#f56c6c;font-weight:600}
.rs-detail-text{font-size:13px;color:var(--text-primary,#303133);white-space:pre-wrap;line-height:1.6}
.rs-form-fields{margin-top:0;display:grid;grid-template-columns:1fr;gap:0;align-items:start}
.rs-form-fields .rs-field-image,.rs-form-fields .rs-field-status{grid-column:1 / -1}
:deep(.el-form-item){margin-bottom:4px}
:deep(.el-textarea__inner){height:32px;min-height:32px!important;padding:4px 8px}
:deep(.el-form-item__label){font-weight:600;padding-bottom:3px}
.rs-check-section{min-width:0}
.rs-check-sec-title{font-size:13px;font-weight:700;color:var(--text-primary,#303133);padding-left:9px;border-left:3px solid var(--primary,#409eff);margin-bottom:5px;line-height:1.2}
.rs-check-items{border:1px solid var(--line,#ebeef5);border-radius:8px;overflow:hidden;background:#fff}
.rs-check-item{display:flex;align-items:center;justify-content:space-between;gap:6px;min-height:24px;padding:0 9px;font-size:12px;border-bottom:1px solid var(--line,#ebeef5)}
.rs-check-item-form{justify-content:space-between;gap:10px}
.rs-check-item:last-child{border-bottom:none}
.rs-check-item:nth-child(odd){background:#fafbfc}
.rs-check-item-label{color:var(--text-primary,#303133);line-height:1.3}
/* 三列内每项：文字左对齐、是/否单选固定宽度右对齐，三列选项纵向对齐成一条线 */
.rs-check-groups .rs-check-items,
.rs-section-measure .rs-check-items{display:flex;flex-direction:column;gap:0;border:1px solid var(--line,#ebeef5);border-radius:8px;overflow:hidden;background:#fff}
.rs-check-groups .rs-check-item,
.rs-section-measure .rs-check-item{display:grid;grid-template-columns:minmax(0,1fr) 92px;align-items:center;gap:6px;min-height:28px;padding:0 9px;border:1px solid transparent;border-bottom:1px solid var(--line,#ebeef5);background:#fff}
.rs-check-groups .rs-check-item:nth-child(odd),
.rs-section-measure .rs-check-item:nth-child(odd){background:#fafbfc}
.rs-check-groups .rs-check-item:last-child,
.rs-section-measure .rs-check-item:last-child{border-bottom:none}
.rs-check-groups .rs-check-item-label,
.rs-section-measure .rs-check-item-label{line-height:1.3;word-break:break-all}
.rs-check-groups :deep(.el-radio-group),
.rs-section-measure :deep(.el-radio-group){flex:0 0 auto;display:flex;flex-wrap:nowrap;justify-content:flex-end;white-space:nowrap}
.rs-check-groups :deep(.el-radio),
.rs-section-measure :deep(.el-radio){margin-right:6px;height:22px}
.rs-check-groups :deep(.el-radio:last-child),
.rs-section-measure :deep(.el-radio:last-child){margin-right:0}
.rs-check-groups :deep(.el-radio__label),
.rs-section-measure :deep(.el-radio__label){font-size:12px}
.rs-confiscated-field,.rs-confiscated-readonly{padding:8px 9px;border-top:1px solid var(--line,#ebeef5);background:#fff}
.rs-confiscated-field .rs-check-item-label,.rs-confiscated-readonly .rs-check-item-label{display:block;margin-bottom:6px;font-weight:600}
:deep(.el-upload--picture-card),:deep(.el-upload-list--picture-card .el-upload-list__item){width:48px;height:48px;line-height:48px}
/* 房间卫生 5 项：标签左、4 档评分右对齐，选项横排不换行 */
.rs-section-hygiene{margin-bottom:8px}
.rs-section-hygiene .rs-check-items{display:flex;flex-direction:column;gap:0;border:1px solid var(--line,#ebeef5);border-radius:8px;overflow:hidden;background:#fff}
.rs-section-hygiene .rs-hygiene-item{display:grid;grid-template-columns:minmax(0,1fr) 260px;align-items:center;gap:8px;min-height:30px;padding:0 9px;border:1px solid transparent;border-bottom:1px solid var(--line,#ebeef5);background:#fff}
.rs-section-hygiene .rs-hygiene-item:nth-child(odd){background:#fafbfc}
.rs-section-hygiene .rs-hygiene-item:last-child{border-bottom:none}
.rs-section-hygiene .rs-check-item-label{line-height:1.3;word-break:break-all}
.rs-section-hygiene :deep(.el-radio-group){flex:0 0 auto;display:flex;flex-wrap:nowrap;justify-content:flex-end;white-space:nowrap}
.rs-section-hygiene :deep(.el-radio){margin-right:6px;height:22px}
.rs-section-hygiene :deep(.el-radio:last-child){margin-right:0}
.rs-section-hygiene :deep(.el-radio__label){font-size:12px}
.rs-hygiene-clear{float:right;font-size:11px;font-weight:400;color:var(--primary,#409eff);cursor:pointer}
.rs-hygiene-clear:hover{text-decoration:underline}
.rs-hygiene-overall{float:right;font-size:11px;font-weight:600;color:#67c23a}
@media (max-width:820px){.rs-section-hygiene .rs-hygiene-item{grid-template-columns:minmax(0,1fr) 220px}}
/* 小屏：弹窗右缘避开侧栏，三组检查项由三列回落为单列，避免横向裁切 */
@media (max-width:1080px){.rs-check-groups{grid-template-columns:1fr}}
@media (max-width:900px){.rsd-beds-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.rs-check-layout{grid-template-columns:1fr}.rs-form-fields{grid-template-columns:1fr}}
.hint{font-size:11px;color:var(--text-muted);margin-top:4px}
</style>
