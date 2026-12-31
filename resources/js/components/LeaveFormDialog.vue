<template>
  <el-dialog v-model="dialog.visible" :title="dialog.isEdit ? '编辑请假' : '请假申请'"
    width="720px" :close-on-click-modal="false" destroy-on-close>
    <el-form ref="formRef" :model="form" :rules="rules" label-width="110px">
      <div class="form-grid-2">
        <el-form-item label="请假人" prop="user_id">
          <el-select v-model="form.user_id" placeholder="请选择" style="width:100%" filterable :disabled="!isAdmin">
            <el-option v-for="u in users" :key="u.id" :label="u.username" :value="u.id" />
          </el-select>
        </el-form-item>
        <el-form-item label="类型" prop="type">
          <el-select v-model="form.type" placeholder="请选择" style="width:100%">
            <el-option v-for="t in types" :key="t.value" :label="t.label" :value="t.value" />
            <el-option v-if="dialog.isEdit && form.type === 'annual'" label="年假（历史记录）" value="annual" disabled />
          </el-select>
        </el-form-item>
        <el-form-item label="申请时间" prop="applied_at">
          <el-date-picker v-model="form.applied_at" type="datetime" placeholder="选择时间"
            value-format="YYYY-MM-DD HH:mm" style="width:100%" />
        </el-form-item>
        <el-form-item label="替班人员" prop="substitute_user_id">
          <el-select v-model="form.substitute_user_id" placeholder="请选择替班人员" clearable filterable style="width:100%">
            <el-option v-for="u in users" :key="u.id" :label="u.username" :value="u.id" />
          </el-select>
        </el-form-item>
        <el-form-item label="开始时间" prop="start_date">
          <el-date-picker v-model="form.start_date" type="date" placeholder="选择日期"
            value-format="YYYY-MM-DD" style="width:100%" />
        </el-form-item>
        <el-form-item label="结束时间" prop="end_date">
          <el-date-picker v-model="form.end_date" type="date" placeholder="选择日期"
            value-format="YYYY-MM-DD" style="width:100%" />
        </el-form-item>
      </div>
      <el-form-item label="理由" prop="reason">
        <el-input v-model.trim="form.reason" type="textarea" :rows="3" placeholder="请输入请假理由" />
      </el-form-item>
      <el-form-item label="图片">
        <div class="lv-upload">
          <el-upload list-type="picture-card" :file-list="imageList" accept="image/jpeg,image/png"
            :limit="9" :http-request="doUploadImage" :on-remove="onRemoveImage" :before-upload="beforeUploadImage">
            <QtIcon name="plus" :size="18" />
          </el-upload>
          <div class="lv-upload-tip">支持 jpg / png，单张不超过 5MB，最多 9 张</div>
        </div>
      </el-form-item>
    </el-form>
    <template #footer>
      <el-button @click="dialog.visible = false">取 消</el-button>
      <el-button type="primary" :loading="dialog.saving" @click="onSave">保 存</el-button>
    </template>
  </el-dialog>
</template>

<script setup>
import { computed, nextTick, reactive, ref } from 'vue';
import dayjs from 'dayjs';
import { ElMessage } from 'element-plus';
import { leaveApi } from '../api/leave';
import { useAuthStore } from '../stores/auth';
import QtIcon from './QtIcon.vue';

const emit = defineEmits(['saved']);
const auth = useAuthStore();
const isAdmin = computed(() => !!auth.user?.is_admin);
const users = ref([]);
const types = ref([]);
const optionsLoaded = ref(false);
let optionsPromise = null;

async function loadOptions() {
    if (!optionsPromise) {
        optionsPromise = leaveApi.options().then((res) => {
            users.value = res.data.users || [];
            types.value = res.data.types || [];
            optionsLoaded.value = true;
        }).catch((error) => {
            optionsPromise = null;
            throw error;
        });
    }
    await optionsPromise;
}

const formRef = ref();
const dialog = reactive({ visible: false, isEdit: false, saving: false, editId: null });
const form = reactive({
    user_id: '', type: 'personal', applied_at: '', start_date: '', end_date: '',
    reason: '', substitute_user_id: '', images: [],
});
const rules = {
    user_id: [{ required: true, message: '请选择请假人', trigger: 'change' }],
    type: [{ required: true, message: '请选择类型', trigger: 'change' }],
    applied_at: [{ required: true, message: '请选择申请时间', trigger: 'change' }],
    start_date: [{ required: true, message: '请选择开始时间', trigger: 'change' }],
    end_date: [{ required: true, message: '请选择结束时间', trigger: 'change' }],
    reason: [{ required: true, message: '请填写请假理由', trigger: 'blur' }],
    substitute_user_id: [{ required: true, message: '请选择替班人员', trigger: 'change' }],
};

async function openCreate() {
    try { await loadOptions(); } catch { ElMessage.error('请假选项加载失败'); return; }
    dialog.isEdit = false;
    dialog.editId = null;
    const defaultUserId = users.value.some((u) => u.id === auth.user?.id) ? auth.user.id : '';
    Object.assign(form, {
        user_id: defaultUserId, type: 'personal',
        applied_at: dayjs().format('YYYY-MM-DD HH:mm'),
        start_date: dayjs().format('YYYY-MM-DD'), end_date: dayjs().format('YYYY-MM-DD'),
        reason: '', substitute_user_id: '', images: [],
    });
    dialog.visible = true;
    nextTick(() => formRef.value?.clearValidate());
}

async function openEdit(row) {
    try { await loadOptions(); } catch { ElMessage.error('请假选项加载失败'); return; }
    dialog.isEdit = true;
    dialog.editId = row.id;
    Object.assign(form, {
        user_id: row.user_id, type: row.type, applied_at: row.applied_at,
        start_date: row.start_date, end_date: row.end_date, reason: row.reason || '',
        substitute_user_id: row.substitute_user_id || '', images: extractNames(row.images),
    });
    dialog.visible = true;
    nextTick(() => formRef.value?.clearValidate());
}

async function onSave() {
    await formRef.value.validate();
    dialog.saving = true;
    try {
        const payload = {
            user_id: form.user_id, type: form.type, applied_at: form.applied_at,
            start_date: form.start_date, end_date: form.end_date, reason: form.reason,
            substitute_user_id: form.substitute_user_id || null, images: form.images,
        };
        const res = dialog.isEdit
            ? await leaveApi.update(dialog.editId, payload)
            : await leaveApi.store(payload);
        ElMessage.success(res.message || (dialog.isEdit ? '已保存' : '已提交申请'));
        dialog.visible = false;
        emit('saved');
    } finally {
        dialog.saving = false;
    }
}

function extractNames(urls) {
    return (urls || []).map((u) => (u.split('name=')[1] || u));
}
const imageList = computed(() => (Array.isArray(form.images) ? form.images : [])
    .map((n) => ({ name: n, url: `/api/leaves/image?name=${n}` })));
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
        const res = await leaveApi.upload(fd);
        form.images.push(res.data.name);
        onSuccess?.(res);
    } catch (e) { onError?.(e); }
}
function onRemoveImage(file) {
    const name = file?.name || (file?.url || '').split('name=')[1];
    form.images = form.images.filter((n) => n !== name);
}

defineExpose({ openCreate, openEdit });
</script>

<style scoped>
.form-grid-2 { display: grid; grid-template-columns: 1fr 1fr; column-gap: 20px; }
.form-grid-2 :deep(.el-form-item) { min-width: 0; }
.lv-upload-tip { font-size: 12px; color: var(--text-muted); margin-top: 4px; }
</style>
