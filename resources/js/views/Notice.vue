<template>
  <div class="qt-page">
    <!-- 筛选条：关键词 + 发布状态 -->
    <div class="qt-filter-bar">
      <div class="qt-filter">
        <span class="qt-filter-label">关键词</span>
        <el-input v-model.trim="query.keyword" placeholder="标题 / 内容" clearable style="width:180px"
          @keyup.enter="search" />
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">发布状态</span>
        <el-select v-model="query.status" placeholder="全部" clearable style="width:130px">
          <el-option v-for="o in statusOptions" :key="o.value" :label="o.label" :value="o.value" />
        </el-select>
      </div>
      <el-button type="primary" @click="search"><QtIcon name="search" :size="13" />&nbsp;查询</el-button>
      <el-button v-if="canManage" type="primary" style="margin-left:auto;" @click="openCreate">
        <QtIcon name="plus" :size="13" />&nbsp;新增公告
      </el-button>
    </div>

    <!-- 列表：标题 | 发布时间 | 发布人 | 置顶 | 发布状态 | 操作 -->
    <div class="qt-table-wrap">
      <el-table :data="filteredRows" v-loading="loading" style="width:100%">
        <el-table-column type="index" label="序号" width="70"
          :index="(i) => (query.page - 1) * query.pageSize + i + 1" />
        <el-table-column label="标题" min-width="220">
          <template #default="{ row }">
            <a class="qt-link nt-title" @click="openDetail(row)">
              <el-tag v-if="row.is_pinned" type="warning" size="small" disable-transitions>置顶</el-tag>
              {{ row.title }}
            </a>
          </template>
        </el-table-column>
        <el-table-column label="内容摘要" min-width="240">
          <template #default="{ row }">
            <span class="nt-summary" :title="row.content_summary || ''">{{ row.content_summary || '—' }}</span>
          </template>
        </el-table-column>
        <el-table-column label="发布时间" min-width="140">
          <template #default="{ row }"><span>{{ row.published_at || '—' }}</span></template>
        </el-table-column>
        <el-table-column label="发布人" min-width="110">
          <template #default="{ row }"><span>{{ row.published_by_name || '—' }}</span></template>
        </el-table-column>
        <el-table-column label="置顶" min-width="80">
          <template #default="{ row }">
            <el-switch :model-value="!!row.is_pinned" :title="row.is_pinned ? '取消置顶' : '设为置顶'"
              @change="onPinChange(row, $event)" />
          </template>
        </el-table-column>
        <el-table-column label="发布状态" min-width="110">
          <template #default="{ row }">
            <el-switch :model-value="row.status === 'published'"
              :title="row.status === 'published' ? '点击撤回（未发布）' : '点击发布'"
              @change="onStatusChange(row, $event)" />
          </template>
        </el-table-column>
        <el-table-column label="操作" width="220" fixed="right">
          <template #default="{ row }">
            <div class="row-actions">
              <a class="qt-link" @click="openDetail(row)"><QtIcon name="eye" :size="13" /> 详情</a>
              <template v-if="canManage">
                <a class="qt-link" @click="openEdit(row)"><QtIcon name="edit" :size="13" /> 编辑</a>
                <a class="qt-link danger" @click="onDelete(row)"><QtIcon name="trash" :size="13" /> 删除</a>
              </template>
            </div>
          </template>
        </el-table-column>
        <template #empty><el-empty description="暂无公告" /></template>
      </el-table>

      <div style="display:flex;justify-content:flex-end;margin-top:14px;">
        <el-pagination background layout="total, sizes, prev, pager, next" :page-sizes="[10, 15, 20, 30]" :total="total"
          :page-size="query.pageSize" :current-page="query.page"
          @size-change="(size) => { query.pageSize = size; query.page = 1; load(1); }" @current-change="(p) => load(p)" />
      </div>
    </div>

    <!-- 详情弹窗：打开即请求 GET /notices/{id} 并标记已读 -->
    <el-dialog v-model="detail.visible" title="公告详情" width="760px" destroy-on-close class="nt-detail-dialog">
      <template v-if="detail.row">
        <div class="nt-detail-banner">
          <div class="nt-detail-icon"><QtIcon name="bell" :size="22" /></div>
          <div class="nt-detail-banner-main">
            <div class="nt-detail-title">{{ detail.row.title }}</div>
            <div class="nt-detail-badges">
              <el-tag v-if="detail.row.is_pinned" type="warning" size="small" disable-transitions>置顶</el-tag>
              <el-tag :type="detail.row.status_tag || 'info'" size="small" disable-transitions>
                {{ detail.row.status === 'published' ? '发布状态' : '未发布状态' }}
              </el-tag>
            </div>
          </div>
        </div>

        <div class="nt-detail-meta-grid">
          <div class="nt-meta-cell">
            <span class="nt-meta-k"><QtIcon name="user" :size="14" /> 发布人</span>
            <span class="nt-meta-v">{{ detail.row.published_by_name || '—' }}</span>
          </div>
          <div class="nt-meta-cell">
            <span class="nt-meta-k"><QtIcon name="clock" :size="14" /> 发布时间</span>
            <span class="nt-meta-v">{{ detail.row.published_at || '—' }}</span>
          </div>
          <div class="nt-meta-cell">
            <span class="nt-meta-k"><QtIcon name="info" :size="14" /> 创建人</span>
            <span class="nt-meta-v">{{ detail.row.created_by_name || '—' }}</span>
          </div>
          <div class="nt-meta-cell">
            <span class="nt-meta-k"><QtIcon name="calendar" :size="14" /> 创建时间</span>
            <span class="nt-meta-v">{{ detail.row.created_at || '—' }}</span>
          </div>
        </div>

        <div class="nt-detail-body">
          <div class="nt-detail-body-hd"><QtIcon name="list" :size="15" /> 公告正文</div>
          <div class="nt-detail-content">{{ detail.row.content }}</div>
        </div>

        <div v-if="detail.row.attachments?.length" class="nt-detail-body nt-attach-block">
          <div class="nt-detail-body-hd"><QtIcon name="download" :size="15" /> 公告附件（{{ detail.row.attachments.length }}）</div>
          <div class="nt-attach-list">
            <a v-for="att in detail.row.attachments" :key="att.id" class="nt-attach-item"
              :href="att.url + '?preview=1'" target="_blank" rel="noopener">
              <QtIcon name="leave" :size="14" />
              <span class="nt-attach-name">{{ att.name }}</span>
              <span class="nt-attach-size">{{ formatSize(att.size) }}</span>
              <QtIcon name="download" :size="14" />
            </a>
          </div>
        </div>
      </template>
      <template #footer>
        <el-button @click="detail.visible = false">关 闭</el-button>
        <el-button v-if="canManage && detail.row" type="primary" @click="openEdit(detail.row); detail.visible = false">
          <QtIcon name="edit" :size="13" />&nbsp;编辑公告
        </el-button>
      </template>
    </el-dialog>

    <!-- 新增 / 编辑弹窗（仅管理者）：保存=草稿(未发布)，发布=发布状态 -->
    <el-dialog v-model="dialog.visible" :title="dialog.isEdit ? '编辑公告' : '新增公告'" width="720px"
      :close-on-click-modal="false" destroy-on-close>
      <el-form ref="formRef" :model="form" :rules="rules" label-width="90px">
        <el-form-item label="标题" prop="title">
          <el-input v-model.trim="form.title" maxlength="150" show-word-limit placeholder="请输入公告标题" />
        </el-form-item>
        <el-form-item label="内容" prop="content">
          <el-input v-model="form.content" type="textarea" :rows="10" placeholder="请输入公告内容" />
        </el-form-item>
        <el-form-item label="附件">
          <el-upload class="nt-uploader" drag :auto-upload="false" :show-file-list="false" multiple
            accept=".jpg,.jpeg,.png,.webp,.gif,.bmp,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.csv,.zip,.rar,.7z"
            :disabled="uploading || form.attachments.length >= 20" :on-change="onPickAttachments">
            <div class="nt-upload-icon"><QtIcon name="upload" :size="26" /></div>
            <div class="nt-upload-main">{{ uploading ? '正在上传附件…' : '将附件拖到此处，或点击选择文件' }}</div>
            <div class="nt-upload-tip">支持图片 / PDF / Office / 文本 / 压缩包，单个不超过 20MB，最多 20 个</div>
          </el-upload>
          <div v-if="form.attachments.length" class="nt-attach-list nt-edit-attach">
            <div v-for="(att, idx) in form.attachments" :key="att.id" class="nt-attach-item">
              <QtIcon name="leave" :size="14" />
              <span class="nt-attach-name">{{ att.name }}</span>
              <span class="nt-attach-size">{{ formatSize(att.size) }}</span>
              <el-button link type="danger" @click="form.attachments.splice(idx, 1)">移除</el-button>
            </div>
          </div>
        </el-form-item>
        <el-form-item label="置顶">
          <el-switch v-model="form.is_pinned" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="dialog.visible = false">取 消</el-button>
        <el-button :loading="dialog.saving" :disabled="uploading" @click="onSave('draft')">保 存</el-button>
        <el-button type="primary" :loading="dialog.saving" :disabled="uploading" @click="onSave('published')">发 布</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref, onActivated} from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import http from '../api';
import { useAuthStore } from '../stores/auth';
import QtIcon from '../components/QtIcon.vue';

const auth = useAuthStore();
const canManage = computed(() => auth.hasMenu('notice'));

const rows = ref([]);
const total = ref(0);
const loading = ref(false);
const query = reactive({ keyword: '', status: '', page: 1, pageSize: 10 });

const statusOptions = [
    { value: '', label: '全部' },
    { value: 'published', label: '发布状态' },
    { value: 'unpublished', label: '未发布状态' },
];
const filteredRows = computed(() => rows.value);

async function load(page = 1) {
    query.page = page;
    loading.value = true;
    try {
        const res = await http.get('/notices', {
            params: {
                page: query.page,
                pageSize: query.pageSize,
                keyword: query.keyword || undefined,
                status: query.status || undefined,
            },
        });
        rows.value = res.data.list || [];
        total.value = res.data.total || 0;
    } finally {
        loading.value = false;
    }
}

function search() {
    load(1);
}

// ===== 详情 =====
const detail = reactive({ visible: false, row: null });
async function openDetail(row) {
    const res = await http.get(`/notices/${row.id}`);
    detail.row = res.data;
    detail.visible = true;
    // 详情接口会标记已读，刷新列表状态
    load(query.page);
}

// ===== 新增 / 编辑 =====
const formRef = ref();
const dialog = reactive({ visible: false, isEdit: false, saving: false, editId: null });
const form = reactive({ title: '', content: '', is_pinned: false, attachments: [] });
const uploading = ref(false);
const rules = {
    title: [
        { required: true, message: '请输入公告标题', trigger: 'blur' },
        { max: 150, message: '标题最多 150 个字符', trigger: 'blur' },
    ],
    content: [{ required: true, message: '请输入公告内容', trigger: 'blur' }],
};

function openCreate() {
    dialog.isEdit = false;
    dialog.editId = null;
    Object.assign(form, { title: '', content: '', is_pinned: false, attachments: [] });
    dialog.visible = true;
}

function openEdit(row) {
    dialog.isEdit = true;
    dialog.editId = row.id;
    Object.assign(form, {
        title: row.title,
        content: row.content,
        is_pinned: !!row.is_pinned,
        attachments: (row.attachments || []).map(a => ({ id: a.id, name: a.name, size: a.size })),
    });
    dialog.visible = true;
}

function formatSize(bytes) {
    if (bytes === null || bytes === undefined) return '';
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

/** 选择附件即上传，返回附件 id 暂存于表单，保存公告时一并挂接 */
async function onPickAttachments(uploadFile) {
    const raw = uploadFile.raw;
    if (!raw) return;
    if (form.attachments.length >= 20) {
        ElMessage.warning('最多上传 20 个附件');
        return;
    }
    const fd = new FormData();
    fd.append('files[]', raw);
    uploading.value = true;
    try {
        const res = await http.post('/notices/upload', fd, {
            headers: { 'Content-Type': 'multipart/form-data' },
        });
        for (const att of (res.data || [])) {
            if (!form.attachments.some(x => x.id === att.id)) {
                form.attachments.push(att);
            }
        }
    } catch (e) {
        ElMessage.error(e?.message || '附件上传失败，请检查格式或大小后重试');
    } finally {
        uploading.value = false;
    }
}

async function onSave(status) {
    if (uploading.value) {
        ElMessage.warning('附件正在上传中，请稍候再保存');
        return;
    }
    await formRef.value.validate();
    dialog.saving = true;
    try {
        const payload = {
            title: form.title,
            content: form.content,
            is_pinned: form.is_pinned,
            attachment_ids: form.attachments.map(a => a.id),
        };
        if (dialog.isEdit) {
            // 编辑：保存=退回草稿(status=draft)，发布=保持/置为已发布(status=published)
            await http.put(`/notices/${dialog.editId}`, { ...payload, status });
        } else {
            // 新增始终先建草稿；点「发布」再发布，点「保存」留在草稿箱
            const created = await http.post('/notices', payload);
            if (status === 'published') {
                await http.post(`/notices/${created.data.id}/publish`);
            }
        }
        ElMessage.success(status === 'published' ? '已发布' : '已保存为草稿');
        dialog.visible = false;
        load(query.page);
    } finally {
        dialog.saving = false;
    }
}

/** 列表置顶开关 */
async function onPinChange(row, val) {
    try {
        await http.post(`/notices/${row.id}/pin`, { is_pinned: val });
        ElMessage.success(val ? '已置顶' : '已取消置顶');
    } finally {
        load(query.page);
    }
}

/** 列表发布状态开关：开=发布，关=撤回（未发布状态） */
async function onStatusChange(row, val) {
    try {
        if (val) {
            await http.post(`/notices/${row.id}/publish`);
            ElMessage.success('已发布');
        } else {
            await http.post(`/notices/${row.id}/withdraw`);
            ElMessage.success('已撤回（未发布状态）');
        }
    } finally {
        load(query.page);
    }
}

async function onDelete(row) {
    await ElMessageBox.confirm(`确定删除公告「${row.title}」吗？`, '提示', { type: 'warning' });
    const res = await http.delete(`/notices/${row.id}`);
    ElMessage.success(res.message || '已删除');
    load(query.page);
}

onMounted(load);

// keep-alive 缓存页再次激活时静默刷新数据（首次挂载由 onMounted 加载，跳过避免重复请求）
let _qtActivated = false;
onActivated(() => {
    if (!_qtActivated) { _qtActivated = true; return; }
    load();
});
</script>

<style scoped>
/* 操作列横排固定右侧，禁止换行，避免按钮被裁切 */
.row-actions {
  display: flex;
  align-items: center;
  flex-wrap: nowrap;
  gap: 12px;
  white-space: nowrap;
}
.nt-filter-hint {
  margin-left: 6px;
  font-size: 12px;
  color: var(--text-muted);
}
.nt-title {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  text-align: left;
}
.nt-summary {
  display: inline-block;
  max-width: 100%;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  vertical-align: bottom;
  color: var(--text-secondary);
  font-size: 13px;
}
/* —— 详情 —— */
.nt-detail-banner {
  display: flex;
  align-items: flex-start;
  gap: 14px;
  padding: 16px 18px;
  background: linear-gradient(100deg, var(--primary-bg), var(--bg-soft));
  border: 1px solid var(--border);
  border-radius: 8px;
}
.nt-detail-icon {
  width: 42px;
  height: 42px;
  flex-shrink: 0;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  border-radius: 10px;
  background: var(--primary);
  color: #fff;
}
.nt-detail-banner-main {
  min-width: 0;
  flex: 1;
}
.nt-detail-title {
  font-size: 18px;
  font-weight: 600;
  color: var(--text);
  line-height: 1.5;
  word-break: break-word;
}
.nt-detail-badges {
  display: flex;
  gap: 8px;
  margin-top: 8px;
}
.nt-detail-meta-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px 16px;
  margin-top: 16px;
}
.nt-meta-cell {
  display: flex;
  align-items: center;
  gap: 10px;
  min-width: 0;
  padding: 10px 12px;
  background: var(--bg-soft);
  border: 1px solid var(--border-light);
  border-radius: 6px;
}
.nt-meta-k {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  flex-shrink: 0;
  color: var(--text-muted);
  font-size: 12px;
}
.nt-meta-v {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--text);
  font-size: 13px;
  font-weight: 500;
}
.nt-detail-body {
  margin-top: 16px;
  border: 1px solid var(--border);
  border-radius: 8px;
  overflow: hidden;
}
.nt-detail-body-hd {
  display: flex;
  align-items: center;
  gap: 7px;
  padding: 10px 14px;
  background: var(--bg-soft);
  border-bottom: 1px solid var(--border);
  font-size: 13px;
  font-weight: 600;
  color: var(--text-secondary);
}
.nt-detail-content {
  padding: 16px;
  min-height: 90px;
  line-height: 1.9;
  white-space: pre-wrap;
  word-break: break-word;
  color: var(--text);
  font-size: 14px;
}
/* —— 附件上传与展示 —— */
.nt-uploader { width: 100%; }
.nt-uploader :deep(.el-upload-dragger) { padding: 18px 14px; border: 1px dashed var(--border); border-radius: 8px; background: var(--bg-soft); transition: border-color .2s, background .2s; }
.nt-uploader :deep(.el-upload-dragger:hover) { border-color: var(--primary); background: var(--primary-bg); }
.nt-upload-icon { color: var(--primary); margin-bottom: 6px; }
.nt-upload-main { font-size: 13px; color: var(--text); }
.nt-upload-tip { margin-top: 6px; font-size: 12px; color: var(--text-muted); }
.nt-attach-block { margin-top: 14px; }
.nt-attach-list { display: flex; flex-direction: column; gap: 6px; }
.nt-edit-attach { margin-top: 10px; }
.nt-attach-item {
  display: flex; align-items: center; gap: 8px;
  padding: 8px 12px; border: 1px solid var(--border-light); border-radius: 6px;
  background: var(--bg-soft); font-size: 13px; color: var(--text); text-decoration: none;
}
a.nt-attach-item:hover { border-color: var(--primary); color: var(--primary); }
.nt-attach-name { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.nt-attach-size { flex-shrink: 0; font-size: 12px; color: var(--text-muted); }
</style>
