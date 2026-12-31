<template>
  <div class="qt-page">
    <el-tabs v-model="activeTab" class="card-tabs">
      <el-tab-pane label="借用" name="borrow" />
      <el-tab-pane label="代售" name="resell" />
    </el-tabs>

    <!-- 借用 -->
    <template v-if="activeTab === 'borrow'">
      <div class="qt-filter-bar">
        <div class="qt-filter">
          <span class="qt-filter-label">借卡人</span>
          <el-input v-model.trim="query.keyword" placeholder="请输入" clearable style="width:160px" @keyup.enter="search" />
        </div>
        <div class="qt-filter">
          <span class="qt-filter-label">房间号</span>
          <el-input v-model.trim="query.room_no" placeholder="请输入" clearable style="width:160px" @keyup.enter="search" />
        </div>
        <el-button type="primary" @click="search"><QtIcon name="search" :size="13" />&nbsp;查询</el-button>
        <el-button type="primary" style="margin-left:auto;" @click="openCreate">
          <QtIcon name="plus" :size="13" />&nbsp;借用登记
        </el-button>
      </div>

      <div class="qt-table-wrap">
        <el-table :data="rows" v-loading="loading" style="width:100%">
          <el-table-column type="index" label="序号" width="70" :index="(i) => (query.page - 1) * query.pageSize + i + 1" />
          <el-table-column prop="happened_at" label="日期" min-width="120" />
          <el-table-column prop="total_card" label="房间卡" min-width="120" />
          <el-table-column prop="room_no" label="房间号" min-width="140" />
          <el-table-column prop="name" label="借卡人姓名" min-width="130" />
          <el-table-column prop="student_no" label="学号/工种" min-width="130" />
          <el-table-column prop="contact" label="联系方式" min-width="140" />
          <el-table-column label="房卡交回情况" min-width="130">
            <template #default="{ row }">
              <el-tag :type="row.is_returned ? 'success' : 'warning'" disable-transitions>{{ row.is_returned_label }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column label="应归还时间" min-width="160">
            <template #default="{ row }">
              <span v-if="row.remind_at" class="cell-remind">{{ row.remind_at }}</span>
              <span v-else class="cell-muted">—</span>
            </template>
          </el-table-column>
          <el-table-column prop="created_at" label="创建时间" min-width="150" />
          <el-table-column prop="updated_at" label="修改时间" min-width="150" />
          <el-table-column label="操作" width="130" fixed="right">
            <template #default="{ row }">
              <div class="row-actions">
                <a class="qt-link" @click="openEdit(row)"><QtIcon name="edit" :size="13" /> 编辑</a>
                <a v-if="isManager" class="qt-link danger" @click="onDelete(row)"><QtIcon name="trash" :size="13" /> 删除</a>
              </div>
            </template>
          </el-table-column>
          <template #empty><el-empty description="暂无借用记录" /></template>
        </el-table>
        <div style="display:flex;justify-content:flex-end;margin-top:14px;">
          <el-pagination background layout="total, sizes, prev, pager, next" :page-sizes="[10, 15, 20, 30]" :total="total"
            :page-size="query.pageSize" :current-page="query.page"
            @size-change="(size) => { query.pageSize = size; query.page = 1; load(1); }" @current-change="(p) => load(p)" />
        </div>
      </div>
    </template>

    <!-- 代售 -->
    <template v-else-if="activeTab === 'resell'">
      <div class="qt-filter-bar">
        <div class="qt-filter">
          <span class="qt-filter-label">房间号</span>
          <el-input v-model.trim="query.room_no" placeholder="请输入" clearable style="width:160px" @keyup.enter="search" />
        </div>
        <el-button type="primary" @click="search"><QtIcon name="search" :size="13" />&nbsp;查询</el-button>
        <el-button type="primary" style="margin-left:auto;" @click="openCreate">
          <QtIcon name="plus" :size="13" />&nbsp;代售登记
        </el-button>
      </div>

      <div class="qt-table-wrap">
        <el-table :data="rows" v-loading="loading" style="width:100%">
          <el-table-column type="index" label="序号" width="70" :index="(i) => (query.page - 1) * query.pageSize + i + 1" />
          <el-table-column prop="happened_at" label="日期" min-width="120" />
          <el-table-column prop="room_no" label="房间号" min-width="160" />
          <el-table-column prop="student_no" label="学号/工种" min-width="160" />
          <el-table-column prop="contact" label="联系方式" min-width="160" />
          <el-table-column label="支付方式" min-width="140">
            <template #default="{ row }">
              <el-tag type="primary" disable-transitions>{{ row.pay_method_label }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column prop="created_at" label="创建时间" min-width="150" />
          <el-table-column prop="updated_at" label="修改时间" min-width="150" />
          <el-table-column label="操作" width="130" fixed="right">
            <template #default="{ row }">
              <div class="row-actions">
                <a class="qt-link" @click="openEdit(row)"><QtIcon name="edit" :size="13" /> 编辑</a>
                <a v-if="isManager" class="qt-link danger" @click="onDelete(row)"><QtIcon name="trash" :size="13" /> 删除</a>
              </div>
            </template>
          </el-table-column>
          <template #empty><el-empty description="暂无代售记录" /></template>
        </el-table>
        <div style="display:flex;justify-content:flex-end;margin-top:14px;">
          <el-pagination background layout="total, sizes, prev, pager, next" :page-sizes="[10, 15, 20, 30]" :total="total"
            :page-size="query.pageSize" :current-page="query.page"
            @size-change="(size) => { query.pageSize = size; query.page = 1; load(1); }" @current-change="(p) => load(p)" />
        </div>
      </div>
    </template>

    <!-- 登记弹窗：类型由列表当前 tab 决定，弹窗内不再切换；借用/代售表单字段按 formTab 渲染 -->
    <el-dialog v-model="dialog.visible" :title="dialogTitle" width="560px"
      :close-on-click-modal="false" destroy-on-close>
      <el-form ref="formRef" class="card-record-form" :model="form" :rules="rules" label-width="120px" label-position="left">
        <el-form-item label="日期" prop="happened_at">
          <el-date-picker v-model="form.happened_at" type="date" value-format="YYYY-MM-DD"
            placeholder="请选择日期" style="width:100%" />
        </el-form-item>

        <el-form-item v-if="formTab === 'borrow'" label="房间卡" prop="total_card">
          <el-radio-group v-model="form.total_card">
            <el-radio value="是">是</el-radio>
            <el-radio value="否">否</el-radio>
          </el-radio-group>
        </el-form-item>

        <el-form-item label="学号/工种" prop="student_no">
          <el-autocomplete v-model="form.student_no" :fetch-suggestions="queryStudentNo"
            value-key="student_no" placeholder="输入学号联想在住人" @select="onStudentSelect"
            @blur="onStudentNoBlur" class="stu-autocomplete" style="width:100%">
            <template #default="{ item }">
              <div class="stu-suggest-row">
                <span class="stu-suggest-no">{{ item.student_no }}</span>
                <span class="stu-suggest-name">{{ item.name }}</span>
                <span class="stu-suggest-room">{{ item.room_no }}</span>
              </div>
            </template>
          </el-autocomplete>
        </el-form-item>

        <el-form-item label="房间号" prop="room_id">
          <el-select v-model="form.room_id" placeholder="请选择房间号" style="width:100%" filterable>
            <el-option v-for="r in rooms" :key="r.id" :label="r.room_no" :value="r.id" />
          </el-select>
        </el-form-item>

        <el-form-item v-if="formTab === 'borrow'" label="借卡人姓名" prop="name">
          <el-input v-model.trim="form.name" placeholder="请输入借卡人姓名" />
        </el-form-item>

        <el-form-item label="联系方式" prop="contact">
          <el-input v-model.trim="form.contact" placeholder="请输入手机号" />
        </el-form-item>

        <el-form-item v-if="formTab === 'resell'" label="支付方式" prop="pay_method">
          <el-radio-group v-model="form.pay_method">
            <el-radio value="alipay">支付宝</el-radio>
            <el-radio value="wechat">微信</el-radio>
          </el-radio-group>
        </el-form-item>

        <el-form-item v-if="formTab !== 'borrow'" label="数量" prop="quantity">
          <el-input-number v-model="form.quantity" :min="1" :max="99" />
        </el-form-item>

        <el-form-item v-if="formTab !== 'resell'" label="房卡交回情况" prop="is_returned">
          <div style="width:100%">
            <el-radio-group v-model="form.is_returned">
              <el-radio :value="true">已还</el-radio>
              <el-radio :value="false">未还</el-radio>
            </el-radio-group>
            <div v-if="formTab === 'borrow'" class="card-tip" :class="{ 'is-active': form.is_returned === false }">
              {{ remindTip }}
            </div>
          </div>
        </el-form-item>

      </el-form>

      <template #footer>
        <el-button @click="dialog.visible = false">取 消</el-button>
        <el-button type="primary" :loading="dialog.saving" @click="onSave">保 存</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<style scoped>
.row-actions {
  display: flex;
  align-items: center;
  flex-wrap: nowrap;
  gap: 12px;
  white-space: nowrap;
}
.card-record-form :deep(.el-form-item__label) {
  justify-content: flex-start;
  text-align: left;
}
.card-record-form :deep(.el-form-item) {
  margin-bottom: 18px;
}
/* 学号联想下拉候选行 */
.stu-suggest-row {
  display: flex;
  align-items: center;
  gap: 10px;
  font-size: 13px;
  line-height: 1.6;
}
.stu-suggest-no {
  font-weight: 600;
  min-width: 88px;
  color: var(--text-primary, #303133);
}
.stu-suggest-name {
  color: var(--text-primary, #303133);
}
.stu-suggest-room {
  margin-left: auto;
  color: var(--text-muted, #909399);
}
</style>

<script setup>
import { computed, onMounted, reactive, ref, watch, onActivated} from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { roomCardApi } from '../api/roomCard';
import { roomApi } from '../api/room';
import QtIcon from '../components/QtIcon.vue';
import { useAuthStore } from '../stores/auth';

const auth = useAuthStore();
/** 删除仅管理员/主管（工作人员不展示删除按钮，2026-12-31） */
const isManager = computed(() => ['admin', 'supervisor'].includes(auth.user?.identity));

const activeTab = ref('borrow');
/** 弹窗内 tab（原型 FORMS.card：借用/代售/退宿 在弹窗里切换） */
const formTab = ref('borrow');
const rows = ref([]);
const total = ref(0);
const loading = ref(false);
const rooms = ref([]);
const query = reactive({ keyword: '', room_no: '', page: 1, pageSize: 10 });

async function load(page = 1) {
    query.page = page;
    loading.value = true;
    try {
        const res = await roomCardApi.list({ type: activeTab.value, ...query });
        rows.value = res.data.list || [];
        total.value = res.data.total || 0;
    } finally {
        loading.value = false;
    }
}
function search() { load(1); }
watch(activeTab, () => { query.keyword = ''; query.room_no = ''; load(1); });

const formRef = ref();
const dialog = reactive({ visible: false, isEdit: false, saving: false, editId: null });
const form = reactive({
    happened_at: '', room_id: null, total_card: '', student_no: '', name: '',
    contact: '', is_returned: null, pay_method: '', quantity: 1, card_status: '',
});

/** 「房卡交回情况」下方小字：1 小时后提醒归还（提醒对象是本条数据的登记人） */
const remindTip = ref('');
function calcRemindTip() {
    const t = new Date(Date.now() + 60 * 60 * 1000);
    const hh = String(t.getHours()).padStart(2, '0');
    const mm = String(t.getMinutes()).padStart(2, '0');
    remindTip.value = `选择「未还」后，于 1 小时后（${hh}:${mm}）提醒登记人归还房卡`;
}

const dialogTitle = computed(() => (dialog.isEdit ? '编辑房卡登记' : '房卡登记'));

const rules = {
    happened_at: [{ required: true, message: '请选择日期', trigger: 'change' }],
    room_id: [{ required: true, message: '请选择房间号', trigger: 'change' }],
    student_no: [{ required: true, message: '请填写学号/工种', trigger: 'blur' }],
    total_card: [{ required: true, message: '请选择房间卡', trigger: 'change' }],
    name: [{ required: true, message: '请填写借卡人姓名', trigger: 'blur' }],
    pay_method: [{ required: true, message: '请选择支付方式', trigger: 'change' }],
    quantity: [{ required: true, message: '请填写数量', trigger: 'change' }],
    is_returned: [{ required: true, message: '请选择房卡交回情况', trigger: 'change' }],
    card_status: [{ required: true, message: '请选择卡状态', trigger: 'change' }],
};

function todayStr() {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

function resetForm() {
    Object.assign(form, {
        happened_at: todayStr(), room_id: null, total_card: '', student_no: '', name: '',
        contact: '', is_returned: null, pay_method: '', quantity: 1, card_status: '',
    });
}

/** 学号联想输入：回车/输入触发模糊查询，返回候选列表供下拉选择（带出用的字段放 item 上） */
async function queryStudentNo(queryString, cb) {
    const kw = (queryString || '').trim();
    if (!kw) { cb([]); return; }
    try {
        const res = await roomCardApi.lookupStudents(kw);
        cb(Array.isArray(res.data) ? res.data : []);
    } catch (e) {
        cb([]);
    }
}

/** 学号联想选中：带出房间号/姓名/联系方式 */
function onStudentSelect(item) {
    if (!item) return;
    if (item.room_id) form.room_id = item.room_id;
    if (item.name) form.name = item.name;
    if (item.contact) form.contact = item.contact;
}

/** 学号失焦兜底：若用户手输完整学号未点选候选，仍精确匹配带出一次（查不到不改动、不阻塞手填） */
async function onStudentNoBlur() {
    const no = (form.student_no || '').trim();
    if (!no) return;
    try {
        const res = await roomCardApi.lookupStudent(no);
        const p = res.data;
        if (!p) return;
        if (p.room_id) form.room_id = p.room_id;
        if (p.name) form.name = p.name;
        if (p.contact) form.contact = p.contact;
    } catch (e) {
        // 查询失败不打断录入，用户可手动填写
    }
}

function openCreate() {
    dialog.isEdit = false;
    dialog.editId = null;
    resetForm();
    formTab.value = activeTab.value;
    calcRemindTip();
    dialog.visible = true;
}

function openEdit(row) {
    dialog.isEdit = true;
    dialog.editId = row.id;
    // 退宿已从入口移除；历史数据若异常带入，归入借用，避免表单字段错乱
    formTab.value = (row.type === 'borrow' || row.type === 'resell') ? row.type : activeTab.value;
    Object.assign(form, {
        happened_at: row.happened_at,
        room_id: row.room_id,
        total_card: row.total_card || '',
        student_no: row.student_no || '',
        name: row.name || '',
        contact: row.contact || '',
        is_returned: row.is_returned,
        pay_method: row.pay_method || '',
        quantity: row.quantity ?? 1,
        card_status: row.card_status || '',
    });
    calcRemindTip();
    dialog.visible = true;
}

function buildPayload() {
    const tab = formTab.value;
    const p = {
        type: tab,
        happened_at: form.happened_at,
        room_id: form.room_id,
        student_no: form.student_no,
        contact: form.contact,
    };
    if (tab === 'borrow') {
        p.total_card = form.total_card;
        p.name = form.name;
        p.is_returned = form.is_returned;
    } else if (tab === 'resell') {
        p.pay_method = form.pay_method;
        p.quantity = form.quantity;
    } else {
        p.quantity = form.quantity;
        p.is_returned = form.is_returned;
        p.card_status = form.card_status;
    }
    return p;
}

async function onSave() {
    await formRef.value.validate();
    dialog.saving = true;
    try {
        if (dialog.isEdit) {
            const res = await roomCardApi.update(dialog.editId, buildPayload());
            ElMessage.success(res?.message || '已保存');
        } else {
            const res = await roomCardApi.store(buildPayload());
            ElMessage.success(res?.message || '已添加');
        }
        dialog.visible = false;
        load(query.page);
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
    await ElMessageBox.confirm('确定删除这条房卡记录吗？', '提示', { type: 'warning' });
    await roomCardApi.destroy(row.id);
    ElMessage.success('已删除');
    load(query.page);
}

onMounted(async () => {
    // 房卡面向宿舍门禁，只出宿舍房源
    const opt = await roomApi.all({ type: 'dorm' });
    rooms.value = opt.data || [];
    load();
});

// keep-alive 缓存页再次激活时静默刷新数据（首次挂载由 onMounted 加载，跳过避免重复请求）
let _qtActivated = false;
onActivated(() => {
    if (!_qtActivated) { _qtActivated = true; return; }
    load();
});
</script>

<style scoped>
.card-tabs { margin-bottom: 4px; }
.card-tip {
    margin-top: 6px;
    font-size: 12px;
    line-height: 1.6;
    color: var(--el-text-color-secondary);
}
.card-tip.is-active { color: var(--el-color-primary); }
.cell-remind { color: var(--el-color-warning); font-size: 12px; }
.cell-muted { color: var(--el-text-color-placeholder); }
</style>
