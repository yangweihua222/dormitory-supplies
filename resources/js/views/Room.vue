<template>
  <div class="qt-page">
    <!-- 顶部：统计 -->
    <div class="rg-stats">
      <div class="rg-stat"><div class="rg-stat-n">{{ gridStats.total }}</div><div class="rg-stat-l">房间总数</div></div>
      <div class="rg-stat s-full"><div class="rg-stat-n">{{ gridStats.full }}</div><div class="rg-stat-l">已住满</div></div>
      <div class="rg-stat s-partial"><div class="rg-stat-n">{{ gridStats.partial }}</div><div class="rg-stat-l">未住满</div></div>
      <div class="rg-stat s-empty"><div class="rg-stat-n">{{ gridStats.empty }}</div><div class="rg-stat-l">空房</div></div>
      <div class="rg-stat"><div class="rg-stat-n">{{ gridStats.occupied }} / {{ gridStats.beds }}</div><div class="rg-stat-l">已住 / 总床位</div></div>
      <div class="rg-stat s-rate"><div class="rg-stat-n">{{ occupancyRate }}%</div><div class="rg-stat-l">入住率</div></div>
    </div>

    <!-- 网格筛选条 -->
    <div class="qt-filter-bar">
      <div class="qt-filter">
        <span class="qt-filter-label">楼层</span>
        <el-select v-model="gq.floor" placeholder="全部" clearable style="width:120px">
          <el-option v-for="f in floors" :key="f" :label="f + ' 层'" :value="f" />
        </el-select>
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">房间性别</span>
        <el-select v-model="gq.gender" placeholder="全部" clearable style="width:110px">
          <el-option v-for="g in genders" :key="g" :label="g" :value="g" />
        </el-select>
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">宿舍类型</span>
        <el-select v-model="gq.dorm_type" placeholder="全部" clearable style="width:150px">
          <el-option v-for="t in dormTypes" :key="t" :label="t" :value="t" />
        </el-select>
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">状态</span>
        <el-select v-model="gq.state" placeholder="全部" clearable style="width:120px">
          <el-option label="未住满" value="partial" /><el-option label="已住满" value="full" />
          <el-option label="空房" value="empty" />
        </el-select>
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">房间号</span>
        <el-input v-model.trim="gq.room_no" placeholder="搜索" clearable style="width:130px" @keyup.enter="loadGrid" />
      </div>
      <el-button type="primary" @click="loadGrid"><QtIcon name="search" :size="13" />&nbsp;查询</el-button>
      <el-button type="primary" @click="openCreate"><QtIcon name="plus" :size="13" />&nbsp;添加房源</el-button>
      <div class="rg-legend">
        <span><i class="rg-dot s-partial"></i>未住满</span>
        <span><i class="rg-dot s-full"></i>已住满</span>
        <span><i class="rg-dot s-empty"></i>空房</span>
      </div>
    </div>

    <!-- 网格视图（唯一视图） -->
    <div v-loading="gridLoading">
      <div v-for="grp in gridFloors" :key="grp.floor" class="rg-floor">
        <div class="rg-floor-h">
          <span class="rg-floor-badge">{{ grp.floor == null ? '未分层' : grp.floor + ' 层' }}</span>
          <span class="rg-floor-cnt">{{ grp.rooms.length }} 间</span>
          <span class="rg-floor-line"></span>
        </div>
        <div class="rg-grid">
          <div v-for="r in grp.rooms" :key="r.id" class="rg-room" :class="'rg-' + r.state"
               @click="openBeds(r)">
            <span v-if="r.gender" class="rg-gender" :class="r.gender === '女' ? 'f' : 'm'">{{ r.gender }}</span>
            <div class="rg-room-no">{{ r.room_no }}</div>
            <div class="rg-room-type" :title="r.dorm_type || ''">{{ r.dorm_type || '—' }}</div>
            <div class="rg-room-occ">{{ r.occupied + ' / ' + r.beds }}</div>
            <div class="rg-bar"><i :style="{width: r.beds ? Math.min(100, r.occupied / r.beds * 100) + '%' : '0%'}"></i></div>
          </div>
        </div>
      </div>
      <el-empty v-if="!gridFloors.length && !gridLoading" description="暂无符合条件的房间" />
    </div>

    <!-- 新增/编辑弹窗（字段严格按 房源信息.xlsx 的 10 列） -->
    <el-dialog v-model="dialog.visible" :title="dialog.isEdit ? '编辑房源' : '添加房源'"
      width="620px" :close-on-click-modal="false" destroy-on-close>
      <el-form ref="formRef" :model="form" :rules="rules" label-width="120px">
        <el-form-item label="房间号" prop="room_no">
          <el-input v-model.trim="form.room_no" placeholder="如：302" />
        </el-form-item>
        <el-form-item label="房间性别" prop="gender">
          <el-select v-model="form.gender" placeholder="请选择" clearable style="width:100%">
            <el-option v-for="g in genders" :key="g" :label="g" :value="g" />
          </el-select>
        </el-form-item>
        <el-form-item label="床位数" prop="beds">
          <el-input-number v-model="form.beds" :min="0" :max="99" />
        </el-form-item>
        <el-form-item label="住宿标准" prop="lodging_standard">
          <el-input v-model="form.lodging_standard" placeholder="请输入住宿标准" />
        </el-form-item>
        <el-form-item label="宿舍类型名称" prop="dorm_type">
          <el-select v-model="form.dorm_type" placeholder="请选择或填写" filterable allow-create clearable style="width:100%">
            <el-option v-for="t in dormTypes" :key="t" :label="t" :value="t" />
          </el-select>
        </el-form-item>
        <el-form-item label="楼层" prop="floor">
          <el-input-number v-model="form.floor" :min="0" :max="200" controls-position="right" />
        </el-form-item>
        <el-form-item label="房间面积(平米)" prop="area">
          <el-input-number v-model="form.area" :min="0" :precision="2" controls-position="right" />
        </el-form-item>
        <el-form-item label="是否加长床位" prop="extended_bed">
          <el-switch v-model="form.extended_bed" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="dialog.visible = false">取 消</el-button>
        <el-button type="primary" :loading="dialog.saving" @click="onSave">保 存</el-button>
      </template>
    </el-dialog>

    <!-- 房间床位窗 -->
    <el-dialog v-model="bedsDialog.visible" width="720px" :close-on-click-modal="false" destroy-on-close>
      <template #header>
        <div class="rg-beds-title">
          <span>房间 {{ bedsInfo.room_no }}</span>
          <el-tag size="small" type="info">{{ bedsInfo.occupied }} / {{ bedsInfo.beds }} 已住</el-tag>
          <span class="rg-beds-ops">
            <el-button size="small" type="primary" plain @click="openEdit(bedsInfo.room)">编辑房源</el-button>
            <el-button size="small" type="danger" plain @click="onDelete(bedsInfo.room)">删除房源</el-button>
          </span>
        </div>
      </template>
      <div v-loading="bedsDialog.loading">
        <div class="rg-beds-grid">
          <div v-for="b in bedsInfo.bed_list" :key="b.bed_no" class="rg-bed"
               :class="b.occupied ? 'used' : 'free'">
            <template v-if="b.occupied && b.student">
              <div class="rg-bed-no">床位 {{ b.bed_no }} · 已住</div>
              <div class="rg-bed-name">{{ b.student.name }}
                <span class="rg-bed-sex">{{ b.student.gender }}</span></div>
              <div class="rg-bed-line">{{ b.student.student_no }}</div>
              <div class="rg-bed-line" v-if="b.student.nationality">国籍：{{ b.student.nationality }}</div>
            </template>
            <template v-else-if="b.occupied">
              <div class="rg-bed-no">床位 {{ b.bed_no }} · 已住</div>
              <div class="rg-bed-name">已占用</div>
            </template>
            <template v-else>
              <div class="rg-bed-free">○ 床位 {{ b.bed_no }} · 空闲</div>
            </template>
          </div>
        </div>
        <div class="rg-beds-tip">床位号与学生信息取自住宿信息表；历史数据未登记床位号的按在住记录顺序占位。</div>

        <div class="rg-room-info">
          <div class="rg-sec-t">房源信息（房源信息.xlsx 字段）</div>
          <el-descriptions :column="1" border size="small" class="rg-field-tbl">
            <el-descriptions-item label="房间号">{{ bedsInfo.room?.room_no ?? '—' }}</el-descriptions-item>
            <el-descriptions-item label="房间性别">{{ bedsInfo.room?.gender || '—' }}</el-descriptions-item>
            <el-descriptions-item label="床位数">{{ bedsInfo.room?.beds ?? '—' }}</el-descriptions-item>
            <el-descriptions-item label="住宿标准">{{ bedsInfo.room?.lodging_standard ?? '—' }}</el-descriptions-item>
            <el-descriptions-item label="宿舍类型名称">{{ bedsInfo.room?.dorm_type || '—' }}</el-descriptions-item>
            <el-descriptions-item label="楼层">{{ bedsInfo.room?.floor != null ? bedsInfo.room.floor + ' 层' : '—' }}</el-descriptions-item>
            <el-descriptions-item label="房间面积(平米)">{{ bedsInfo.room?.area || '—' }}</el-descriptions-item>
            <el-descriptions-item label="是否加长床位">{{ bedsInfo.room?.extended_bed ? '是' : '否' }}</el-descriptions-item>
            <el-descriptions-item label="修改人">{{ bedsInfo.room?.updated_by_name || '—' }}</el-descriptions-item>
            <el-descriptions-item label="修改时间">{{ bedsInfo.room?.updated_at || '—' }}</el-descriptions-item>
          </el-descriptions>
        </div>
      </div>
    </el-dialog>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { roomApi } from '../api/room';
import QtIcon from '../components/QtIcon.vue';

// ---------- 网格视图 ----------
const gridLoading = ref(false);
const gridFloors = ref([]);
const gridStats = ref({ total: 0, full: 0, partial: 0, empty: 0, beds: 0, occupied: 0 });
const genders = ref(['男', '女']);
const dormTypes = ref([]);
const floors = ref([]);
const gq = reactive({ floor: null, gender: '', dorm_type: '', state: '', room_no: '' });
const occupancyRate = computed(() => gridStats.value.beds
    ? Math.round(gridStats.value.occupied / gridStats.value.beds * 100) : 0);

async function loadGrid() {
    gridLoading.value = true;
    try {
        const params = {};
        if (gq.floor !== null && gq.floor !== '') params.floor = gq.floor;
        if (gq.gender) params.gender = gq.gender;
        if (gq.dorm_type) params.dorm_type = gq.dorm_type;
        if (gq.state) params.state = gq.state;
        if (gq.room_no) params.room_no = gq.room_no;
        const res = await roomApi.grid(params);
        gridFloors.value = res.data.floors || [];
        gridStats.value = res.data.stats || gridStats.value;
    } finally {
        gridLoading.value = false;
    }
}

// ---------- 房间床位窗 ----------
const bedsDialog = reactive({ visible: false, loading: false });
const bedsInfo = reactive({ room: null, room_id: null, room_no: '', beds: 0, occupied: 0, bed_list: [] });
async function openBeds(r) {
    Object.assign(bedsInfo, { room: r, room_id: r.id, room_no: r.room_no, beds: r.beds, occupied: r.occupied, bed_list: [] });
    bedsDialog.visible = true;
    bedsDialog.loading = true;
    try {
        const res = await roomApi.beds(r.id);
        Object.assign(bedsInfo, res.data || {});
        bedsInfo.room = r;
    } finally {
        bedsDialog.loading = false;
    }
}

// ---------- 新增/编辑弹窗 ----------
const formRef = ref();
const dialog = reactive({ visible: false, isEdit: false, saving: false, editId: null });

/** 表单字段严格对齐 房源信息.xlsx 的可填列；修改人/修改时间由系统自动录入，不在表单展示 */
function emptyForm() {
    return {
        room_no: '', gender: '', beds: 4, lodging_standard: '',
        dorm_type: '', floor: null, area: null, extended_bed: false,
    };
}
const form = reactive(emptyForm());

const rules = {
    room_no: [{ required: true, message: '请填写房间号', trigger: 'blur' }],
    beds: [{ required: true, message: '请填写床位数', trigger: 'change' }],
};

function openCreate() {
    dialog.isEdit = false;
    dialog.editId = null;
    Object.assign(form, emptyForm());
    dialog.visible = true;
}

function openEdit(row) {
    if (!row) return;
    bedsDialog.visible = false;
    dialog.isEdit = true;
    dialog.editId = row.id;
    Object.assign(form, emptyForm(), {
        room_no: row.room_no,
        gender: row.gender || '',
        beds: row.beds ?? 4,
        lodging_standard: row.lodging_standard ?? '',
        dorm_type: row.dorm_type || '',
        floor: row.floor ?? null,
        area: row.area ?? null,
        extended_bed: !!row.extended_bed,
    });
    dialog.visible = true;
}

async function onSave() {
    await formRef.value.validate();
    const payload = {
        room_no: form.room_no,
        gender: form.gender || null,
        beds: form.beds,
        lodging_standard: form.lodging_standard === '' ? null : form.lodging_standard,
        dorm_type: form.dorm_type || null,
        floor: form.floor ?? null,
        area: form.area ?? null,
        extended_bed: !!form.extended_bed,
    };
    dialog.saving = true;
    try {
        if (dialog.isEdit) {
            await roomApi.update(dialog.editId, payload);
            ElMessage.success('已保存');
        } else {
            await roomApi.store(payload);
            ElMessage.success('已添加');
        }
        dialog.visible = false;
        loadGrid();
    } catch (e) {
        if (e?.data?.errors) {
            const errs = e.data.errors;
            formRef.value.fields?.forEach((f) => {
                const msg = errs[f.prop]?.[0];
                if (msg) { f.validateMessage = msg; f.validateState = 'error'; }
            });
        }
    } finally {
        dialog.saving = false;
    }
}

async function onDelete(row) {
    if (!row) return;
    await ElMessageBox.confirm(`确定删除房间「${row.room_no}」吗？`, '提示', { type: 'warning' });
    const res = await roomApi.destroy(row.id);
    // 后端删除保护（如房间有在住学生）返回 HTTP 200 + code!=0，拦截器不会抛错，需在此按业务码处理
    if (res?.code !== 0) {
        ElMessage.error(res?.message || '删除失败');
        return;
    }
    bedsDialog.visible = false;
    ElMessage.success('已删除');
    loadGrid();
}

onMounted(async () => {
    const opt = await roomApi.options();
    genders.value = opt.data.genders || ['男', '女'];
    dormTypes.value = opt.data.dorm_types || [];
    floors.value = opt.data.floors || [];
    loadGrid();
});
</script>

<style scoped>
/* ===== 网格视图 ===== */
.rg-stats{display:grid;grid-template-columns:repeat(6,1fr);gap:12px;margin-bottom:16px}
.rg-stat{background:#fff;border:1px solid var(--line,#ebeef5);border-radius:10px;padding:14px 16px}
.rg-stat-n{font-size:24px;font-weight:700;line-height:1.1}
.rg-stat-l{font-size:12px;color:var(--text-muted);margin-top:6px}
.rg-stat.s-full .rg-stat-n{color:#f56c6c}.rg-stat.s-partial .rg-stat-n{color:#67c23a}
.rg-stat.s-empty .rg-stat-n{color:#909399}.rg-stat.s-rate .rg-stat-n{color:var(--primary,#409eff)}
.rg-legend{display:flex;gap:14px;align-items:center;margin-left:auto;flex-wrap:wrap}
.rg-legend>span{display:flex;align-items:center;gap:5px;font-size:12px;color:var(--text-muted)}
.rg-dot{width:11px;height:11px;border-radius:3px;display:inline-block}
.rg-dot.s-partial{background:#67c23a}.rg-dot.s-full{background:#f56c6c}
.rg-dot.s-empty{background:#c0c4cc}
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
.rg-room.rg-full{background:#fef0f0;border-color:#fbc4c4}.rg-room.rg-full .rg-room-no,.rg-room.rg-full .rg-room-occ{color:#f56c6c}.rg-room.rg-full .rg-bar i{background:#f56c6c}
.rg-room.rg-partial{background:#f0f9eb;border-color:#c2e7b0}.rg-room.rg-partial .rg-room-no,.rg-room.rg-partial .rg-room-occ{color:#67c23a}.rg-room.rg-partial .rg-bar i{background:#67c23a}
.rg-room.rg-empty .rg-room-no{color:var(--text-primary,#303133)}.rg-room.rg-empty .rg-room-occ{color:#909399}

/* ===== 床位窗 ===== */
.rg-beds-title{display:flex;align-items:center;gap:10px;font-size:17px;font-weight:700}
.rg-beds-ops{margin-left:auto;display:flex;gap:8px}
.rg-beds-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:10px}
.rg-bed{border:1px solid var(--line,#ebeef5);border-radius:8px;padding:11px 12px;font-size:12px;line-height:1.7}
.rg-bed.used{background:#f0f9eb;border-color:#c2e7b0}
.rg-bed.free{background:#fafafa;border:1px dashed #e4e4e4;display:flex;align-items:center;justify-content:center;min-height:76px}
.rg-bed-no{font-weight:700;font-size:12px;color:var(--text-muted)}
.rg-bed-name{font-weight:700;font-size:15px;color:#303133}
.rg-bed-sex{font-size:11px;font-weight:400;color:#67c23a;margin-left:4px}
.rg-bed-line{font-size:11px;color:var(--text-muted)}
.rg-bed-free{font-size:12px;color:var(--text-muted)}
.rg-beds-tip{font-size:12px;color:var(--text-muted);margin-top:14px;padding-top:12px;border-top:1px dashed var(--line,#ebeef5)}
/* 房源信息表（xlsx 字段） */
.rg-room-info{margin-top:18px}
.rg-sec-t{font-size:14px;font-weight:700;padding-left:9px;border-left:3px solid var(--primary,#409eff);line-height:1.2;margin-bottom:12px}
.rg-field-tbl :deep(.el-descriptions__label){width:150px;background:#f7f8fa;color:var(--text-muted);font-weight:500}
.rg-field-tbl :deep(.el-descriptions__content){color:var(--text-primary,#303133)}
@media(max-width:1000px){.rg-stats{grid-template-columns:repeat(3,1fr)}.rg-legend{margin-left:0}}
</style>
