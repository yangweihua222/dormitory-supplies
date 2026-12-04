<template>
  <el-form ref="formRef" :model="modelValue" :rules="rules" label-width="168px" label-position="left" :show-message="false">
    <el-row :gutter="20">
      <el-col :span="12">
        <el-form-item label="日期" prop="log_date">
          <el-date-picker v-model="modelValue.log_date" type="date" placeholder="选择日期"
            value-format="YYYY-MM-DD" style="width:230px" />
        </el-form-item>
      </el-col>
      <el-col :span="12">
        <el-form-item label="状态" prop="status">
          <el-radio-group v-model="modelValue.status">
            <el-radio value="pending">未完成</el-radio>
            <el-radio value="done">已完成</el-radio>
          </el-radio-group>
        </el-form-item>
      </el-col>
    </el-row>

    <el-tabs v-model="modelValue.category" class="dl-tabs">
      <el-tab-pane v-for="(meta, key) in categories" :key="key" :name="key" :label="meta.label" />
    </el-tabs>

    <div class="form-grid-2">
      <el-form-item v-for="(meta, key) in fields" :key="key"
        :class="{ 'full-col': meta.type === 'textarea' || meta.type === 'images' }"
        :label="meta.label" :prop="`detail.${key}`" :rules="fieldRules(key, meta)">
        <el-radio-group v-if="meta.type === 'bool'" v-model="modelValue.detail[key]"
          @change="() => onValueChange(key)">
          <el-radio :value="true">是</el-radio>
          <el-radio :value="false">否</el-radio>
        </el-radio-group>
        <el-radio-group v-else-if="meta.type === 'radio'" v-model="modelValue.detail[key]"
          @change="() => onValueChange(key)">
          <el-radio v-for="opt in meta.options || []" :key="opt" :value="opt">{{ opt }}</el-radio>
        </el-radio-group>
        <el-select v-else-if="meta.type === 'user'" v-model="modelValue.detail[key]" placeholder="请选择人员"
          filterable clearable style="width:230px">
          <el-option v-for="u in users" :key="u.id" :label="u.username" :value="u.id" />
        </el-select>
        <el-radio-group v-else-if="meta.type === 'publish'" v-model="modelValue.detail[key]">
          <el-radio :value="true">已发布</el-radio>
          <el-radio :value="false">未发布</el-radio>
        </el-radio-group>
        <el-input v-else-if="meta.type === 'textarea'" v-model.trim="modelValue.detail[key]" type="textarea"
          :rows="2" :placeholder="`请输入${meta.label}`" />
        <div v-else-if="meta.type === 'images'" class="dl-upload">
          <el-upload list-type="picture-card" :file-list="imageList" accept="image/jpeg,image/png"
            :limit="9" :http-request="doUploadImage" :on-remove="onRemoveImage"
            :before-upload="beforeUploadImage">
            <QtIcon name="plus" :size="18" />
          </el-upload>
          <div class="dl-upload-tip">支持 jpg / png，单张不超过 5MB，最多 9 张</div>
        </div>
        <el-input v-else v-model.trim="modelValue.detail[key]" :placeholder="`请输入${meta.label}`" />
      </el-form-item>
    </div>
  </el-form>
</template>

<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import { dutyLogApi } from '../api/dutyLog';
import QtIcon from '../components/QtIcon.vue';

const modelValue = defineModel({ type: Object, required: true });
const props = defineProps({
    categories: { type: Object, default: () => ({}) },
    users: { type: Array, default: () => [] },
});

const formRef = ref();
const fields = computed(() => props.categories[modelValue.value.category]?.fields || {});

// 切换分类后字段变了，清掉上一个分类残留的必填红字，避免误判
watch(() => modelValue.value.category, () => {
    nextTick(() => formRef.value?.clearValidate());
});

const rules = {
    log_date: [{ required: true, message: '请选择日期', trigger: 'change' }],
    status: [{ required: true, message: '请选择状态', trigger: 'change' }],
};

/** 字段校验：必填字段 + 「需要移交」时接收人必填 */
function fieldRules(key, meta) {
    const required = meta.required || (key === 'transfer_to_user_id' && modelValue.value.detail.need_transfer === true);
    return required ? [{ required: true, message: `请选择或填写${meta.label}`, trigger: 'change' }] : [];
}

/** bool / radio 变化：是否完成联动顶部状态；取消移交时清空接收人 */
function onValueChange(key) {
    if (key === 'done') modelValue.value.status = modelValue.value.detail.done === true ? 'done' : 'pending';
    if (key === 'need_transfer' && modelValue.value.detail.need_transfer !== true) {
        modelValue.value.detail.transfer_to_user_id = null;
    }
}

// ===== 异常情况图片上传 =====
const imageList = computed(() => (Array.isArray(modelValue.value.detail?.images) ? modelValue.value.detail.images : [])
    .map((n) => ({ name: n, url: `/api/duty-logs/image?name=${n}` })));

function beforeUploadImage(file) {
    const okType = ['image/jpeg', 'image/png'].includes(file.type);
    if (!okType) { ElMessage.error('仅支持 jpg / png 图片'); return false; }
    if (file.size > 5 * 1024 * 1024) { ElMessage.error('单张图片不能超过 5MB'); return false; }
    return true;
}

async function doUploadImage({ file, onSuccess, onError }) {
    const fd = new FormData();
    fd.append('file', file);
    try {
        const res = await dutyLogApi.upload(fd);
        if (!Array.isArray(modelValue.value.detail.images)) modelValue.value.detail.images = [];
        if (modelValue.value.detail.images.length >= 9) {
            ElMessage.warning('最多上传 9 张图片');
            onError?.(new Error('limit'));
            return;
        }
        modelValue.value.detail.images.push(res.data.name);
        onSuccess?.(res);
    } catch (e) {
        onError?.(e);
    }
}

function onRemoveImage(file) {
    const name = file.name || (file.url || '').split('/').pop();
    modelValue.value.detail.images = (modelValue.value.detail.images || []).filter((n) => n !== name);
}

function validate() {
    return formRef.value.validate();
}
function clearValidate() {
    formRef.value?.clearValidate();
}
defineExpose({ validate, clearValidate });
</script>

<style scoped>
.dl-tabs {
    margin: 4px 0 14px;
}
.dl-tabs :deep(.el-tabs__nav-wrap::after) {
    height: 1px;
}
.form-grid-2 {
    display: grid;
    grid-template-columns: 1fr 1fr;
    column-gap: 20px;
    /* 最小高度：切换分类时字段数不同，保证高度一致不抖动；不设固定高度所以无滚动条 */
    min-height: 220px;
    align-content: start;
}
/* 输入框限宽，避免撑满整列显得又长又空 */
.form-grid-2 :deep(.el-input) {
    max-width: 260px;
}
/* 文本域限宽，避免长条 */
.form-grid-2 :deep(.el-textarea) {
    max-width: 300px;
}
.form-grid-2 :deep(.el-form-item) {
    min-width: 0;
}
.form-grid-2 .full-col {
    grid-column: 1 / -1;
}
/* 单选组横排不换行，避免「咨询类型」三选项竖排把行高撑乱 */
.form-grid-2 :deep(.el-radio-group) {
    flex-wrap: nowrap;
    white-space: nowrap;
}
/* 长标签单行显示，不再折成两行导致同行控件错位 */
.form-grid-2 :deep(.el-form-item__label) {
    white-space: nowrap;
}
.dl-thumb {
    width: 34px;
    height: 34px;
    border-radius: 4px;
    border: 1px solid #e4e7ed;
    margin-right: 4px;
    vertical-align: middle;
    cursor: pointer;
}
.dl-upload {
    width: 100%;
}
.dl-upload :deep(.el-upload--picture-card) {
    width: 72px;
    height: 72px;
    border-radius: 6px;
    color: #909399;
}
.dl-upload :deep(.el-upload-list--picture-card .el-upload-list__item) {
    width: 72px;
    height: 72px;
    border-radius: 6px;
}
.dl-upload-tip {
    font-size: 12px;
    color: #909399;
    line-height: 1.6;
    margin-top: 4px;
}
</style>
