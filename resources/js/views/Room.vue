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
      <el-dropdown @command="onImportCommand">
        <el-button>导入<QtIcon name="chevron" :size="12" /></el-button>
        <template #dropdown>
          <el-dropdown-menu>
            <el-dropdown-item command="room">导入房源（excel）</el-dropdown-item>
            <el-dropdown-item command="person">导入住宿人（excel）</el-dropdown-item>
            <el-dropdown-item command="tpl-room" divided>下载房源导入模板</el-dropdown-item>
            <el-dropdown-item command="tpl-person">下载住宿导入模板</el-dropdown-item>
          </el-dropdown-menu>
        </template>
      </el-dropdown>
      <el-dropdown @command="onRoomExportCommand">
        <el-button>导出<QtIcon name="chevron" :size="12" /></el-button>
        <template #dropdown>
          <el-dropdown-menu>
            <el-dropdown-item command="room">导出房源</el-dropdown-item>
            <el-dropdown-item command="person">导出住宿人</el-dropdown-item>
          </el-dropdown-menu>
        </template>
      </el-dropdown>
      <el-button @click="openBatchCheckout"><QtIcon name="upload" :size="13" />&nbsp;批量退宿</el-button>
      <el-button @click="openAccommodationHistory"><QtIcon name="history" :size="13" />&nbsp;住宿历史</el-button>
      <el-button type="primary" plain @click="openArrangeCheckin"><QtIcon name="plus" :size="13" />&nbsp;安排入住</el-button>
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
            <div class="rg-room-ops">
              <el-button link size="small" type="primary" title="编辑房源" @click.stop="openEdit(r)"><QtIcon name="edit" :size="13" /></el-button>
              <el-button link size="small" type="primary" title="删除房源" @click.stop="onDelete(r)"><QtIcon name="trash" :size="13" /></el-button>
            </div>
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
            <el-button size="small" type="success" plain @click="openArrangeCheckin(bedsInfo.room)">安排入住</el-button>
          </span>
        </div>
      </template>
      <div v-loading="bedsDialog.loading">
        <div class="rg-beds-grid">
          <div v-for="b in bedsInfo.bed_list" :key="b.bed_no" class="rg-bed"
               :class="b.occupied ? (b.student?.stay_status === 'pending_checkin' ? 'pending' : 'used') : 'free'"
               :title="b.occupied ? '' : '点击安排入住'"
               @click="!b.occupied && openArrangeCheckin(bedsInfo.room, b.bed_no)">
            <template v-if="b.occupied && b.student">
              <div class="rg-bed-no">床位 {{ b.bed_no }} · {{ b.student.stay_status_label || '待入住' }}</div>
              <div class="rg-bed-name">{{ b.student.name }}
                <span class="rg-bed-sex">{{ b.student.gender_label || b.student.gender }}</span></div>
              <div class="rg-bed-line">{{ b.student.student_no }}</div>
              <div class="rg-bed-line" v-if="b.student.nationality">国籍：{{ b.student.nationality }}</div>
              <div class="rg-bed-ops">
                <a @click="openPersonShow(b.student)">详情</a>
                <a @click="openPersonEdit(b.student)">编辑</a>
                <a @click="openPersonTransfer(b.student, bedsInfo.room)">调宿</a>
                <a @click="openPersonCheckout(b.student, bedsInfo.room)">退宿</a>
                <a class="danger" @click="onPersonDelete(b.student)">删除</a>
              </div>
            </template>
            <template v-else-if="b.occupied">
              <div class="rg-bed-no">床位 {{ b.bed_no }} · 办理中</div>
              <div class="rg-bed-name">已占用</div>
            </template>
            <template v-else>
              <div class="rg-bed-free">○ 床位 {{ b.bed_no }} · 空闲</div>
              <div class="rg-bed-add-tip">点击安排入住</div>
            </template>
          </div>
        </div>
        <div class="rg-room-info">
          <div class="rg-sec-t">房源信息</div>
          <el-descriptions :column="1" border size="small" class="rg-field-tbl">
            <el-descriptions-item label="房间号">{{ bedsInfo.room?.room_no ?? '—' }}</el-descriptions-item>
            <el-descriptions-item label="房间性别">{{ bedsInfo.room?.gender || '—' }}</el-descriptions-item>
            <el-descriptions-item label="床位数">{{ bedsInfo.room?.beds ?? '—' }}</el-descriptions-item>
            <el-descriptions-item label="住宿标准">{{ bedsInfo.room?.lodging_standard ?? '—' }}</el-descriptions-item>
            <el-descriptions-item label="宿舍类型名称">{{ bedsInfo.room?.dorm_type || '—' }}</el-descriptions-item>
            <el-descriptions-item label="楼层">{{ bedsInfo.room?.floor != null ? bedsInfo.room.floor + ' 层' : '—' }}</el-descriptions-item>
            <el-descriptions-item label="房间面积(平米)">{{ bedsInfo.room?.area || '—' }}</el-descriptions-item>
            <el-descriptions-item label="是否加长床位">{{ bedsInfo.room?.extended_bed ? '是' : '否' }}</el-descriptions-item>
            <el-descriptions-item label="操作人">{{ bedsInfo.room?.updated_by_name || '—' }}</el-descriptions-item>
            <el-descriptions-item label="修改时间">{{ bedsInfo.room?.updated_at || '—' }}</el-descriptions-item>
          </el-descriptions>
        </div>
      </div>
    </el-dialog>

    <!-- 住宿人员详情 / 登记 / 编辑 / 调宿 / 退宿：与住宿管理页共用同一组件 -->
    <AccommodationDialogs ref="accDialogs" @saved="onAccSaved" />

    <!-- 导入弹窗 -->
    <el-dialog v-model="importDialog.visible" :title="importDialog.title" width="520px" destroy-on-close>
      <div class="acm-import">
        <p class="acm-import-tip">上传 Excel 后按「预安排入住」批量生成待办理申请单（占床位），请在「住宿办理」中办理入住；按学号判重跳过已存在记录。</p>
        <el-button link type="primary" @click="onDownloadTemplate">下载导入模板</el-button>
        <el-upload :auto-upload="false" :limit="1" accept=".xlsx,.xls" :on-change="onImportFileChange">
          <el-button type="primary" plain>选择 Excel 文件</el-button>
          <template #tip><div class="acm-upload-tip">支持 .xlsx / .xls，单次一个文件</div></template>
        </el-upload>
        <div v-if="importResult" class="acm-import-result">
          <el-alert :title="importResult.message || '导入完成'" :type="importResult.errors?.length ? 'warning' : 'success'" :closable="false" show-icon />
          <div v-if="importResult.errors?.length" class="acm-import-errors">
            <div v-for="(e, i) in importResult.errors.slice(0, 10)" :key="i">{{ e }}</div>
          </div>
        </div>
      </div>
      <template #footer>
        <el-button @click="importDialog.visible = false">取 消</el-button>
        <el-button type="primary" :loading="importDialog.saving" :disabled="!importFile" @click="onImportSubmit">确 定 导 入</el-button>
      </template>
    </el-dialog>

    <!-- 住宿历史：按学生分组，展开查看预安排与正式办理完整时间线 -->
    <el-dialog v-model="accommodationHistory.visible" title="住宿历史" width="1080px" :close-on-click-modal="false" destroy-on-close>
      <div class="th-filter">
        <el-input v-model.trim="accommodationHistory.q.keyword" placeholder="学号 / 姓名 / 房间号 / 操作人" clearable style="width:240px" @keyup.enter="loadAccommodationHistory(1)" />
        <el-select v-model="accommodationHistory.q.action" placeholder="全部业务" clearable style="width:120px">
          <el-option label="入住" value="checkin" /><el-option label="调宿" value="transfer" /><el-option label="退宿" value="checkout" />
        </el-select>
        <el-select v-model="accommodationHistory.q.stage" placeholder="全部环节" clearable style="width:120px">
          <el-option label="预安排" value="pre" /><el-option label="正式办理" value="complete" />
        </el-select>
        <el-button type="primary" @click="loadAccommodationHistory(1)"><QtIcon name="search" :size="13" />&nbsp;查询</el-button>
        <el-button style="margin-left:auto" @click="onAccommodationHistoryExport"><QtIcon name="download" :size="13" />&nbsp;导出</el-button>
      </div>
      <el-table ref="historyTableRef" :data="accommodationHistory.rows" v-loading="accommodationHistory.loading" size="small" border row-key="student_no">
        <el-table-column type="expansion">
          <template #default="{ row }">
            <div class="ah-timeline">
              <div v-for="event in row.events" :key="event.id" class="ah-event">
                <span class="ah-time">{{ event.action_at || '—' }}</span>
                <el-tag size="small" :type="event.stage === 'pre' ? 'warning' : 'success'">{{ event.action_label }}</el-tag>
                <span class="ah-route">{{ event.from_room_no || '—' }}<i v-if="event.from_room_no && event.room_no"> → </i>{{ event.room_no || '—' }}</span>
                <span v-if="event.bed_no" class="muted">床位 {{ event.bed_no }}</span>
                <span class="muted">{{ event.operator || '—' }}</span>
                <span v-if="event.remark" class="ah-remark" :title="event.remark">{{ event.remark }}</span>
              </div>
            </div>
          </template>
        </el-table-column>
        <el-table-column prop="student_no" label="学号" width="180" />
        <el-table-column prop="name" label="姓名" width="140" />
        <el-table-column prop="latest_at" label="最近发生时间" width="180" />
        <el-table-column label="环节数" width="90">
          <template #default="{ row }">{{ row.events.length }}</template>
        </el-table-column>
        <el-table-column label="操作" width="100">
          <template #default="{ row }"><el-button link type="primary" size="small" @click="toggleHistoryRow(row)">{{ row.expanded ? '收起' : '展开时间线' }}</el-button></template>
        </el-table-column>
      </el-table>
      <div class="th-pager">
        <el-pagination layout="total, prev, pager, next" :total="accommodationHistory.total" :page-size="accommodationHistory.q.pageSize" :current-page="accommodationHistory.q.page" @current-change="loadAccommodationHistory" />
      </div>
    </el-dialog>

    <!-- 批量退宿弹窗：选文件 → 匹配预览 → 确认导入 -->
    <el-dialog v-model="batchCheckout.visible" title="批量退宿" width="760px" :close-on-click-modal="false" destroy-on-close>
      <div class="bc-body">
        <p class="acm-import-tip">上传只填「学号」一列的 Excel，系统按学号匹配在住学生并生成「预退宿」待办理申请单（与点击退宿同一流程）。请先在下方核对匹配结果，点击「确定导入」后才真正创建申请单。</p>
        <div class="bc-toolbar">
          <el-button link type="primary" @click="onDownloadBatchCheckoutTemplate">下载批量退宿模板</el-button>
          <el-upload :auto-upload="false" :limit="1" accept=".xlsx,.xls" :on-change="onBatchCheckoutFileChange">
            <el-button type="primary" plain>选择 Excel 文件</el-button>
            <template #tip><div class="acm-upload-tip">支持 .xlsx / .xls，选文件后自动匹配</div></template>
          </el-upload>
        </div>

        <div v-if="batchCheckout.matching" v-loading="batchCheckout.matching" class="bc-loading">正在匹配在住学生…</div>
        <template v-if="batchCheckout.preview">
          <el-alert :title="`匹配结果：可导入 ${batchCheckout.preview.matched} 条，跳过 ${batchCheckout.preview.skipped} 条`" :type="batchCheckout.preview.matched ? 'success' : 'warning'" :closable="false" show-icon class="bc-alert" />
          <el-table :data="batchCheckout.preview.rows" size="small" border max-height="320">
            <el-table-column prop="line" label="行号" width="65" />
            <el-table-column prop="student_no" label="学号" width="150" />
            <el-table-column label="匹配状态" width="100">
              <template #default="{ row }">
                <el-tag :type="row.status === 'matched' ? 'success' : 'danger'" size="small">{{ row.status === 'matched' ? '可导入' : '跳过' }}</el-tag>
              </template>
            </el-table-column>
            <el-table-column prop="name" label="姓名" min-width="120" />
            <el-table-column prop="room_no" label="房间" width="90" />
            <el-table-column prop="reason" label="说明" min-width="180" show-overflow-tooltip />
          </el-table>
        </template>
        <div v-if="batchCheckout.result" class="acm-import-result">
          <el-alert :title="batchCheckout.result.message || '导入完成'" :type="batchCheckout.result.errors?.length ? 'warning' : 'success'" :closable="false" show-icon />
        </div>
      </div>
      <template #footer>
        <el-button @click="batchCheckout.visible = false">取 消</el-button>
        <el-button type="primary" :loading="batchCheckout.saving" :disabled="!canBatchImport" @click="onBatchCheckoutConfirm">确 定 导 入</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref, onActivated} from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { roomApi } from '../api/room';
import { accommodationApi } from '../api/accommodation';
import { accommodationRequestApi } from '../api/accommodationRequest';
import { accommodationFlowApi } from '../api/accommodationFlow';
import QtIcon from '../components/QtIcon.vue';
import AccommodationDialogs from '../components/AccommodationDialogs.vue';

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
    floor: [{ required: true, message: '请填写楼层', trigger: 'change' }],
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

// ---------- 人员操作：预安排入住 / 预调宿 / 预退宿（只建申请单，真办理在住宿办理页） ----------
const accDialogs = ref();
function openArrangeCheckin(room = null, bedNo = null) { accDialogs.value.openPreCheckin({ room, bedNo }); }
function openPersonShow(student) { accDialogs.value.openDetail(student); }
function openPersonEdit(student) { accDialogs.value.openEdit(student, { compact: true }); }
function openPersonTransfer(student, room) { accDialogs.value.openPreTransfer(student, room); }
function openPersonCheckout(student, room) { accDialogs.value.openPreCheckout(student, room); }
function onAccSaved() { refreshBeds(); }

/** 删人：软删该住宿记录，释放床位 */
async function onPersonDelete(student) {
    await ElMessageBox.confirm(
        `确定将「${student.name}」从此房间移除吗？床位将立即释放。`,
        '删除住宿记录', { type: 'warning' }
    );
    const res = await accommodationApi.destroy(student.id);
    if (res?.code !== 0) {
        ElMessage.error(res?.message || '删除失败');
        return;
    }
    ElMessage.success('已移除');
    refreshBeds();
}

function refreshBeds() {
    if (bedsDialog.visible && bedsInfo.room_id) {
        const r = bedsInfo.room;
        openBeds(r);
    }
    loadGrid();
}

// ---------- 导入 / 导出 ----------
const importDialog = reactive({ visible: false, title: '', saving: false, kind: 'room' });
const importFile = ref(null);
const importResult = ref(null);

function onImportCommand(cmd) {
    // 模板下载：tpl-room / tpl-person 直接触发下载，不打开导入弹窗
    if (cmd === 'tpl-room' || cmd === 'tpl-person') {
        downloadTemplate(cmd === 'tpl-room' ? 'room' : 'person');
        return;
    }
    importDialog.kind = cmd;
    importDialog.title = cmd === 'room' ? '导入房源（excel）' : '导入住宿人（预安排入住 · excel）';
    importFile.value = null;
    importResult.value = null;
    importDialog.visible = true;
}
function onImportFileChange(file) { importFile.value = file.raw; }

/** 下载导入模板：kind=room|person；导入弹窗内按钮与导入下拉共用 */
async function downloadTemplate(kind) {
    try {
        const res = kind === 'room' ? await roomApi.template() : await accommodationRequestApi.template();
        const blob = res instanceof Blob ? res : new Blob([res]);
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = kind === 'room' ? '房源导入模板.xlsx' : '预安排入住导入模板.xlsx';
        document.body.appendChild(link); link.click(); document.body.removeChild(link);
        URL.revokeObjectURL(url);
    } catch { ElMessage.error('模板下载失败'); }
}
function onDownloadTemplate() { downloadTemplate(importDialog.kind); }

async function onImportSubmit() {
    if (!importFile.value) return;
    importDialog.saving = true;
    try {
        const fd = new FormData();
        fd.append('file', importFile.value);
        const res = importDialog.kind === 'room' ? await roomApi.import(fd) : await accommodationRequestApi.import(fd);
        importResult.value = res.data || res;
        ElMessage.success(res.message || '导入完成');
        loadGrid();
    } catch (e) {
        importResult.value = e?.data ? { ...e.data } : null;
        ElMessage.error(e?.message || '导入失败');
    } finally {
        importDialog.saving = false;
    }
}

// ---------- 批量退宿（独立入口：选文件 → 匹配预览 → 确认导入） ----------
const batchCheckout = reactive({
    visible: false, matching: false, saving: false,
    file: null, preview: null, result: null,
});
const canBatchImport = computed(() => !!batchCheckout.file && !!batchCheckout.preview && batchCheckout.preview.matched > 0);
function openBatchCheckout() {
    batchCheckout.file = null;
    batchCheckout.preview = null;
    batchCheckout.result = null;
    batchCheckout.visible = true;
}
async function onDownloadBatchCheckoutTemplate() {
    try {
        const res = await accommodationRequestApi.checkoutTemplate();
        const blob = res instanceof Blob ? res : new Blob([res]);
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = '批量退宿导入模板.xlsx';
        document.body.appendChild(link); link.click(); document.body.removeChild(link);
        URL.revokeObjectURL(url);
    } catch { ElMessage.error('模板下载失败'); }
}
async function onBatchCheckoutFileChange(file) {
    batchCheckout.file = file.raw;
    batchCheckout.preview = null;
    batchCheckout.result = null;
    const fd = new FormData();
    fd.append('file', batchCheckout.file);
    batchCheckout.matching = true;
    try {
        const res = await accommodationRequestApi.previewCheckout(fd);
        batchCheckout.preview = res.data || null;
    } catch (e) {
        ElMessage.error(e?.message || '匹配失败，请检查文件格式');
    } finally {
        batchCheckout.matching = false;
    }
}
async function onBatchCheckoutConfirm() {
    if (!batchCheckout.file || !canBatchImport.value) return;
    batchCheckout.saving = true;
    try {
        const fd = new FormData();
        fd.append('file', batchCheckout.file);
        const res = await accommodationRequestApi.importCheckout(fd);
        batchCheckout.result = res.data || res;
        ElMessage.success(res.message || '导入完成');
        loadGrid();
    } catch (e) {
        ElMessage.error(e?.message || '导入失败');
    } finally {
        batchCheckout.saving = false;
    }
}

// ---------- 住宿历史 ----------
const accommodationHistory = reactive({
    visible: false, loading: false, rows: [], total: 0,
    q: { keyword: '', action: '', stage: '', page: 1, pageSize: 10 },
});
const historyTableRef = ref();
function openAccommodationHistory() {
    accommodationHistory.visible = true;
    loadAccommodationHistory(1);
}
async function loadAccommodationHistory(page = 1) {
    accommodationHistory.q.page = page;
    accommodationHistory.loading = true;
    try {
        const params = { ...accommodationHistory.q };
        if (!params.action) delete params.action;
        if (!params.stage) delete params.stage;
        const res = await accommodationFlowApi.index(params);
        const data = res.data || {};
        accommodationHistory.rows = (data.list || []).map((row) => ({ ...row, expanded: false }));
        accommodationHistory.total = data.total || 0;
    } catch { ElMessage.error('加载住宿历史失败'); } finally { accommodationHistory.loading = false; }
}
function toggleHistoryRow(row) {
    historyTableRef.value?.toggleRowExpansion(row, !row.expanded);
    row.expanded = !row.expanded;
}
async function onAccommodationHistoryExport() {
    try {
        const params = { ...accommodationHistory.q };
        delete params.page; delete params.pageSize;
        if (!params.action) delete params.action;
        if (!params.stage) delete params.stage;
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

async function onRoomExportCommand(cmd) {
    try {
        // 导出住宿人=真实住宿数据；申请单导出在「住宿办理」页
        const res = cmd === 'room' ? await roomApi.export({}) : await accommodationApi.export({});
        const blob = res instanceof Blob ? res : new Blob([res]);
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = cmd === 'room' ? '房源信息导出.xlsx' : '住宿信息导出.xlsx';
        document.body.appendChild(link); link.click(); document.body.removeChild(link);
        URL.revokeObjectURL(url);
        ElMessage.success('导出成功');
    } catch { ElMessage.error('导出失败，请重试'); }
}

onMounted(async () => {
    const opt = await roomApi.options();
    genders.value = opt.data.genders || ['男', '女'];
    dormTypes.value = opt.data.dorm_types || [];
    floors.value = opt.data.floors || [];
    loadGrid();
});

// keep-alive 缓存页再次激活时静默刷新数据（首次挂载由 onMounted 加载，跳过避免重复请求）
let _qtActivated = false;
onActivated(() => {
    if (!_qtActivated) { _qtActivated = true; return; }
    loadGrid();
});
</script>

<style scoped>
/* ===== 网格视图 ===== */
.rg-stats{display:grid;grid-template-columns:repeat(6,1fr);gap:12px;margin-bottom:16px}
.rg-stat{background:#fff;border:1px solid var(--line,#ebeef5);border-radius:10px;padding:14px 16px}
.rg-stat-n{font-size:24px;font-weight:700;line-height:1.1}
.rg-stat-l{font-size:12px;color:var(--text-muted);margin-top:6px}
.rg-stat.s-full .rg-stat-n{color:#e6a23c}.rg-stat.s-partial .rg-stat-n{color:#67c23a}
.rg-stat.s-empty .rg-stat-n{color:#909399}.rg-stat.s-rate .rg-stat-n{color:var(--primary,#409eff)}
.rg-legend{display:flex;gap:14px;align-items:center;margin-left:auto;flex-wrap:wrap}
.rg-legend>span{display:flex;align-items:center;gap:5px;font-size:12px;color:var(--text-muted)}
.rg-dot{width:11px;height:11px;border-radius:3px;display:inline-block}
.rg-dot.s-partial{background:#67c23a}.rg-dot.s-full{background:#e6a23c}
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
.rg-room.rg-full{background:#fdf6ec;border-color:#f5dab1}.rg-room.rg-full .rg-room-no,.rg-room.rg-full .rg-room-occ{color:#e6a23c}.rg-room.rg-full .rg-bar i{background:#e6a23c}
.rg-room.rg-partial{background:#f0f9eb;border-color:#c2e7b0}.rg-room.rg-partial .rg-room-no,.rg-room.rg-partial .rg-room-occ{color:#67c23a}.rg-room.rg-partial .rg-bar i{background:#67c23a}
.rg-room.rg-empty .rg-room-no{color:var(--text-primary,#303133)}.rg-room.rg-empty .rg-room-occ{color:#909399}
.rg-room-ops{display:flex;gap:2px;margin-top:6px;margin-right:-6px;justify-content:flex-end}
.rg-room-ops .el-button{padding:2px 5px;height:auto}

/* ===== 床位窗 ===== */
.rg-beds-title{display:flex;align-items:center;gap:10px;font-size:17px;font-weight:700}
.rg-beds-ops{margin-left:auto;display:flex;gap:8px}
.rg-beds-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:10px}
.rg-bed{border:1px solid var(--line,#ebeef5);border-radius:8px;padding:11px 12px;font-size:12px;line-height:1.7}
.rg-bed.used{background:#f0f9eb;border-color:#c2e7b0}
.rg-bed.pending{background:#fdf6ec;border-color:#f5d8a8}
.rg-bed.free{background:#fafafa;border:1px dashed #e4e4e4;display:flex;flex-direction:column;align-items:center;justify-content:center;min-height:76px;cursor:pointer;transition:.15s}
.rg-bed.free:hover{background:#f0f9eb;border-color:#67c23a}
.rg-bed-no{font-weight:700;font-size:12px;color:var(--text-muted)}
.rg-bed-name{font-weight:700;font-size:15px;color:#303133}
.rg-bed-sex{font-size:11px;font-weight:400;color:#67c23a;margin-left:4px}
.rg-bed-line{font-size:11px;color:var(--text-muted)}
.rg-bed-free{font-size:12px;color:var(--text-muted)}
.rg-bed-add-tip{font-size:11px;color:var(--primary,#409eff);margin-top:4px}
.rg-bed-ops{display:flex;flex-wrap:wrap;gap:8px;margin-top:8px;padding-top:7px;border-top:1px dashed var(--line,#ebeef5)}
.rg-bed-ops a{font-size:11px;color:var(--primary,#409eff);cursor:pointer}
.rg-bed-ops a:hover{text-decoration:underline}
.rg-bed-ops a.danger{color:#f56c6c}
/* 人员详情 / 导入 */
.acm-desc :deep(.el-descriptions__label){width:140px;font-weight:500}
.acm-import{padding:4px 0}
.acm-import-tip{font-size:13px;color:var(--text-muted);margin:0 0 8px}
.acm-upload-tip{font-size:12px;color:var(--text-muted);margin-top:6px}
.acm-import-result{margin-top:16px}
.acm-import-errors{margin-top:8px;max-height:160px;overflow:auto;font-size:12px;color:var(--text-muted);line-height:1.8}
/* 批量退宿弹窗 */
.bc-toolbar{display:flex;gap:12px;align-items:center;margin-bottom:10px}
.bc-loading{min-height:80px;color:var(--text-muted);font-size:13px}
.bc-alert{margin-bottom:10px}
/* 住宿历史弹窗 */
.th-filter{display:flex;gap:8px;align-items:center;margin-bottom:12px;flex-wrap:wrap}
.th-pager{display:flex;justify-content:flex-end;margin-top:12px}
.ah-timeline{padding:4px 18px 8px 46px;background:var(--fill-light,#fafafa)}
.ah-event{display:flex;align-items:center;gap:10px;min-height:34px;padding:5px 0;border-bottom:1px dashed var(--line,#ebeef5);font-size:12px}
.ah-event:last-child{border-bottom:0}
.ah-time{width:150px;color:var(--text-muted);flex-shrink:0}
.ah-route{min-width:150px;font-weight:500}
.ah-route i{font-style:normal;color:var(--text-muted);margin:0 4px}
.ah-remark{max-width:240px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;color:var(--text-muted)}
/* 房源信息表 */
.rg-room-info{margin-top:18px}
.rg-sec-t{font-size:14px;font-weight:700;padding-left:9px;border-left:3px solid var(--primary,#409eff);line-height:1.2;margin-bottom:12px}
.rg-field-tbl :deep(.el-descriptions__label){width:150px;background:#f7f8fa;color:var(--text-muted);font-weight:500}
.rg-field-tbl :deep(.el-descriptions__content){color:var(--text-primary,#303133)}
@media(max-width:1000px){.rg-stats{grid-template-columns:repeat(3,1fr)}.rg-legend{margin-left:0}}
</style>
