<template>
  <div class="qt-page">
    <!-- 筛选条：关键词 + 已读状态；管理者额外带状态下拉 -->
    <div class="qt-filter-bar">
      <div class="qt-filter">
        <span class="qt-filter-label">关键词</span>
        <el-input v-model.trim="query.keyword" placeholder="标题 / 内容" clearable style="width:180px"
          @keyup.enter="search" />
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">已读状态</span>
        <el-select v-model="query.is_read" placeholder="全部" clearable style="width:120px">
          <el-option v-for="o in readOptions" :key="o.value" :label="o.label" :value="o.value" />
        </el-select>
      </div>
      <el-button type="primary" @click="search"><QtIcon name="search" :size="13" />&nbsp;查询</el-button>
      <el-button @click="onReadAll"><QtIcon name="check" :size="13" />&nbsp;全部已读</el-button>
      <el-button v-if="canManage" type="primary" style="margin-left:auto;" @click="openCreate">
        <QtIcon name="plus" :size="13" />&nbsp;新增公告
      </el-button>
    </div>

    <!-- 列表：标题 | 发布时间 | 发布人 | 置顶 | 状态(管理者) | 已读状态 | 操作 -->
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
        <el-table-column label="发布时间" min-width="140">
          <template #default="{ row }"><span>{{ row.published_at || '—' }}</span></template>
        </el-table-column>
        <el-table-column label="发布人" min-width="110">
          <template #default="{ row }"><span>{{ row.published_by_name || '—' }}</span></template>
        </el-table-column>
        <el-table-column label="置顶" min-width="80">
          <template #default="{ row }">
            <el-tag :type="row.is_pinned ? 'warning' : 'info'" disable-transitions>
              {{ row.is_pinned ? '是' : '否' }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column v-if="canManage" label="状态" min-width="90">
          <template #default="{ row }">
            <el-tag :type="row.status_tag" disable-transitions>{{ row.status_label }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="已读状态" min-width="90">
          <template #default="{ row }">
            <el-tag :type="row.is_read ? 'success' : 'warning'" disable-transitions>
              {{ row.is_read ? '已读' : '未读' }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="220" fixed="right">
          <template #default="{ row }">
            <div class="row-actions">
              <a class="qt-link" @click="openDetail(row)"><QtIcon name="eye" :size="13" /> 详情</a>
              <template v-if="canManage">
                <a class="qt-link" @click="openEdit(row)"><QtIcon name="edit" :size="13" /> 编辑</a>
                <a v-if="row.status === 'published'" class="qt-link" @click="onWithdraw(row)">撤回</a>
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
    <el-dialog v-model="detail.visible" title="公告详情" width="720px" destroy-on-close>
      <template v-if="detail.row">
        <div class="nt-detail-title">
          <el-tag v-if="detail.row.is_pinned" type="warning" size="small" disable-transitions>置顶</el-tag>
          <span>{{ detail.row.title }}</span>
        </div>
        <div class="nt-detail-meta">
          发布人：{{ detail.row.published_by_name || '—' }}　|　发布时间：{{ detail.row.published_at || '—' }}
        </div>
        <div class="nt-detail-content">{{ detail.row.content }}</div>
      </template>
      <template #footer>
        <el-button type="primary" @click="detail.visible = false">关 闭</el-button>
      </template>
    </el-dialog>

    <!-- 新增 / 编辑弹窗（仅管理者）：发布即创建，不提供草稿暂存 -->
    <el-dialog v-model="dialog.visible" :title="dialog.isEdit ? '编辑公告' : '新增公告'" width="720px"
      :close-on-click-modal="false" destroy-on-close>
      <el-form ref="formRef" :model="form" :rules="rules" label-width="90px">
        <el-form-item label="标题" prop="title">
          <el-input v-model.trim="form.title" maxlength="150" show-word-limit placeholder="请输入公告标题" />
        </el-form-item>
        <el-form-item label="内容" prop="content">
          <el-input v-model="form.content" type="textarea" :rows="10" placeholder="请输入公告内容" />
        </el-form-item>
        <el-form-item label="置顶">
          <el-switch v-model="form.is_pinned" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="dialog.visible = false">取 消</el-button>
        <el-button type="primary" :loading="dialog.saving" @click="onSave">
          {{ dialog.isEdit ? '保 存' : '发 布' }}
        </el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import http from '../api';
import { useAuthStore } from '../stores/auth';
import QtIcon from '../components/QtIcon.vue';

const auth = useAuthStore();
const canManage = computed(() => auth.hasMenu('notice-publish'));

const rows = ref([]);
const total = ref(0);
const loading = ref(false);
const query = reactive({ keyword: '', is_read: '', status: '', page: 1, pageSize: 10 });

const readOptions = [
    { value: '', label: '全部' },
    { value: 'true', label: '已读' },
    { value: 'false', label: '未读' },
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
                is_read: query.is_read || undefined,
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

async function onReadAll() {
    await ElMessageBox.confirm('将当前全部未读公告标记为已读？', '提示', { type: 'warning' });
    const res = await http.post('/notices/read-all');
    ElMessage.success(res.message || '已全部标记为已读');
    load(query.page);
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
const form = reactive({ title: '', content: '', is_pinned: false });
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
    Object.assign(form, { title: '', content: '', is_pinned: false });
    dialog.visible = true;
}

function openEdit(row) {
    dialog.isEdit = true;
    dialog.editId = row.id;
    Object.assign(form, { title: row.title, content: row.content, is_pinned: !!row.is_pinned });
    dialog.visible = true;
}

async function onSave() {
    await formRef.value.validate();
    dialog.saving = true;
    try {
        const payload = { title: form.title, content: form.content, is_pinned: form.is_pinned };
        if (dialog.isEdit) {
            const res = await http.put(`/notices/${dialog.editId}`, payload);
            ElMessage.success(res.message || '已保存');
        } else {
            // 后端 store 先建草稿，紧接着 publish 发布：发布即创建，避免草稿永远不在列表里
            const created = await http.post('/notices', payload);
            await http.post(`/notices/${created.data.id}/publish`);
            ElMessage.success('已发布');
        }
        dialog.visible = false;
        load(query.page);
    } finally {
        dialog.saving = false;
    }
}

async function onWithdraw(row) {
    await ElMessageBox.confirm(`撤回后「${row.title}」将对普通用户不可见，确定撤回吗？`, '提示', { type: 'warning' });
    const res = await http.post(`/notices/${row.id}/withdraw`);
    ElMessage.success(res.message || '已撤回');
    load(query.page);
}

async function onDelete(row) {
    await ElMessageBox.confirm(`确定删除公告「${row.title}」吗？`, '提示', { type: 'warning' });
    const res = await http.delete(`/notices/${row.id}`);
    ElMessage.success(res.message || '已删除');
    load(query.page);
}

onMounted(load);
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
.nt-detail-title {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 18px;
  font-weight: 600;
}
.nt-detail-meta {
  margin-top: 8px;
  padding-bottom: 12px;
  font-size: 13px;
  color: var(--text-muted);
  border-bottom: 1px solid var(--border);
}
.nt-detail-content {
  margin-top: 14px;
  line-height: 1.8;
  white-space: pre-wrap;
  word-break: break-word;
}
</style>
