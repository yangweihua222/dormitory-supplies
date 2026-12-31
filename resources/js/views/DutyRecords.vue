<template>
  <div class="qt-page">
    <div class="qt-filter-bar">
      <div v-if="mode === 'visitor'" class="qt-filter">
        <span class="qt-filter-label">日期</span>
        <el-date-picker v-model="query.date" type="date" value-format="YYYY-MM-DD" placeholder="选择日期" clearable style="width:170px" />
      </div>
      <div v-if="mode === 'visitor'" class="qt-filter">
        <span class="qt-filter-label">来访客姓名</span>
        <el-input v-model.trim="query.visitor_name" placeholder="输入姓名" clearable style="width:170px" @keyup.enter="search" />
      </div>
      <div v-if="mode === 'work'" class="qt-filter">
        <span class="qt-filter-label">类型</span>
        <el-select v-model="query.type" placeholder="全部" clearable style="width:170px">
          <el-option v-for="t in types" :key="t.value" :label="t.label" :value="t.value" />
        </el-select>
      </div>
      <div v-if="mode === 'work' && canReview" class="qt-filter">
        <span class="qt-filter-label">已阅状态</span>
        <el-select v-model="query.read_status" placeholder="全部" clearable style="width:130px">
          <el-option label="已阅" value="read" />
          <el-option label="未阅" value="unread" />
        </el-select>
      </div>
      <el-button type="primary" @click="search"><QtIcon name="search" :size="13" />&nbsp;查询</el-button>
      <el-button @click="onExport"><QtIcon name="download" :size="13" />&nbsp;导出 Excel</el-button>
      <el-button type="primary" style="margin-left:auto" @click="openCreate"><QtIcon name="plus" :size="13" />&nbsp;新增</el-button>
    </div>

    <div class="qt-table-wrap">
      <el-table :data="rows" v-loading="loading" style="width:100%">
        <el-table-column type="index" label="序号" width="70" :index="(i) => (query.page - 1) * query.pageSize + i + 1" />
        <template v-if="mode === 'visitor'">
          <el-table-column prop="visit_date" label="日期" width="120" />
          <el-table-column prop="visit_time" label="时间" width="90" />
          <el-table-column prop="visitor_name" label="来访客姓名" min-width="120" />
          <el-table-column label="身份证照片" width="100">
            <template #default="{ row }">
              <el-image v-if="row.id_card_photo" :src="visitorPhotoUrl(row.id_card_photo)" :preview-src-list="[visitorPhotoUrl(row.id_card_photo)]" fit="cover" class="record-thumb" preview-teleported hide-on-click-modal />
              <span v-else>—</span>
            </template>
          </el-table-column>
          <el-table-column prop="id_number" label="证件号码" min-width="170" />
          <el-table-column prop="phone" label="联系电话" min-width="140" />
          <el-table-column prop="purpose" label="来访事由" min-width="200" show-overflow-tooltip />
          <el-table-column prop="leave_time" label="离开时间" width="110" />
          <el-table-column label="状态" width="95"><template #default="{ row }"><el-tag :type="row.status === 'completed' ? 'success' : 'warning'" disable-transitions>{{ row.status === 'completed' ? '已完成' : '未完成' }}</el-tag></template></el-table-column>
        </template>
        <template v-else>
          <el-table-column prop="creator_name" label="填写人" width="100" show-overflow-tooltip />
          <el-table-column prop="record_date" label="日期" width="120" />
          <el-table-column label="类型" width="120"><template #default="{ row }"><el-tag disable-transitions>{{ row.type_label }}</el-tag></template></el-table-column>
          <el-table-column prop="description" label="事件描述" min-width="240" show-overflow-tooltip />
          <el-table-column label="图片" width="190">
            <template #default="{ row }">
              <el-image v-for="(url, i) in row.images || []" :key="url" :src="url" :preview-src-list="row.images" :initial-index="i" fit="cover" class="record-thumb" preview-teleported hide-on-click-modal />
              <span v-if="!row.images?.length">—</span>
            </template>
          </el-table-column>
          <el-table-column label="是否上报" width="100"><template #default="{ row }"><el-tag :type="row.is_reported ? 'warning' : 'info'" disable-transitions>{{ row.is_reported_label }}</el-tag></template></el-table-column>
          <el-table-column v-if="canReview" label="已阅" width="110">
            <template #default="{ row }">
              <el-tooltip v-if="row.is_read" :content="`阅毕人：${row.read_by_name || '—'}　阅毕时间：${row.read_at || '—'}`" placement="top">
                <el-tag type="success" disable-transitions>已阅</el-tag>
              </el-tooltip>
              <el-tag v-else type="info" disable-transitions>未阅</el-tag>
            </template>
          </el-table-column>
        </template>
        <el-table-column label="操作" :width="mode === 'work' ? (canReview ? 200 : 90) : 150" fixed="right">
          <template #default="{ row }">
            <a class="qt-link" @click="openEdit(row)"><QtIcon name="edit" :size="13" /> 编辑</a>
            <a v-if="mode === 'work' && canReview && !row.is_read" class="qt-link mark-read" @click="onMarkRead(row)">已阅</a>
            <a v-if="mode !== 'work' || canReview" class="qt-link danger" @click="onDelete(row)"><QtIcon name="trash" :size="13" /> 删除</a>
          </template>
        </el-table-column>
        <template #empty><el-empty :description="`暂无${title}记录`" /></template>
      </el-table>
      <div style="display:flex;justify-content:flex-end;margin-top:14px">
        <el-pagination background layout="total, sizes, prev, pager, next" :page-sizes="[10,15,20,30]" :total="total" :page-size="query.pageSize" :current-page="query.page"
          @size-change="(size) => { query.pageSize = size; query.page = 1; load(1); }" @current-change="(p) => load(p)" />
      </div>
    </div>

    <el-dialog v-model="dialog.visible" :title="`${dialog.isEdit ? '编辑' : '新增'}${title}`" width="720px" :close-on-click-modal="false" destroy-on-close>
      <el-form ref="formRef" :model="form" :rules="rules" label-width="110px">
        <div class="form-grid-2">
          <el-form-item v-if="mode === 'visitor'" label="日期" prop="visit_date">
            <el-date-picker v-model="form.visit_date" type="date" value-format="YYYY-MM-DD" placeholder="选择日期" style="width:100%" />
          </el-form-item>
          <el-form-item v-else label="日期" prop="record_date">
            <el-date-picker v-model="form.record_date" type="date" value-format="YYYY-MM-DD" placeholder="选择日期" style="width:100%" />
          </el-form-item>
          <template v-if="mode === 'visitor'">
            <el-form-item label="时间" prop="visit_time"><el-time-picker v-model="form.visit_time" format="HH:mm" value-format="HH:mm" placeholder="选择时间" style="width:100%" /></el-form-item>
            <el-form-item label="身份证照片（选填）" style="grid-column: 1 / -1">
              <div class="idcard-upload">
                <el-image v-if="idCardPreview" :src="idCardPreview" :preview-src-list="[idCardPreview]" fit="contain" class="idcard-thumb" preview-teleported hide-on-click-modal />
                <el-upload ref="ocrUploadRef" :auto-upload="false" :show-file-list="false" accept=".jpg,.jpeg,.png,image/jpeg,image/png" :on-change="onIdCardChange" :disabled="ocrLoading">
                  <div v-if="!idCardPreview" class="idcard-box">
                    <svg width="132" height="50" viewBox="0 0 132 50" aria-hidden="true">
                      <rect x="0.5" y="0.5" width="63" height="49" rx="5" fill="#F1EFE8" stroke="#B4B2A9" />
                      <rect x="7" y="9" width="18" height="26" rx="2" fill="#D3D1C7" />
                      <rect x="30" y="11" width="24" height="4" rx="2" fill="#B4B2A9" />
                      <rect x="30" y="21" width="28" height="3" rx="1.5" fill="#D3D1C7" />
                      <rect x="30" y="28" width="26" height="3" rx="1.5" fill="#D3D1C7" />
                      <rect x="30" y="35" width="20" height="3" rx="1.5" fill="#D3D1C7" />
                      <rect x="68.5" y="0.5" width="63" height="49" rx="5" fill="#F1EFE8" stroke="#B4B2A9" />
                      <circle cx="100" cy="18" r="8" fill="#D3D1C7" />
                      <rect x="75" y="34" width="48" height="3" rx="1.5" fill="#B4B2A9" />
                      <rect x="80" y="40" width="38" height="3" rx="1.5" fill="#D3D1C7" />
                    </svg>
                    <div class="idcard-tip">
                      <div>{{ ocrLoading ? '识别中…' : '点击上传身份证照片' }}</div>
                      <div class="idcard-subtip">JPG / PNG · 5MB 内</div>
                    </div>
                  </div>
                  <el-button v-else type="primary" plain :loading="ocrLoading">重新上传</el-button>
                </el-upload>
                <div class="muted" style="font-size:12px">选填；上传后自动识别并填入姓名和证件号码，请核对</div>
              </div>
            </el-form-item>
            <el-form-item label="来访客姓名" prop="visitor_name"><el-input v-model.trim="form.visitor_name" placeholder="请输入姓名" maxlength="50" /></el-form-item>
            <el-form-item label="证件号码" prop="id_number"><el-input v-model.trim="form.id_number" placeholder="请输入证件号码" maxlength="30" /></el-form-item>
            <el-form-item label="联系电话"><el-input v-model.trim="form.phone" placeholder="请输入联系电话" maxlength="30" /></el-form-item>
            <el-form-item label="离开时间"><el-time-picker v-model="form.leave_time" format="HH:mm" value-format="HH:mm" placeholder="手动填写（未完成超时后自动置 22:00）" style="width:100%" /></el-form-item>
            <el-form-item v-if="dialog.isEdit" label="状态">
              <el-radio-group v-model="form.status">
                <el-radio value="pending">未完成</el-radio>
                <el-radio value="completed">已完成</el-radio>
              </el-radio-group>
            </el-form-item>
          </template>
          <template v-else>
            <el-form-item label="类型" prop="type">
              <el-select v-model="form.type" placeholder="请选择类型" style="width:100%"><el-option v-for="t in types" :key="t.value" :label="t.label" :value="t.value" /></el-select>
            </el-form-item>
            <el-form-item label="是否上报" prop="is_reported"><el-radio-group v-model="form.is_reported"><el-radio :value="true">是</el-radio><el-radio :value="false">否</el-radio></el-radio-group></el-form-item>
          </template>
        </div>
        <el-form-item v-if="mode === 'visitor'" label="来访事由" prop="purpose">
          <el-input v-model.trim="form.purpose" type="textarea" :rows="3" maxlength="500" placeholder="请输入来访事由" />
        </el-form-item>
        <el-form-item v-else label="事件描述" prop="description">
          <el-input v-model.trim="form.description" type="textarea" :rows="3" maxlength="1000" placeholder="请输入事件描述" />
        </el-form-item>
        <el-form-item v-if="mode === 'work'" label="图片">
          <el-upload list-type="picture-card" :file-list="imageList" accept="image/jpeg,image/png" :limit="9" :http-request="doUpload" :on-remove="onRemove" :before-upload="beforeUpload">
            <QtIcon name="plus" :size="18" />
          </el-upload>
          <div class="muted" style="font-size:12px">支持 jpg / png，单张不超过 5MB，最多 9 张</div>
        </el-form-item>
      </el-form>
      <template #footer><el-button @click="dialog.visible = false">取 消</el-button><el-button type="primary" :loading="dialog.saving" @click="onSave">保 存</el-button></template>
    </el-dialog>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref, watch, onActivated} from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import QtIcon from '../components/QtIcon.vue';
import { useAuthStore } from '../stores/auth';
import { visitorRecordApi } from '../api/visitorRecord';
import { workRecordApi } from '../api/workRecord';

const props = defineProps({ mode: { type: String, required: true } });
const title = computed(() => props.mode === 'visitor' ? '人员来访' : '工作日志');
// 与后端 User::canSeeFullHistory() 一致：管理员、主管可看全部人员并标记已阅；工作人员仅看本人当日、不可删除
const auth = useAuthStore();
const canReview = computed(() => ['admin', 'supervisor'].includes(auth.user?.identity));
// /visitor 与 /work-record 共用本组件，路由切换会复用实例，api 必须随 mode 响应式变化
const api = computed(() => props.mode === 'visitor' ? visitorRecordApi : workRecordApi);
const rows = ref([]), total = ref(0), loading = ref(false), types = ref([]);
const query = reactive({ date: '', visitor_name: '', type: '', read_status: '', page: 1, pageSize: 10 });
const nowDateStr = () => {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};
const nowTimeStr = () => {
  const d = new Date();
  return `${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`;
};
const emptyForm = () => props.mode === 'visitor'
  ? { visit_date: nowDateStr(), visit_time: nowTimeStr(), visitor_name: '', id_card_photo: '', id_number: '', phone: '', purpose: '', leave_time: '', status: 'pending' }
  : { record_date: nowDateStr(), type: '', description: '', is_reported: false, images: [] };
const form = reactive(emptyForm());
const dialog = reactive({ visible: false, isEdit: false, saving: false, editId: null });
const formRef = ref(), imageList = ref([]), ocrUploadRef = ref(), ocrLoading = ref(false);
const idCardPreview = ref('');
const visitorPhotoUrl = (name) => visitorRecordApi.imageUrl(name);
const rules = computed(() => props.mode === 'visitor' ? {
  visit_date: [{ required: true, message: '请选择日期', trigger: 'change' }],
  visit_time: [{ required: true, message: '请选择时间', trigger: 'change' }],
  visitor_name: [{ required: true, message: '请输入来访客姓名', trigger: 'blur' }],
  id_number: [{ required: true, message: '请输入证件号码', trigger: 'blur' }],
} : {
  record_date: [{ required: true, message: '请选择日期', trigger: 'change' }],
  type: [{ required: true, message: '请选择类型', trigger: 'change' }],
  description: [{ required: true, message: '请输入事件描述', trigger: 'blur' }],
});

async function load(page = 1) {
  query.page = page; loading.value = true;
  try {
    const params = { page, pageSize: query.pageSize };
    if (props.mode === 'visitor') { params.date = query.date || undefined; params.visitor_name = query.visitor_name || undefined; }
    else { params.type = query.type || undefined; params.read_status = canReview.value ? (query.read_status || undefined) : undefined; }
    const res = await api.value.list(params); rows.value = res.data.list || []; total.value = res.data.total || 0;
  } finally { loading.value = false; }
}
function search() { load(1); }
async function onExport() {
  try {
    const params = props.mode === 'visitor' ? { date: query.date || undefined, visitor_name: query.visitor_name || undefined } : { type: query.type || undefined, read_status: canReview.value ? (query.read_status || undefined) : undefined };
    const res = await api.value.export(params);
    const url = URL.createObjectURL(new Blob([res], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }));
    const link = document.createElement('a'); link.href = url; link.download = `${title.value}导出_${new Date().toISOString().slice(0, 10)}.xlsx`;
    document.body.appendChild(link); link.click(); link.remove(); URL.revokeObjectURL(url); ElMessage.success('导出成功');
  } catch { ElMessage.error('导出失败，请重试'); }
}
function openCreate() { Object.assign(form, emptyForm()); imageList.value = []; idCardPreview.value = ''; dialog.editId = null; dialog.isEdit = false; dialog.visible = true; }
function openEdit(row) {
  Object.assign(form, props.mode === 'visitor' ? {
    visit_date: row.visit_date, visit_time: row.visit_time, visitor_name: row.visitor_name, id_card_photo: row.id_card_photo || '', id_number: row.id_number, phone: row.phone, purpose: row.purpose, leave_time: row.leave_time, status: row.status,
  } : { record_date: row.record_date, type: row.type, description: row.description, is_reported: row.is_reported, images: [...(row.images || [])] });
  imageList.value = (row.images || []).map((url) => ({ name: url.split('name=')[1], url }));
  idCardPreview.value = props.mode === 'visitor' && row.id_card_photo ? visitorPhotoUrl(row.id_card_photo) : '';
  dialog.editId = row.id; dialog.isEdit = true; dialog.visible = true;
}
async function onIdCardChange(uploadFile) {
  const file = uploadFile?.raw;
  ocrUploadRef.value?.clearFiles();
  if (!file || ocrLoading.value) return;
  if (!['image/jpeg', 'image/png'].includes(file.type)) return ElMessage.error('仅支持 jpg / png');
  if (file.size > 5 * 1024 * 1024) return ElMessage.error('图片不能超过 5MB');
  ocrLoading.value = true;
  try {
    const res = await visitorRecordApi.upload(file);
    if (res.code !== 0) return ElMessage.warning(res.message || '上传失败，请重试');
    form.id_card_photo = res.data.name;
    idCardPreview.value = visitorPhotoUrl(res.data.name);
    if (res.data.visitor_name) form.visitor_name = res.data.visitor_name;
    if (res.data.id_number) form.id_number = res.data.id_number;
    if (!res.data.visitor_name && !res.data.id_number) ElMessage.warning('照片已上传，未识别到姓名和证件号码，请手动填写');
    else ElMessage.success('识别完成，请核对姓名和证件号码');
  } catch {
    ElMessage.error('上传失败，请稍后重试');
  } finally {
    ocrLoading.value = false;
  }
}
async function onSave() {
  await formRef.value.validate();
  dialog.saving = true;
  try {
    const payload = props.mode === 'visitor' ? { ...form } : { ...form, images: imageList.value.map((f) => f.name) };
    if (dialog.isEdit) await api.value.update(dialog.editId, payload); else await api.value.create(payload);
    ElMessage.success('保存成功'); dialog.visible = false; await load(query.page);
  } finally { dialog.saving = false; }
}
async function onMarkRead(row) {
  await api.value.markRead(row.id);
  ElMessage.success('已标记已阅');
  await load(query.page);
}
async function onDelete(row) {
  try { await ElMessageBox.confirm(`确定删除这条${title.value}记录吗？`, '提示', { type: 'warning' }); } catch { return; }
  await api.value.remove(row.id); ElMessage.success('删除成功');
  if (rows.value.length === 1 && query.page > 1) await load(query.page - 1); else await load(query.page);
}
function beforeUpload(file) { if (!['image/jpeg', 'image/png'].includes(file.type)) { ElMessage.error('仅支持 jpg / png'); return false; } if (file.size > 5 * 1024 * 1024) { ElMessage.error('图片不能超过 5MB'); return false; } return true; }
async function doUpload(file) { const res = await workRecordApi.upload(file.file); imageList.value.push({ name: res.data.name, url: res.data.url }); }
function onRemove(file) { imageList.value = imageList.value.filter((f) => f.name !== file.name); }
async function init() {
  // 复用实例切换 mode 时，清掉上一个模块的筛选条件，避免串查
  Object.assign(query, { date: '', visitor_name: '', type: '', read_status: '', page: 1, pageSize: 10 });
  rows.value = []; total.value = 0;
  dialog.visible = false;
  if (props.mode === 'work') { const res = await workRecordApi.options(); types.value = res.data.types || []; }
  await load(1);
}
onMounted(init);
// 关键：组件被复用（/visitor ↔ /work-record）时 mode 改变，必须重新取数
watch(() => props.mode, init);

// keep-alive 缓存页再次激活时静默刷新数据（首次挂载由 onMounted 加载，跳过避免重复请求）
let _qtActivated = false;
onActivated(() => {
    if (!_qtActivated) { _qtActivated = true; return; }
    init();
});
</script>

<style scoped>
.record-thumb { width: 52px; height: 52px; margin-right: 6px; border-radius: 4px; }
.mark-read { color: #67c23a; margin-right: 10px; }
.idcard-upload { display: flex; align-items: center; gap: 14px; flex-wrap: wrap; }
.idcard-thumb { width: 160px; height: 102px; border-radius: 6px; border: 1px solid #e4e7ed; background: #fafafa; }
.idcard-box { display: flex; align-items: center; gap: 12px; width: 300px; height: 102px; padding: 0 16px; box-sizing: border-box; border: 1px dashed #c0c4cc; border-radius: 8px; background: #fafafa; cursor: pointer; transition: border-color .2s, background .2s; }
.idcard-box:hover { border-color: #409eff; background: #f5f9ff; }
.idcard-tip { font-size: 13px; color: #606266; line-height: 1.5; }
.idcard-subtip { font-size: 12px; color: #909399; margin-top: 4px; }
</style>
