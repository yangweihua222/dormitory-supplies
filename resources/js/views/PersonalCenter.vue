<template>
  <section class="personal-center">
    <div class="pc-grid">
      <div class="qt-card pc-card pc-work">
        <div class="pc-title"><QtIcon name="chart" :size="16" /> 个人工作汇总 <span class="muted">{{ center.work?.month }}</span></div>
        <div class="work-stats">
          <div v-for="s in center.work?.statistics || []" :key="s.key" class="work-stat">
            <span>{{ s.label }}</span><b>{{ s.count }}<i>个</i></b>
          </div>
        </div>
        <div class="pc-subtitle">五项工作对比</div>
        <div class="work-bars">
          <div v-for="s in center.work?.statistics || []" :key="s.key" class="work-bar-col" :title="`${s.label} ${s.count} 个`">
            <div class="work-bar-track"><div class="work-bar" :style="{ height: barH(s.count, maxWorkStat) }"></div></div>
            <b class="work-bar-val">{{ s.count }}</b>
            <span class="work-bar-label">{{ s.label }}</span>
          </div>
        </div>
      </div>

      <div class="qt-card pc-card">
        <div class="pc-title"><QtIcon name="clock" :size="16" /> 出勤率 <span class="muted">{{ center.attendance?.month }}</span></div>
        <div class="attendance-rates">
          <div class="attendance-rate"><b>{{ center.attendance?.rate || 0 }}%</b><span class="rate-label">出勤率 · 已签到 {{ center.attendance?.actual || 0 }} / 应到 {{ center.attendance?.expected || 0 }}</span></div>
          <div class="attendance-rate is-warning"><b>{{ center.attendance?.late_early_rate || 0 }}%</b><span class="rate-label">迟到早退率 · {{ (center.attendance?.late || 0) + (center.attendance?.early || 0) }} / 应到 {{ center.attendance?.expected || 0 }}</span></div>
        </div>
        <div class="pc-subtitle">出勤分布</div>
        <div class="attendance-bars">
          <div v-for="a in attendanceBars" :key="a.key" class="attendance-bar-col" :title="`${a.label} ${a.count} 次`">
            <div class="attendance-bar-track"><div class="attendance-bar" :class="a.key" :style="{ height: barH(a.count, maxAttendance) }"></div></div>
            <b class="attendance-bar-val">{{ a.count }}</b>
            <span class="attendance-bar-label">{{ a.label }}</span>
          </div>
        </div>
        <div class="leave-balance"><span>个人请销假</span><b>{{ center.leave_balance?.remain_days ?? 0 }} 天</b></div>
      </div>

      <!-- 值班日历（原共享空间位置）：全员只读当月排班，点日期看当天值班详情 -->
      <div class="qt-card pc-card pc-calendar">
        <div class="pc-title">
          <QtIcon name="calendar" :size="16" /> 值班日历
          <span class="duty-nav">
            <el-button link size="small" @click="shiftDutyMonth(-1)" title="上个月">‹</el-button>
            <b>{{ dutyYear }}年{{ dutyMonth }}月</b>
            <el-button link size="small" @click="shiftDutyMonth(1)" title="下个月">›</el-button>
            <el-button link type="primary" size="small" @click="gotoDutyToday">今天</el-button>
          </span>
        </div>
        <div class="duty-weekbar">
          <span v-for="w in dutyWeekHeads" :key="w">{{ w }}</span>
        </div>
        <div class="duty-grid">
          <div v-for="(c, idx) in dutyCells" :key="idx" class="duty-cell"
            :class="{ 'is-blank': !c.date, 'is-past': c.isPast, 'is-today': c.isToday, 'is-selected': c.isSelected, 'has-duty': c.cells?.length }"
            @click="c.date && openDutyDay(c)">
            <template v-if="c.date">
              <span class="duty-num">{{ c.day }}<em v-if="c.isToday">今</em></span>
              <span v-if="c.cells?.length" class="duty-count">{{ c.cells.length }}人</span>
            </template>
          </div>
        </div>
      </div>

      <div class="qt-card pc-card">
        <div class="pc-title"><QtIcon name="list" :size="16" /> 备忘录 <el-button size="small" type="primary" plain @click="openMemo()">新增</el-button></div>
        <div v-for="m in memos.slice(0, 3)" :key="m.id" class="memo-row" :class="{ pinned: m.is_pinned }">
          <div class="memo-title"><el-tag v-if="m.is_pinned" size="small" type="warning">置顶</el-tag><b>{{ m.title }}</b><span class="memo-content" :title="m.content"> — {{ m.content }}</span></div>
          <div class="memo-foot"><span class="muted">{{ m.updated_at }}</span><span><a class="qt-link" @click="openMemoDetail(m)">详情</a><a class="qt-link" @click="openMemo(m)">编辑</a><a class="qt-link danger" @click="removeMemo(m)">删除</a></span></div>
        </div>
        <div v-if="!memos.length" class="muted pc-empty">暂无备忘录</div>
        <el-button v-if="memos.length > 3" link type="primary" @click="memoDialog = true">查看全部</el-button>
      </div>

      <div class="qt-card pc-card">
        <div class="pc-title"><QtIcon name="list" :size="16" /> 工作照片 <el-button size="small" type="primary" plain @click="openSummary()">上传</el-button></div>
        <div v-for="s in summaries.slice(0, 3)" :key="s.id" class="summary-row">
          <div class="summary-main">
            <div class="summary-name"><QtIcon name="list" :size="15" /><span :title="s.title">{{ s.title }}</span></div>
            <div class="summary-file">{{ s.attachment?.original_name || '未上传附件' }}</div>
          </div>
          <div class="summary-meta">
            <span v-if="isAdmin">{{ s.user_name || '—' }}</span>
            <span>{{ s.photo_type_label || '未分类' }}</span>
            <span>{{ s.photos?.length || 0 }} 张照片</span>
          </div>
          <div class="summary-actions">
            <a class="qt-link" @click="openSummaryDetail(s)">详情</a>
            <a class="qt-link" @click="openSummary(s)">编辑</a>
            <a class="qt-link danger" @click="removeSummary(s)">删除</a>
          </div>
        </div>
        <div v-if="!summaries.length" class="muted pc-empty">暂无工作照片</div>
        <el-button v-if="summaries.length > 3" link type="primary" @click="summaryDialog = true">查看全部</el-button>
      </div>
    </div>

    <el-dialog v-model="memoForm.visible" :title="memoForm.id ? '编辑备忘录' : '新增备忘录'" width="560px" :close-on-click-modal="false">
      <el-form ref="memoRef" :model="memoForm" :rules="memoRules" label-width="80px">
        <el-form-item label="标题" prop="title"><el-input v-model.trim="memoForm.title" maxlength="100" show-word-limit /></el-form-item>
        <el-form-item label="内容" prop="content"><el-input v-model="memoForm.content" type="textarea" :rows="6" maxlength="5000" show-word-limit /></el-form-item>
        <el-form-item label="置顶"><el-switch v-model="memoForm.is_pinned" /></el-form-item>
      </el-form>
      <template #footer><el-button @click="memoForm.visible = false">取消</el-button><el-button type="primary" :loading="saving" @click="saveMemo">保存</el-button></template>
    </el-dialog>

    <el-dialog v-model="memoDetailVisible" title="备忘录详情" width="560px">
      <div class="memo-detail-title"><el-tag v-if="currentMemo.is_pinned" size="small" type="warning">置顶</el-tag><b>{{ currentMemo.title }}</b></div>
      <div class="memo-detail-content">{{ currentMemo.content }}</div>
      <div class="muted memo-detail-time">更新时间：{{ currentMemo.updated_at }}</div>
      <template #footer><el-button type="primary" @click="memoDetailVisible = false">关闭</el-button></template>
    </el-dialog>

    <el-dialog v-model="memoDialog" title="全部备忘录" width="680px">
      <div v-for="m in memos" :key="m.id" class="memo-row"><div class="memo-title"><el-tag v-if="m.is_pinned" size="small" type="warning">置顶</el-tag><b>{{ m.title }}</b><span class="memo-content" :title="m.content"> — {{ m.content }}</span></div><div class="memo-foot"><span class="muted">{{ m.updated_at }}</span><span><a class="qt-link" @click="openMemoDetail(m); memoDialog = false">详情</a><a class="qt-link" @click="openMemo(m); memoDialog = false">编辑</a><a class="qt-link danger" @click="removeMemo(m)">删除</a></span></div></div>
    </el-dialog>

    <el-dialog v-model="summaryForm.visible" :title="summaryForm.id ? '编辑工作照片' : '上传工作照片'" width="640px" :close-on-click-modal="false">
      <el-form ref="summaryRef" :model="summaryForm" :rules="summaryRules" label-position="top">
        <el-form-item label="标题" prop="title"><el-input v-model.trim="summaryForm.title" maxlength="100" show-word-limit placeholder="请输入标题" /></el-form-item>
        <el-form-item label="照片类型">
          <el-select v-model="summaryForm.photo_type" clearable placeholder="选填，整组照片统一类型" style="width:100%">
            <el-option v-for="t in photoTypes" :key="t.value" :label="t.label" :value="t.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="照片">
          <el-upload class="summary-uploader" drag multiple :auto-upload="false" :show-file-list="false" accept=".jpg,.jpeg,.png,.webp" :on-change="onPhotos">
            <div class="summary-upload-icon"><QtIcon name="list" :size="30" /></div>
            <div class="summary-upload-main">可多选照片，或<em>点击选择照片</em></div>
            <div class="summary-upload-tip">支持 JPG / PNG / WebP，单张不超过 10MB，最多 20 张</div>
          </el-upload>
          <div v-if="summaryForm.existing_photos?.length || summaryForm.photos.length" class="summary-photo-grid">
            <div v-for="p in summaryForm.existing_photos" :key="'saved-' + p.id" class="summary-photo-tile">
              <img :src="photoUrl(summaryForm.id, p.id)" :alt="p.original_name" :title="p.original_name" @click="previewPhoto(summaryForm.id, p.id)" />
              <el-button link type="danger" :title="'移除 ' + p.original_name" @click="summaryForm.existing_photos = summaryForm.existing_photos.filter(x => x.id !== p.id)">移除</el-button>
            </div>
            <div v-for="(p, index) in summaryForm.photos" :key="'new-' + index" class="summary-photo-tile">
              <img :src="localPhotoUrl(p)" :alt="p.name" :title="p.name" @click="previewLocalPhoto(p)" />
              <el-button link type="danger" :title="'移除 ' + p.name" @click="summaryForm.photos.splice(index, 1)">移除</el-button>
            </div>
          </div>
          <div v-if="summaryForm.existing_photos?.length || summaryForm.photos.length" class="summary-photo-count">共 {{ summaryForm.existing_photos.length + summaryForm.photos.length }} 张，点击图片可预览</div>
        </el-form-item>
        <el-form-item label="附件文件">
          <el-upload class="summary-uploader" drag :auto-upload="false" :show-file-list="false" accept=".pdf,.doc,.docx" :on-change="onFile">
            <div class="summary-upload-icon"><QtIcon name="list" :size="30" /></div>
            <div class="summary-upload-main">将文件拖到此处，或<em>点击上传</em></div>
            <div class="summary-upload-tip">支持 PDF / Word，单个文件不超过 10MB</div>
            <div v-if="summaryForm.file_name" class="summary-upload-selected">已选择：{{ summaryForm.file_name }}</div>
          </el-upload>
        </el-form-item>
      </el-form>
      <template #footer><el-button @click="summaryForm.visible = false">取消</el-button><el-button type="primary" :loading="saving" @click="saveSummary">{{ summaryForm.id ? '保存' : '上传' }}</el-button></template>
    </el-dialog>

    <el-dialog v-model="summaryDialog" title="全部工作照片" width="900px">
      <el-table :data="summaries" style="width:100%"><el-table-column label="标题" min-width="180"><template #default="{row}">{{ row.title }}</template></el-table-column><el-table-column v-if="isAdmin" label="所属人" min-width="90"><template #default="{row}">{{ row.user_name || '—' }}</template></el-table-column><el-table-column label="附件文件" min-width="160"><template #default="{row}">{{ row.attachment?.original_name || '—' }}</template></el-table-column><el-table-column label="照片类型" min-width="110"><template #default="{row}">{{ row.photo_type_label || '—' }}</template></el-table-column><el-table-column label="照片" min-width="80"><template #default="{row}">{{ row.photos?.length || 0 }} 张</template></el-table-column><el-table-column label="操作" width="220" fixed="right"><template #default="{row}"><div class="row-actions"><a class="qt-link" @click="fileAction(row, false)">下载</a><a class="qt-link" @click="openSummaryDetail(row); summaryDialog=false">详情</a><a class="qt-link" @click="openSummary(row); summaryDialog=false">编辑</a><a class="qt-link danger" @click="removeSummary(row)">删除</a></div></template></el-table-column></el-table>
    </el-dialog>

    <el-dialog v-model="summaryDetailVisible" title="工作照片详情" width="680px">
      <div class="summary-detail-title">{{ currentSummary.title || '工作照片详情' }}</div>
      <el-descriptions :column="1" border>
        <el-descriptions-item v-if="isAdmin" label="所属人">{{ currentSummary.user_name || '—' }}</el-descriptions-item>
        <el-descriptions-item label="附件文件">
          <span>{{ currentSummary.attachment?.original_name || '未上传附件' }}</span>
          <el-button v-if="currentSummary.attachment_id" link type="primary" @click="fileAction(currentSummary, false)">预览/下载</el-button>
        </el-descriptions-item>
        <el-descriptions-item label="照片类型">{{ currentSummary.photo_type_label || '未分类' }}</el-descriptions-item>
        <el-descriptions-item label="照片数量">{{ currentSummary.photos?.length || 0 }} 张</el-descriptions-item>
      </el-descriptions>
      <div v-if="currentSummary.photos?.length" class="summary-photo-thumbs summary-detail-photos">
        <button v-for="p in currentSummary.photos" :key="p.id" type="button" class="summary-photo-thumb" :title="p.original_name" @click="previewPhoto(currentSummary.id, p.id)">
          <img :src="photoUrl(currentSummary.id, p.id)" :alt="p.original_name" loading="lazy" />
        </button>
      </div>
      <template #footer><el-button type="primary" @click="summaryDetailVisible = false">关闭</el-button></template>
    </el-dialog>

    <!-- 当日值班详情 -->
    <el-dialog v-model="dutyDayVisible" :title="dutyDayTitle" width="480px">
      <div v-if="dutyDayCells.length" class="duty-detail-list">
        <div v-for="c in dutyDayCells" :key="c.id" class="duty-detail-row">
          <b>{{ c.username || '—' }}</b>
          <span>{{ c.shift_name || '—' }}</span>
        </div>
      </div>
      <div v-else class="muted pc-empty">当日无排班</div>
      <template #footer><el-button type="primary" @click="dutyDayVisible = false">关闭</el-button></template>
    </el-dialog>

  </section>
</template>

<script setup>
import { computed, onMounted, reactive, ref, onActivated} from 'vue';
import dayjs from 'dayjs';
import { ElMessage, ElMessageBox } from 'element-plus';
import QtIcon from '../components/QtIcon.vue';
import http from '../api';
import { useAuthStore } from '../stores/auth';

const auth = useAuthStore();
const isAdmin = computed(() => !!auth.user?.is_admin);
const center = ref({ work: {} });

// 值班日历（全员只读当月排班，点日期看当天详情）
const dutyWeekHeads = ['一', '二', '三', '四', '五', '六', '日'];
const dutyYear = ref(dayjs().year()), dutyMonth = ref(dayjs().month() + 1);
const dutyDays = ref([]);
const dutyDayVisible = ref(false), dutyDayTitle = ref(''), dutyDayCells = ref([]);
const dutyCells = computed(() => {
    const prefix = `${dutyYear.value}-${String(dutyMonth.value).padStart(2, '0')}`;
    const first = dayjs(`${prefix}-01`);
    const blanks = (first.day() + 6) % 7; // 周一为一周首列
    const map = new Map((dutyDays.value || []).map((d) => [d.date, d.cells]));
    const todayStr = dayjs().format('YYYY-MM-DD');
    const cells = [];
    for (let i = 0; i < blanks; i++) cells.push({ date: null });
    for (let d = 1; d <= first.daysInMonth(); d++) {
        const dateStr = `${prefix}-${String(d).padStart(2, '0')}`;
        cells.push({
            date: dateStr,
            day: d,
            cells: map.get(dateStr) || [],
            isToday: dateStr === todayStr,
            isSelected: dateStr === todayStr,
            isPast: dayjs(dateStr).isBefore(dayjs(), 'day'),
        });
    }
    return cells;
});
async function loadDutyCalendar() {
    const res = await http.get(`/me/duty-calendar?year=${dutyYear.value}&month=${dutyMonth.value}`);
    if (res.code === 0) dutyDays.value = res.data?.days || [];
}
function shiftDutyMonth(delta) {
    const next = dayjs(`${dutyYear.value}-${String(dutyMonth.value).padStart(2, '0')}-01`).add(delta, 'month');
    dutyYear.value = next.year();
    dutyMonth.value = next.month() + 1;
    loadDutyCalendar();
}
function gotoDutyToday() {
    dutyYear.value = dayjs().year();
    dutyMonth.value = dayjs().month() + 1;
    loadDutyCalendar();
}
function openDutyDay(c) {
    dutyDayTitle.value = `${c.date} 值班详情（共 ${c.cells.length} 人）`;
    dutyDayCells.value = c.cells;
    dutyDayVisible.value = true;
}

const memos = ref([]), summaries = ref([]), saving = ref(false);
const memoDialog = ref(false), summaryDialog = ref(false);
const memoDetailVisible = ref(false), currentMemo = ref({});
const summaryDetailVisible = ref(false), currentSummary = ref({});
const emptyMemo = () => ({ id: null, title: '', content: '', is_pinned: false });
const memoForm = reactive({ visible: false, ...emptyMemo() });
const memoRef = ref(), summaryRef = ref();
const memoRules = { title: [{ required: true, message: '请输入标题', trigger: 'blur' }], content: [{ required: true, message: '请输入内容', trigger: 'blur' }] };
const photoTypes = [
  { value: 'work', label: '工作照片' },
  { value: 'meeting', label: '参会照片' },
  { value: 'training', label: '培训照片' },
];
const emptySummary = () => ({ id: null, title: '', file: null, file_name: '', photo_type: '', photos: [], existing_photos: [], original_photo_ids: [] });
const summaryForm = reactive({ visible: false, ...emptySummary() });
const summaryRules = { title: [{ required: true, message: '请输入标题', trigger: 'blur' }] };

async function loadAll() {
  const [c, m, s] = await Promise.all([
    http.get('/me/center'), http.get('/me/memos?pageSize=100'),
    http.get(`/me/summaries?pageSize=${isAdmin.value ? 200 : 100}`),
  ]);
  if (c.code === 0) center.value = c.data;
  if (m.code === 0) memos.value = m.data.list || m.data.data || [];
  if (s.code === 0) summaries.value = s.data.list || s.data.data || [];
  await loadDutyCalendar();
}
function openMemo(m = null) { Object.assign(memoForm, emptyMemo(), m ? { ...m } : {}, { visible: true }); }
function openMemoDetail(m) { currentMemo.value = { ...m }; memoDetailVisible.value = true; }
async function saveMemo() {
  if (!await memoRef.value?.validate().catch(() => false)) return;
  saving.value = true;
  try { const res = memoForm.id ? await http.put(`/me/memos/${memoForm.id}`, memoForm) : await http.post('/me/memos', memoForm); if (res.code === 0) { ElMessage.success('已保存'); memoForm.visible = false; await loadAll(); } } finally { saving.value = false; }
}
async function removeMemo(m) { if (!await ElMessageBox.confirm(`确定删除备忘录“${m.title}”？`, '提示', { type: 'warning' }).then(() => true).catch(() => false)) return; const res = await http.delete(`/me/memos/${m.id}`); if (res.code === 0) { ElMessage.success('已删除'); await loadAll(); } }
function openSummary(s = null) { Object.assign(summaryForm, emptySummary(), s ? { ...s, file: null, file_name: '', photos: [], existing_photos: s.photos || [], original_photo_ids: (s.photos || []).map(p => p.id) } : {}, { visible: true }); }
function openSummaryDetail(s) { currentSummary.value = { ...s }; summaryDetailVisible.value = true; }
function onFile(uploadFile) {
  const file = uploadFile?.raw;
  if (!file) return;
  if (!/\.(pdf|doc|docx)$/i.test(file.name)) return ElMessage.warning('仅支持 PDF / Word 文件');
  if (file.size > 10 * 1024 * 1024) return ElMessage.warning('文件大小不能超过 10MB');
  summaryForm.file = file;
  summaryForm.file_name = file.name;
}
function onPhotos(uploadFile) {
  const file = uploadFile?.raw;
  if (!file) return;
  if (!/\.(jpe?g|png|webp)$/i.test(file.name)) return ElMessage.warning('照片仅支持 JPG / PNG / WebP');
  if (file.size > 10 * 1024 * 1024) return ElMessage.warning('单张照片不能超过 10MB');
  if (summaryForm.existing_photos.length + summaryForm.photos.length >= 20) return ElMessage.warning('一条工作照片最多上传 20 张照片');
  summaryForm.photos.push(file);
}
async function saveSummary() {
  if (!await summaryRef.value?.validate().catch(() => false)) return;
  if (!summaryForm.id && !summaryForm.file && !summaryForm.photos.length) return ElMessage.warning('请选择附件文件或照片');
  saving.value = true;
  try {
    let attachmentId = null;
    if (summaryForm.file) { const fd = new FormData(); fd.append('file', summaryForm.file); const up = await http.post('/me/summaries/upload', fd); if (up.code !== 0) return; attachmentId = up.data.id; }
    let photoIds = summaryForm.existing_photos.map(p => p.id);
    if (summaryForm.photos.length) {
      const fd = new FormData();
      summaryForm.photos.forEach(file => fd.append('files[]', file));
      const up = await http.post('/me/summaries/photos/upload', fd);
      if (up.code !== 0) return;
      photoIds = [...photoIds, ...(up.data || []).map(p => p.id)];
    }
    const photosChanged = !summaryForm.id || summaryForm.photos.length > 0
      || [...photoIds].sort().join(',') !== [...summaryForm.original_photo_ids].sort().join(',');
    const payload = {
      title: summaryForm.title, photo_type: summaryForm.photo_type || null,
      ...(attachmentId ? { attachment_id: attachmentId } : {}),
      ...(photosChanged ? { photo_attachment_ids: photoIds } : {}),
    };
    const res = summaryForm.id ? await http.put(`/me/summaries/${summaryForm.id}`, payload) : await http.post('/me/summaries', payload);
    if (res.code === 0) { ElMessage.success('已保存'); summaryForm.visible = false; await loadAll(); }
  } finally { saving.value = false; }
}
async function removeSummary(s) { if (!await ElMessageBox.confirm(`确定删除工作照片“${s.title}”？`, '提示', { type: 'warning' }).then(() => true).catch(() => false)) return; const res = await http.delete(`/me/summaries/${s.id}`); if (res.code === 0) { ElMessage.success('已删除'); await loadAll(); } }
async function fileAction(s, download) {
  if (!s.attachment_id) return ElMessage.warning('该工作照片没有文件');
  const isPdf = /\.pdf$/i.test(s.attachment?.original_name || '');
  const res = await http.get(`/me/summaries/${s.id}/${download || !isPdf ? 'download' : 'preview'}`, { responseType: 'blob' });
  const url = URL.createObjectURL(res);
  if (!download && isPdf) { window.open(url, '_blank'); setTimeout(() => URL.revokeObjectURL(url), 60000); return; }
  const a = document.createElement('a'); a.href = url; a.download = s.attachment?.original_name || s.title; a.click(); setTimeout(() => URL.revokeObjectURL(url), 1000);
}
function photoUrl(summaryId, attachmentId) { return `/api/me/summaries/${summaryId}/photos/${attachmentId}/preview`; }
const localPhotoUrls = new WeakMap();
function localPhotoUrl(file) {
  if (!localPhotoUrls.has(file)) localPhotoUrls.set(file, URL.createObjectURL(file));
  return localPhotoUrls.get(file);
}
function previewLocalPhoto(file) { window.open(localPhotoUrl(file), '_blank'); }
async function previewPhoto(summaryId, attachmentId) {
  const blob = await http.get(`/me/summaries/${summaryId}/photos/${attachmentId}/preview`, { responseType: 'blob' });
  const url = URL.createObjectURL(blob);
  window.open(url, '_blank');
  setTimeout(() => URL.revokeObjectURL(url), 60000);
}
/** 柱状图高度：以本组最大值为满格，最小值给 4px 保证 0 也能看到柱底 */
function barH(v, max) { return Math.max(4, Math.round((Number(v) || 0) / (max || 1) * 100)) + '%'; }
const maxWorkStat = computed(() => Math.max(1, ...(center.value.work?.statistics || []).map((s) => Number(s.count) || 0)));
const attendanceBars = computed(() => [
  { key: 'late', label: '迟到', count: center.value.attendance?.late || 0 },
  { key: 'early', label: '早退', count: center.value.attendance?.early || 0 },
  { key: 'absent', label: '缺勤', count: center.value.attendance?.absent || 0 },
  { key: 'normal', label: '正常', count: center.value.attendance?.normal || 0 },
]);
const maxAttendance = computed(() => Math.max(1, ...attendanceBars.value.map((a) => Number(a.count) || 0)));

onMounted(loadAll);

// keep-alive 缓存页再次激活时静默刷新数据（首次挂载由 onMounted 加载，跳过避免重复请求）
let _qtActivated = false;
onActivated(() => {
    if (!_qtActivated) { _qtActivated = true; return; }
    loadAll();
});
</script>

<style scoped>
.personal-center { display: flex; flex-direction: column; gap: 16px; padding: 14px 20px 20px; min-height: 100%; }
/* 大屏两行铺满；行高下限 260px 且允许内容撑开，避免矮屏把出勤率等卡片裁切，超出时整页滚动 */
.pc-grid { display: grid; grid-template-columns: minmax(0, 1.5fr) minmax(0, 1fr) minmax(0, 1fr); grid-template-rows: repeat(2, minmax(260px, auto)); gap: 16px; align-items: stretch; flex: 1; min-height: 0; }
.pc-card { min-width: 0; padding: 20px; background: #fff; border: 1px solid var(--border); border-radius: 8px; box-shadow: 0 1px 3px rgba(0, 0, 0, .04); }
.pc-work { grid-row: span 2; display: flex; flex-direction: column; }
.pc-title { display: flex; align-items: center; gap: 7px; font-size: 16px; font-weight: 600; margin-bottom: 20px; padding-bottom: 14px; border-bottom: 1px solid var(--border-light); }
.pc-title .el-button { margin-left: auto; }
/* 五项工作数字 + 柱状图 */
.pc-subtitle { font-size: 12px; font-weight: 600; color: var(--text-main); margin: 4px 0 8px; }
.work-stats { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 8px; }
.work-stat { display: flex; flex-direction: column; align-items: center; gap: 5px; background: #f6f8fa; border-radius: 4px; padding: 13px 3px; }
.work-stat span { font-size: 12px; color: var(--text-muted); white-space: nowrap; }
.work-stat b { font-size: 25px; line-height: 1.2; color: var(--text-main); }
.work-stat b i { font-size: 11px; font-style: normal; font-weight: 400; color: var(--text-muted); margin-left: 1px; }
/* 柱状图（复用 Work.vue 手写 CSS 思路，无需图表库） */
.work-bars { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 10px; flex: 1; min-height: 150px; margin-top: 6px; }
.work-bar-col, .attendance-bar-col { display: flex; flex-direction: column; align-items: center; min-width: 0; }
.work-bar-track, .attendance-bar-track { flex: 1; width: 100%; display: flex; align-items: flex-end; justify-content: center; }
.work-bar, .attendance-bar { width: 60%; max-width: 30px; min-height: 4px; border-radius: 3px 3px 0 0; background: var(--primary); transition: height .3s; }
.work-bar-val, .attendance-bar-val { font-size: 15px; color: var(--text-main); line-height: 1.4; }
.work-bar-label, .attendance-bar-label { font-size: 12px; color: var(--text-muted); white-space: nowrap; }
.summary-photo-thumbs { display: flex; flex-wrap: wrap; gap: 7px; min-width: 0; }
.summary-detail-title { margin-bottom: 16px; font-size: 17px; font-weight: 600; overflow-wrap: anywhere; }
.summary-detail-photos { margin-top: 16px; }
.summary-photo-thumb { width: 52px; height: 52px; padding: 0; overflow: hidden; border: 1px solid var(--border); border-radius: 5px; background: #f6f8fa; cursor: zoom-in; }
.summary-photo-thumb img { width: 100%; height: 100%; object-fit: cover; transition: transform .2s; }
.summary-photo-thumb:hover img { transform: scale(1.08); }
.summary-photo-grid { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 8px; margin-top: 12px; max-height: 190px; overflow-y: auto; padding: 2px; }
.summary-photo-tile { position: relative; min-width: 0; aspect-ratio: 1; overflow: hidden; border: 1px solid var(--border-light); border-radius: 6px; background: #f6f8fa; }
.summary-photo-tile img { width: 100%; height: 100%; object-fit: cover; cursor: zoom-in; }
.summary-photo-tile .el-button { position: absolute; right: 0; bottom: 0; padding: 2px 6px; background: rgba(255, 255, 255, .92); border-radius: 6px 0 0 0; font-size: 11px; }
.summary-photo-count { margin-top: 6px; color: var(--text-muted); font-size: 12px; }
.pc-empty { text-align: center; padding: 26px 0; font-size: 13px; }
.pc-note { font-size: 12px; line-height: 1.6; margin-top: 8px; }
.summary-uploader { width: 100%; }
.summary-uploader :deep(.el-upload-dragger) { padding: 26px 18px; border: 1px dashed var(--border); border-radius: 8px; background: #f8fafc; transition: border-color .2s, background .2s; }
.summary-uploader :deep(.el-upload-dragger:hover) { border-color: var(--primary); background: var(--primary-bg); }
.summary-upload-icon { color: var(--primary); margin-bottom: 10px; }
.summary-upload-main { font-size: 14px; color: var(--text-main); }
.summary-upload-main em { color: var(--primary); font-style: normal; margin-left: 4px; }
.summary-upload-tip { margin-top: 8px; font-size: 12px; color: var(--text-muted); }
.summary-upload-selected { margin-top: 12px; font-size: 12px; color: var(--primary); word-break: break-all; }
.memo-row, .summary-row { min-width: 0; padding: 10px 0; border-bottom: 1px solid var(--border-light); }
.summary-row { display: flex; align-items: center; gap: 10px; width: 100%; box-sizing: border-box; overflow: hidden; }
.summary-main { flex: 1; min-width: 0; }
.summary-meta { display: flex; align-items: center; gap: 8px; flex-shrink: 0; color: var(--text-muted); font-size: 12px; white-space: nowrap; }
.summary-actions { display: flex; align-items: center; gap: 8px; flex-shrink: 0; white-space: nowrap; }
.memo-title, .summary-name { display: flex; align-items: center; gap: 6px; min-width: 0; font-size: 13px; }
.summary-name > svg { flex-shrink: 0; }
.memo-title { min-width: 0; overflow: hidden; white-space: nowrap; }
.memo-title b { flex-shrink: 0; }
.memo-title .el-tag { flex-shrink: 0; }
.memo-content { font-size: 12px; color: var(--text-muted); line-height: 1.6; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.memo-foot { display: flex; align-items: center; justify-content: space-between; gap: 8px; font-size: 12px; }
.memo-foot > span:last-child { display: flex; gap: 10px; flex-shrink: 0; }
.memo-detail-title { display: flex; align-items: center; gap: 8px; font-size: 17px; margin-bottom: 16px; }
.memo-detail-content { white-space: pre-wrap; overflow-wrap: anywhere; line-height: 1.9; color: var(--text-main); }
.memo-detail-time { margin-top: 20px; padding-top: 12px; border-top: 1px solid var(--border-light); font-size: 12px; }
.summary-name span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.summary-file { margin-top: 4px; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 12px; }
.attendance-rates { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
.attendance-rate { display: flex; flex-direction: column; gap: 2px; background: #eef4ff; border-radius: 4px; padding: 10px 12px; min-width: 0; }
.attendance-rate.is-warning { background: #fdf6ec; }
.attendance-rate b { font-size: 24px; line-height: 1.2; color: var(--primary); }
.attendance-rate.is-warning b { color: #e6a23c; }
.attendance-rate .rate-label { font-size: 11px; color: var(--text-muted); line-height: 1.4; }
.attendance-bars { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; height: 104px; margin-top: 4px; }
.attendance-bar.late { background: #e6a23c; }
.attendance-bar.early { background: #f56c6c; }
.attendance-bar.absent { background: #909399; }
.attendance-bar.normal { background: #67c23a; }
.leave-balance { display: flex; justify-content: space-between; border-top: 1px solid var(--border-light); margin-top: 12px; padding-top: 12px; font-size: 13px; }.leave-balance b { color: var(--primary); }
/* 值班日历卡片 */
.pc-calendar { display: flex; flex-direction: column; min-height: 0; }
.duty-nav { display: flex; align-items: center; gap: 2px; margin-left: auto; font-size: 13px; font-weight: 500; white-space: nowrap; }
.duty-nav b { min-width: 80px; text-align: center; font-weight: 600; color: var(--text-main); }
.duty-nav .el-button { margin-left: 0; padding: 3px 5px; }
.duty-weekbar { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 2px; margin-bottom: 4px; }
.duty-weekbar span { text-align: center; font-size: 11px; color: var(--text-muted); padding: 3px 0; }
.duty-grid { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 2px; flex: 1; align-content: start; }
.duty-cell { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 1px; min-height: 32px; padding: 2px 1px; border-radius: 4px; min-width: 0; cursor: pointer; transition: background .15s; }
.duty-cell:not(.is-blank):hover { background: var(--primary-bg); }
.duty-cell.is-blank { cursor: default; }
.duty-cell.is-past { opacity: .45; }
.duty-cell.is-today { background: var(--primary-bg); }
.duty-cell.is-selected { outline: 1px solid var(--primary); }
.duty-num { font-size: 12px; line-height: 1.2; color: var(--text-main); }
.duty-cell.is-today .duty-num { color: var(--primary); font-weight: 600; }
.duty-num em { font-style: normal; font-size: 9px; margin-left: 1px; color: var(--primary); }
.duty-count { font-size: 10px; line-height: 1.2; color: var(--primary); white-space: nowrap; }
.duty-cell.is-past .duty-count { color: var(--text-muted); }
.duty-detail-list { max-height: 55vh; overflow-y: auto; }
.duty-detail-row { display: flex; align-items: center; gap: 10px; padding: 9px 2px; border-bottom: 1px solid var(--border-light); font-size: 13px; }
.duty-detail-row b { min-width: 80px; }
.duty-detail-row span { flex: 1; color: var(--text-muted); }

.row-actions { display: flex; align-items: center; gap: 8px; white-space: nowrap; }
/* 视口 ≤1450px（扣掉 220px 侧边栏后内容区偏窄）改为 2 列，保证每列有足够宽度不被挤压 */
@media (max-width: 1450px) { .pc-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); grid-template-rows: none; grid-auto-rows: minmax(240px, auto); } .pc-work { grid-row: auto; } }
@media (max-width: 760px) { .pc-grid { grid-template-columns: 1fr; } .pc-card { padding: 16px; } }
@media (max-width: 520px) {
  .duty-cell { min-height: 28px; }
  .duty-count { font-size: 9px; }
}
</style>
