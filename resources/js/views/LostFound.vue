<template>
  <div class="qt-page">
    <!-- 搜索条 -->
    <div class="qt-filter-bar">
      <div class="qt-filter">
        <span class="qt-filter-label">类型</span>
        <el-select v-model="query.type" placeholder="全部" clearable style="width:110px">
          <el-option v-for="o in types" :key="o.value" :label="o.label" :value="o.value" />
        </el-select>
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">状态</span>
        <el-select v-model="query.status" placeholder="全部" clearable style="width:110px">
          <el-option v-for="o in statuses" :key="o.value" :label="o.label" :value="o.value" />
        </el-select>
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">类别</span>
        <el-select v-model="query.category" placeholder="全部" clearable style="width:120px">
          <el-option v-for="o in categories" :key="o.value" :label="o.label" :value="o.value" />
        </el-select>
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">日期</span>
        <el-date-picker v-model="query.date" type="date" value-format="YYYY-MM-DD" placeholder="请选择" style="width:150px" />
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">关键词</span>
        <el-input v-model.trim="query.keyword" placeholder="物品名称/特征/地点" clearable style="width:160px" @keyup.enter="search" />
      </div>
      <el-button type="primary" @click="search"><QtIcon name="search" :size="13" />&nbsp;查询</el-button>
      <el-button @click="reset"><QtIcon name="refresh" :size="13" />&nbsp;重置</el-button>
      <el-button :loading="exporting" @click="onExport"><QtIcon name="download" :size="13" />&nbsp;导出</el-button>
      <el-button type="primary" style="margin-left:auto;" @click="openCreate">
        <QtIcon name="plus" :size="13" />&nbsp;新增登记
      </el-button>
    </div>

    <!-- 列表 -->
    <div class="qt-table-wrap">
      <el-table :data="rows" v-loading="loading" style="width:100%">
        <el-table-column type="index" label="序号" width="70" :index="(i) => (query.page - 1) * query.pageSize + i + 1" />
        <el-table-column prop="item_date" label="日期" min-width="90" />
        <el-table-column label="类型" min-width="75">
          <template #default="{ row }"><el-tag :type="row.type_tag" disable-transitions>{{ row.type_label }}</el-tag></template>
        </el-table-column>
        <el-table-column prop="item_name" label="物品名称" min-width="110" />
        <el-table-column prop="category_label" label="物品类别" min-width="90" />
        <el-table-column prop="location" label="地点" min-width="110">
          <template #default="{ row }"><span>{{ row.location || '—' }}</span></template>
        </el-table-column>
        <el-table-column prop="description" label="特征描述" min-width="130" show-overflow-tooltip>
          <template #default="{ row }"><span>{{ row.description || '—' }}</span></template>
        </el-table-column>
        <el-table-column prop="reporter" label="登记人" min-width="80">
          <template #default="{ row }"><span>{{ row.reporter || '—' }}</span></template>
        </el-table-column>
        <el-table-column label="状态" min-width="85">
          <template #default="{ row }"><el-tag :type="row.status_tag" disable-transitions>{{ row.status_label }}</el-tag></template>
        </el-table-column>
        <el-table-column label="图片" min-width="70">
          <template #default="{ row }">
            <el-image v-if="row.images?.length" :src="row.images[0]" :preview-src-list="row.images" fit="cover"
              style="width:32px;height:32px;border-radius:4px;" />
            <span v-else>—</span>
          </template>
        </el-table-column>
        <el-table-column label="创建时间" min-width="155">
          <template #default="{ row }"><span>{{ formatTime(row.created_at) }}</span></template>
        </el-table-column>
        <el-table-column label="操作" width="190" fixed="right">
          <template #default="{ row }">
            <div class="row-actions">
              <a class="qt-link" @click="openDetail(row)"><QtIcon name="eye" :size="13" /> 详情</a>
              <a class="qt-link" @click="openEdit(row)"><QtIcon name="edit" :size="13" /> 编辑</a>
              <a v-if="isManager" class="qt-link danger" @click="onDelete(row)"><QtIcon name="trash" :size="13" /> 删除</a>
            </div>
          </template>
        </el-table-column>
        <template #empty><el-empty description="暂无失物招领记录" /></template>
      </el-table>

      <div style="display:flex;justify-content:flex-end;margin-top:14px;">
        <el-pagination background layout="total, sizes, prev, pager, next" :page-sizes="[10, 15, 20, 30]" :total="total"
          :page-size="query.pageSize" :current-page="query.page"
          @size-change="(size) => { query.pageSize = size; query.page = 1; load(1); }" @current-change="(p) => load(p)" />
      </div>
    </div>

    <!-- 新增/编辑弹窗 -->
    <el-dialog v-model="dialog.visible" :title="dialog.isEdit ? '编辑失物招领' : '失物招领登记'"
      width="720px" :close-on-click-modal="false" destroy-on-close>
      <el-form ref="formRef" class="lf-form" :model="form" :rules="rules" label-width="100px" label-position="left">
        <div class="form-grid-2">
          <el-form-item label="日期" prop="item_date">
            <el-date-picker v-model="form.item_date" type="date" value-format="YYYY-MM-DD" placeholder="请选择" style="width:100%" />
          </el-form-item>
          <el-form-item label="类型" prop="type">
            <el-radio-group v-model="form.type">
              <el-radio v-for="o in types" :key="o.value" :value="o.value">{{ o.label }}</el-radio>
            </el-radio-group>
          </el-form-item>
          <el-form-item label="物品名称" prop="item_name">
            <el-input v-model.trim="form.item_name" placeholder="如：学生证 / 黑色双肩包" />
          </el-form-item>
          <el-form-item label="物品类别" prop="category">
            <el-select v-model="form.category" placeholder="请选择" style="width:100%">
              <el-option v-for="o in categories" :key="o.value" :label="o.label" :value="o.value" />
            </el-select>
          </el-form-item>
          <el-form-item label="地点" prop="location">
            <el-input v-model.trim="form.location" placeholder="拾获地点 / 丢失地点" />
          </el-form-item>
          <el-form-item label="联系方式" prop="contact">
            <el-input v-model.trim="form.contact" placeholder="选填" />
          </el-form-item>
        </div>
        <el-form-item label="特征描述" prop="description">
          <el-input v-model.trim="form.description" type="textarea" :rows="2" placeholder="物品特征、颜色、标识等" />
        </el-form-item>
        <div class="form-grid-2">
          <el-form-item label="状态" prop="status">
            <el-select v-model="form.status" placeholder="请选择" style="width:100%">
              <el-option v-for="o in statuses" :key="o.value" :label="o.label" :value="o.value" />
            </el-select>
          </el-form-item>
          <el-form-item label="认领人" prop="claimant">
            <el-input v-model.trim="form.claimant" placeholder="认领时填写" />
          </el-form-item>
          <el-form-item label="认领日期" prop="claimed_at">
            <el-date-picker v-model="form.claimed_at" type="date" value-format="YYYY-MM-DD" placeholder="选填" style="width:100%" />
          </el-form-item>
        </div>
        <el-form-item label="备注" prop="remark">
          <el-input v-model.trim="form.remark" type="textarea" :rows="2" placeholder="选填" />
        </el-form-item>
        <el-form-item label="图片">
          <div class="lf-upload">
            <el-upload list-type="picture-card" :file-list="imageList" accept="image/jpeg,image/png"
              :limit="9" :http-request="doUploadImage" :on-remove="onRemoveImage" :before-upload="beforeUploadImage">
              <QtIcon name="plus" :size="18" />
            </el-upload>
            <div class="lf-upload-tip">支持 jpg / png，单张不超过 5MB，最多 9 张</div>
          </div>
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="dialog.visible = false">取消</el-button>
        <el-button type="primary" :loading="dialog.saving" @click="onSubmit">保存</el-button>
      </template>
    </el-dialog>

    <!-- 详情弹窗（只读） -->
    <el-dialog v-model="detail.visible" title="失物招领详情" width="600px">
      <el-descriptions :column="2" border v-if="detail.row">
        <el-descriptions-item label="日期">{{ detail.row.item_date }}</el-descriptions-item>
        <el-descriptions-item label="类型">{{ detail.row.type_label }}</el-descriptions-item>
        <el-descriptions-item label="物品名称">{{ detail.row.item_name }}</el-descriptions-item>
        <el-descriptions-item label="物品类别">{{ detail.row.category_label }}</el-descriptions-item>
        <el-descriptions-item label="地点">{{ detail.row.location || '—' }}</el-descriptions-item>
        <el-descriptions-item label="联系方式">{{ detail.row.contact || '—' }}</el-descriptions-item>
        <el-descriptions-item label="特征描述" :span="2">{{ detail.row.description || '—' }}</el-descriptions-item>
        <el-descriptions-item label="状态">{{ detail.row.status_label }}</el-descriptions-item>
        <el-descriptions-item label="认领人">{{ detail.row.claimant || '—' }}</el-descriptions-item>
        <el-descriptions-item label="认领日期">{{ detail.row.claimed_at || '—' }}</el-descriptions-item>
        <el-descriptions-item label="登记人">{{ detail.row.reporter || '—' }}</el-descriptions-item>
        <el-descriptions-item label="备注" :span="2">{{ detail.row.remark || '—' }}</el-descriptions-item>
        <el-descriptions-item label="图片" :span="2">
          <div class="lf-detail-images">
            <el-image v-for="(src, i) in (detail.row.images || [])" :key="i" :src="src" :preview-src-list="detail.row.images"
              fit="cover" style="width:80px;height:80px;border-radius:4px;margin:0 8px 8px 0;" />
            <span v-if="!detail.row.images?.length">无</span>
          </div>
        </el-descriptions-item>
      </el-descriptions>
    </el-dialog>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref, onActivated} from 'vue';
import dayjs from 'dayjs';
import { ElMessage, ElMessageBox } from 'element-plus';
import QtIcon from '../components/QtIcon.vue';
import { lostFoundApi } from '../api/lostFound';
import { useAuthStore } from '../stores/auth';

const auth = useAuthStore();
/** 删除仅管理员/主管（工作人员不展示删除按钮，2026-12-31） */
const isManager = computed(() => ['admin', 'supervisor'].includes(auth.user?.identity));

const types = ref([]);
const categories = ref([]);
const statuses = ref([]);
const rows = ref([]);
const total = ref(0);
const loading = ref(false);
const exporting = ref(false);

const query = reactive({ type: '', status: '', category: '', date: '', keyword: '', page: 1, pageSize: 10 });

// UTC ISO 串按本地时区格式化为 YYYY-MM-DD HH:mm:ss
function formatTime(v) { return v ? dayjs(v).format('YYYY-MM-DD HH:mm:ss') : '—'; }

async function load(page = 1) {
    query.page = page;
    loading.value = true;
    try {
        const res = await lostFoundApi.list(query);
        rows.value = res.data.list || [];
        total.value = res.data.total || 0;
    } finally {
        loading.value = false;
    }
}
function search() { load(1); }
function reset() {
    query.type = ''; query.status = ''; query.category = ''; query.date = ''; query.keyword = '';
    load(1);
}

async function onExport() {
    exporting.value = true;
    try {
        const params = {};
        if (query.type) params.type = query.type;
        if (query.status) params.status = query.status;
        if (query.category) params.category = query.category;
        if (query.date) params.date = query.date;
        if (query.keyword) params.keyword = query.keyword;
        const res = await lostFoundApi.export(params);
        const blob = res instanceof Blob ? res : new Blob([res?.data ?? res]);
        const disposition = res?.headers?.['content-disposition'] || '';
        const m = disposition.match(/filename\*=UTF-8''([^;]+)/);
        let name = '失物招领.xlsx';
        if (m) { try { name = decodeURIComponent(m[1]); } catch { /* fallback */ } }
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

const formRef = ref();
const dialog = reactive({ visible: false, isEdit: false, saving: false, editId: null });
const form = reactive({
    item_date: '', type: 'found', item_name: '', category: '', location: '', description: '',
    contact: '', status: 'pending', claimant: '', claimed_at: '', remark: '', images: [],
});

const rules = {
    item_date: [{ required: true, message: '请选择日期', trigger: 'change' }],
    type: [{ required: true, message: '请选择类型', trigger: 'change' }],
    item_name: [{ required: true, message: '请填写物品名称', trigger: 'blur' }],
    category: [{ required: true, message: '请选择物品类别', trigger: 'change' }],
    status: [{ required: true, message: '请选择状态', trigger: 'change' }],
};

function resetForm() {
    Object.assign(form, {
        item_date: '', type: 'found', item_name: '', category: '', location: '', description: '',
        contact: '', status: 'pending', claimant: '', claimed_at: '', remark: '', images: [],
    });
}
function openCreate() {
    resetForm();
    dialog.isEdit = false; dialog.editId = null; dialog.visible = true;
}
function openEdit(row) {
    resetForm();
    Object.assign(form, {
        item_date: row.item_date, type: row.type, item_name: row.item_name, category: row.category,
        location: row.location || '', description: row.description || '', contact: row.contact || '',
        status: row.status, claimant: row.claimant || '', claimed_at: row.claimed_at || '',
        remark: row.remark || '', images: Array.isArray(row.images) ? row.images.map(extractName) : [],
    });
    dialog.isEdit = true; dialog.editId = row.id; dialog.visible = true;
}

function extractName(url) { return (url || '').split('name=')[1] || url; }
const imageList = computed(() => (Array.isArray(form.images) ? form.images : [])
    .map((n) => ({ name: n, url: `/api/lost-founds/image?name=${n}` })));
function beforeUploadImage(file) {
    if (!['image/jpeg', 'image/png'].includes(file.type)) { ElMessage.error('仅支持 jpg / png 图片'); return false; }
    if (file.size > 5 * 1024 * 1024) { ElMessage.error('单张图片不能超过 5MB'); return false; }
    return true;
}
async function doUploadImage({ file, onSuccess, onError }) {
    const fd = new FormData();
    fd.append('file', file);
    try {
        if (form.images.length >= 9) { ElMessage.warning('最多上传 9 张图片'); onError?.(new Error('limit')); return; }
        const res = await lostFoundApi.upload(fd);
        form.images.push(res.data.name);
        onSuccess?.(res);
    } catch (e) { onError?.(e); }
}
function onRemoveImage(file) {
    const name = file?.name || (file?.url || '').split('name=')[1];
    form.images = form.images.filter((n) => n !== name);
}

async function onSubmit() {
    await formRef.value.validate();
    dialog.saving = true;
    try {
        const payload = { ...form, images: [...(form.images || [])] };
        if (dialog.isEdit) {
            await lostFoundApi.update(dialog.editId, payload);
            ElMessage.success('已保存');
        } else {
            await lostFoundApi.store(payload);
            ElMessage.success('已登记');
        }
        dialog.visible = false;
        load(1);
    } finally {
        dialog.saving = false;
    }
}

async function onDelete(row) {
    try {
        await ElMessageBox.confirm(`确认删除「${row.item_name}」这条记录吗？`, '提示', { type: 'warning' });
        await lostFoundApi.destroy(row.id);
        ElMessage.success('已删除');
        load();
    } catch { /* 用户取消 */ }
}

const detail = reactive({ visible: false, row: null });
function openDetail(row) { detail.row = row; detail.visible = true; }

onMounted(async () => {
    const opt = await lostFoundApi.options();
    types.value = opt.data.types || [];
    categories.value = opt.data.categories || [];
    statuses.value = opt.data.statuses || [];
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
.row-actions { display: flex; align-items: center; flex-wrap: nowrap; gap: 8px; white-space: nowrap; }
.form-grid-2 { display: grid; grid-template-columns: 1fr 1fr; column-gap: 12px; }
.lf-upload-tip { font-size: 11px; color: var(--text-muted); margin-top: 4px; }
.lf-detail-images { display: flex; flex-wrap: wrap; }
:deep(.el-upload--picture-card), :deep(.el-upload-list--picture-card .el-upload-list__item) { width: 64px; height: 64px; line-height: 64px; }
</style>
