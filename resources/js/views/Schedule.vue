<template>
  <div class="qt-page">
    <!-- 工具条 -->
    <div class="qt-filter-bar">
      <div class="qt-filter">
        <span class="qt-filter-label">月份</span>
        <el-date-picker v-model="query.month" type="month" placeholder="选择月份" value-format="YYYY-MM"
          style="width:140px" @change="load" />
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">人员</span>
        <el-select v-model="query.user_id" placeholder="全部" clearable filterable style="width:140px">
          <el-option v-for="u in users" :key="u.id" :label="u.username" :value="u.id" />
        </el-select>
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">班次</span>
        <el-select v-model="query.shift_id" placeholder="全部" clearable style="width:140px">
          <el-option v-for="s in shifts" :key="s.id" :label="s.name" :value="s.id" />
        </el-select>
      </div>
      <el-button type="primary" @click="load"><QtIcon name="search" :size="13" />&nbsp;查询</el-button>
      <el-button v-if="!isStaff" @click="onExport"><QtIcon name="download" :size="13" />&nbsp;导出 Excel</el-button>
      <el-button v-if="!isStaff" @click="openImport">
        <QtIcon name="upload" :size="13" />&nbsp;导入 Excel
      </el-button>
      <el-button style="margin-left:auto;" @click="openHolidayDialog">
        <QtIcon name="calendar" :size="13" />&nbsp;寒暑假
      </el-button>
      <el-button v-if="!isStaff" type="primary" @click="openBatch">
        <QtIcon name="plus" :size="13" />&nbsp;批量排班
      </el-button>
      <el-button v-if="!isStaff" type="primary" @click="openCreate()">
        <QtIcon name="plus" :size="13" />&nbsp;新增排班
      </el-button>
      <el-button v-if="isAdmin" type="primary" @click="openAutoRuleDialog">
        <QtIcon name="calendar" :size="13" />&nbsp;自动排班
      </el-button>
      <span v-if="isStaff" class="staff-hint">排班由管理员统一安排，如需调整请联系管理员</span>
    </div>

    <!-- 日历主视图：点条目编辑、点"+"新增(带入当天日期)、点日期/详情/总人数展开当天全部 -->
    <div class="qt-table-wrap" v-loading="loading">
      <div class="cal-sheet">
        <!-- 纸本月历页头：年份 + 月份 -->
        <div class="cal-title">
          <span class="cal-title-year">{{ monthYear }}</span>
          <span class="cal-title-month">{{ monthLabel }}</span>
          <span class="cal-title-sub">本月排班</span>
        </div>
        <!-- 星期表头：一~五蓝、六橙、日橙红 -->
        <div class="cal-weekbar">
          <span v-for="(w, i) in weekHeads" :key="w.cn" class="cal-wkh"
            :class="i === 5 ? 'is-sat' : (i === 6 ? 'is-sun' : '')">
            <em>{{ w.cn }}</em><i>{{ w.en }}</i>
          </span>
        </div>
        <div class="cal-grid">
          <!-- 1 号前的空位：纯空白格，不显示任何日期与数据 -->
          <div v-for="n in leadingBlanks" :key="'blank-' + n" class="cal-day cal-blank"></div>
          <div v-for="day in calendarDays" :key="day.date" class="cal-day"
            :class="{ 'is-today': day.isToday, 'is-past': day.isPast, 'is-selected': day.isSelected, 'is-holiday': !!day.holiday }">
            <div class="cal-strip" :class="day.dayOfWeek === 0 ? 'is-sun' : (day.dayOfWeek === 6 ? 'is-sat' : 'is-week')">
              <span class="cal-daynum" @click="openDayDetail(day)">{{ String(day.dayOfMonth).padStart(2, '0') }}</span>
              <span v-if="day.isToday" class="cal-today-mark">今</span>
              <span class="cal-strip-right">
                <span v-if="day.cells.length" class="cal-total" @click="openDayDetail(day)" title="当天排班总人数">共 {{ day.cells.length }} 人</span>
                <span v-if="!isStaff" class="cal-add" @click="openCreate(day.date)" title="当天新增排班">+</span>
              </span>
            </div>
            <div class="cal-body">
              <div v-if="day.holiday" class="cal-holiday-tag" :title="day.holiday">{{ day.holiday }}</div>
              <template v-if="day.cells.length">
                <div v-for="cell in day.cells.slice(0, 4)" :key="cell.id" class="cal-cell"
                  @click="isStaff ? openDayDetail(day) : openEdit(cell, day.date)">
                  <span class="cal-name">{{ cell.username }}</span>
                  <span class="cal-shift">{{ cell.shift_name }}</span>
                </div>
                <div v-if="day.cells.length > 4" class="cal-more" @click="openDayDetail(day)">
                  还有 {{ day.cells.length - 4 }} 人 · 详情
                </div>
              </template>
              <div v-if="day.restMembers.length" class="cal-rest" @click="openDayDetail(day)"
                :title="`休息：${day.restMembers.map((u) => u.username).join('、')}`">
                <span class="cal-rest-label">休息</span>
                <span class="cal-rest-names">{{ day.restMembers.map((u) => u.username).join('、') }}</span>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- 当天排班详情弹窗（看全 + 快捷编辑/删除） -->
    <el-dialog v-model="dayDialog.visible" :title="dayDialog.title" width="520px" :close-on-click-modal="false">
      <div v-if="dayDialog.cells.length" class="day-list">
        <div v-for="cell in dayDialog.cells" :key="cell.id" class="day-item">
          <span class="day-name">{{ cell.username }}</span>
          <span class="day-shift">{{ cell.shift_name }}</span>
          <span v-if="!isStaff" class="day-ops">
            <a class="qt-link" @click="openEdit(cell, dayDialog.date)"><QtIcon name="edit" :size="13" /> 编辑</a>
            <a class="qt-link danger" @click="onDelete(cell, dayDialog.date)"><QtIcon name="trash" :size="13" /> 删除</a>
          </span>
        </div>
      </div>
      <div v-if="dayDialog.restMembers.length" class="day-rest-section">
        <div class="day-rest-title">休息人员（{{ dayDialog.restMembers.length }} 人）</div>
        <div class="day-rest-list">
          <span v-for="member in dayDialog.restMembers" :key="member.user_id" class="day-rest-item">
            {{ member.username }}
          </span>
        </div>
      </div>
      <el-empty v-if="!dayDialog.cells.length && !dayDialog.restMembers.length" description="当天暂无排班" />
      <template #footer>
        <el-button @click="dayDialog.visible = false">关 闭</el-button>
        <el-button v-if="!isStaff" type="primary" @click="openCreate(dayDialog.date)">新增排班</el-button>
      </template>
    </el-dialog>

    <!-- 新增/编辑弹窗 -->
    <el-dialog v-model="dialog.visible" :title="dialog.isEdit ? '编辑排班' : '新增排班'"
      width="520px" :close-on-click-modal="false" destroy-on-close>
      <el-form ref="formRef" :model="form" :rules="rules" label-width="100px">
        <el-form-item label="人员" prop="user_id">
          <el-select v-model="form.user_id" placeholder="请选择" style="width:100%" filterable>
            <el-option v-for="u in users" :key="u.id" :label="u.username" :value="u.id" />
          </el-select>
        </el-form-item>
        <el-form-item label="日期" prop="date">
          <el-date-picker v-model="form.date" type="date" placeholder="选择日期" value-format="YYYY-MM-DD" style="width:100%;" />
        </el-form-item>
        <el-form-item label="班次" prop="shift_id">
          <el-select v-model="form.shift_id" placeholder="请选择" style="width:100%">
            <el-option v-for="s in shifts" :key="s.id" :label="s.name" :value="s.id" />
          </el-select>
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button v-if="dialog.isEdit" type="danger" plain style="margin-right:auto;"
          @click="onDeleteFromEdit">删 除</el-button>
        <el-button @click="dialog.visible = false">取 消</el-button>
        <el-button type="primary" :loading="dialog.saving" @click="onSave">保 存</el-button>
      </template>
    </el-dialog>

    <!-- 批量排班弹窗 -->
    <el-dialog v-model="batchDialog.visible" title="批量排班" width="520px" :close-on-click-modal="false" destroy-on-close>
      <el-form ref="batchFormRef" :model="batchForm" :rules="batchRules" label-width="100px">
        <el-form-item label="人员" prop="user_ids">
          <el-select v-model="batchForm.user_ids" multiple placeholder="请选择" style="width:100%" filterable>
            <el-option v-for="u in users" :key="u.id" :label="u.username" :value="u.id" />
          </el-select>
        </el-form-item>
        <el-form-item label="日期范围" prop="dateRange">
          <el-date-picker v-model="batchForm.dateRange" type="daterange" range-separator="至"
            start-placeholder="开始日期" end-placeholder="结束日期" value-format="YYYY-MM-DD"
            style="width:100%" />
        </el-form-item>
        <el-form-item label="班次" prop="shift_id">
          <el-select v-model="batchForm.shift_id" placeholder="请选择" style="width:100%">
            <el-option v-for="s in shifts" :key="s.id" :label="s.name" :value="s.id" />
          </el-select>
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="batchDialog.visible = false">取 消</el-button>
        <el-button type="primary" :loading="batchDialog.saving" @click="onBatchSave">保 存</el-button>
      </template>
    </el-dialog>

    <!-- 导入弹窗 -->
    <el-dialog v-model="importDialog.visible" title="导入排班" width="560px" :close-on-click-modal="false" destroy-on-close>
      <el-alert type="info" :closable="false" show-icon style="margin-bottom:14px;">
        <template #title>
          请先 <a class="qt-link" @click="downloadTemplate">下载导入模板</a>，按模板格式填写后再上传。
        </template>
        <div style="font-size:12px;line-height:1.8;color:#909399;">
          人员名称、日期（YYYY-MM-DD）、班次名称三列必填；同一人同一日期以本次导入为准（覆盖）。
        </div>
      </el-alert>
      <el-upload drag ref="importUploadRef" :auto-upload="false" :limit="1"
        accept=".xlsx,.xls" :on-change="onImportFileChange" :on-remove="onImportFileRemove">
        <div style="padding:16px 0;color:#909399;">
          <QtIcon name="upload" :size="34" style="display:block;margin:0 auto 8px;" />
          <div>将 Excel 文件拖到此处，或点击选择</div>
          <div style="font-size:12px;margin-top:4px;">仅支持 .xlsx / .xls 文件</div>
        </div>
      </el-upload>
      <template #footer>
        <el-button @click="importDialog.visible = false">取 消</el-button>
        <el-button type="primary" :loading="importDialog.saving" :disabled="!importFile" @click="onImport">开始导入</el-button>
      </template>
    </el-dialog>

    <!-- 寒暑假列表弹窗（所有人可查看，管理员可增删改） -->
    <el-dialog v-model="holidayDialog.visible" title="寒暑假" width="680px" :close-on-click-modal="false" destroy-on-close>
      <div class="holiday-toolbar">
        <el-button v-if="!isStaff" type="primary" @click="openHolidayCreate">
          <QtIcon name="plus" :size="13" />&nbsp;添加
        </el-button>
      </div>
      <el-table :data="holidays" v-loading="holidayDialog.loading" border size="small">
        <el-table-column prop="name" label="假期名称" min-width="150" />
        <el-table-column label="时间范围" min-width="240">
          <template #default="{ row }">{{ row.start_date }} ~ {{ row.end_date }}</template>
        </el-table-column>
        <el-table-column v-if="!isStaff" label="操作" width="140">
          <template #default="{ row }">
            <el-button link type="primary" @click="openHolidayEdit(row)">编辑</el-button>
            <el-button link type="danger" @click="onHolidayDelete(row)">删除</el-button>
          </template>
        </el-table-column>
      </el-table>
      <div v-if="!holidays.length && !holidayDialog.loading" class="holiday-empty">暂无寒暑假记录</div>
    </el-dialog>

    <!-- 添加 / 编辑假期弹窗 -->
    <el-dialog v-model="holidayForm.visible" :title="holidayForm.isEdit ? '编辑假期' : '添加假期'"
      width="480px" :close-on-click-modal="false" destroy-on-close>
      <el-form ref="holidayFormRef" :model="holidayForm.data" :rules="holidayRules" label-width="90px">
        <el-form-item label="假期名称" prop="name">
          <el-input v-model.trim="holidayForm.data.name" maxlength="100" placeholder="如：寒假、暑假" />
        </el-form-item>
        <el-form-item label="时间范围" prop="range">
          <el-date-picker v-model="holidayForm.data.range" type="daterange" value-format="YYYY-MM-DD"
            start-placeholder="开始日期" end-placeholder="结束日期" style="width:100%" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="holidayForm.visible = false">取 消</el-button>
        <el-button type="primary" :loading="holidayForm.saving" @click="onHolidaySave">保 存</el-button>
      </template>
    </el-dialog>

    <!-- 自动排班配置页（仅管理员） -->
    <el-dialog v-model="autoRuleForm.visible" width="1120px" top="3vh"
      class="auto-rule-page-dialog" :close-on-click-modal="false" :close-on-press-escape="false"
      destroy-on-close>
      <template #header>
        <div class="auto-page-head">
          <div>
            <h3>{{ autoRuleForm.isEdit ? '编辑自动排班' : '新增自动排班' }}</h3>
            <p>配置长白班轮换与个人循环班，保存后可随时生成或重新生成排班。</p>
          </div>
          <el-tag v-if="autoRuleForm.lastGeneratedAt" type="success" effect="light">
            最近生成：{{ autoRuleForm.lastGeneratedAt }}
          </el-tag>
          <el-tag v-else type="info" effect="light">尚未生成排班</el-tag>
        </div>
      </template>

      <div v-loading="autoRulePageLoading" class="auto-page-body">
        <el-form ref="autoRuleFormRef" :model="autoRuleForm.data" :rules="autoRuleRules" label-position="top">
          <section class="auto-section">
            <div class="auto-section-title">
              <span class="auto-step">01</span>
              <div class="auto-section-heading">
                <strong>长白班设置</strong>
                <span>按自然月轮换，周一至周五执行</span>
              </div>
            </div>
            <div class="auto-grid-3">
              <el-form-item label="长白班班次" prop="long_white_shift_id">
                <el-select v-model="autoRuleForm.data.long_white_shift_id" placeholder="请选择班次" style="width:100%">
                  <el-option v-for="s in shifts" :key="s.id" :label="s.name" :value="s.id" />
                </el-select>
              </el-form-item>
              <el-form-item label="开始日期" prop="start_date">
                <el-date-picker v-model="autoRuleForm.data.start_date" type="date" value-format="YYYY-MM-DD" style="width:100%" />
              </el-form-item>
              <el-form-item label="结束日期" prop="end_date">
                <el-date-picker v-model="autoRuleForm.data.end_date" type="date" value-format="YYYY-MM-DD"
                  style="width:100%" />
              </el-form-item>
            </div>
            <div class="auto-note">首月从开始日至月底，下月 1 日换下一位，之后循环；假期不推迟换人，周末休息。</div>
          </section>

          <section class="auto-section">
            <div class="auto-section-title has-action">
              <div class="auto-section-title-main">
                <span class="auto-step">02</span>
                <div class="auto-section-heading">
                  <strong>人员顺序</strong>
                  <span>按此顺序轮换长白班，可上移或下移</span>
                </div>
              </div>
              <el-select v-model="autoRuleSelectedUser" filterable placeholder="选择并添加人员"
                style="width:220px" @change="addAutoMember">
                <el-option v-for="u in availableAutoUsers" :key="u.id" :label="u.username" :value="u.id" />
              </el-select>
            </div>
            <div class="auto-member-order">
              <div v-for="(m, idx) in autoRuleForm.data.members" :key="m.user_id" class="auto-member-row">
                <span class="auto-member-index">{{ idx + 1 }}</span>
                <span class="auto-member-name">{{ userName(m.user_id) }}</span>
                <div class="auto-member-actions">
                  <el-button link type="primary" :disabled="idx === 0" @click="moveAutoMember(idx, -1)">上移</el-button>
                  <el-button link type="primary" :disabled="idx === autoRuleForm.data.members.length - 1" @click="moveAutoMember(idx, 1)">下移</el-button>
                  <el-button link type="danger" @click="removeAutoMember(idx)">移除</el-button>
                </div>
              </div>
              <el-empty v-if="!autoRuleForm.data.members.length" description="请先添加参与自动排班的人员" :image-size="70" />
            </div>
          </section>

          <section class="auto-section">
            <div class="auto-section-title">
              <span class="auto-step">03</span>
              <div class="auto-section-heading">
                <strong>循环班设置</strong>
                <span>每个人独立周期，无结束时间</span>
              </div>
            </div>
            <div class="auto-note auto-note-top">从长白班开始日期起算；人员顺序不影响循环班。假期暂停周期，结束后顺延；长白班当天覆盖循环班。</div>
            <div v-for="m in autoRuleForm.data.members" :key="m.user_id" class="auto-cycle-person">
              <div class="auto-cycle-hd">
                <span class="auto-cycle-name">{{ userName(m.user_id) }}</span>
                <span class="auto-muted">独立周期</span>
              </div>
              <div class="auto-cycle-row">
                <div v-for="(shiftId, idx) in m.cycle" :key="idx" class="auto-cycle-item">
                  <span class="auto-cycle-day">第 {{ idx + 1 }} 天</span>
                  <el-select v-model="m.cycle[idx]" size="small" style="width:120px">
                    <el-option v-for="s in shifts" :key="s.id" :label="s.name" :value="s.id" />
                    <el-option label="休息" value="rest" />
                  </el-select>
                  <el-button link type="danger" :disabled="m.cycle.length <= 1" @click="removeCycleDay(m, idx)">删除</el-button>
                </div>
                <el-button size="small" plain @click="addCycleDay(m)">＋ 增加一天</el-button>
              </div>
            </div>
            <div v-if="!autoRuleForm.data.members.length" class="auto-inline-empty">添加人员后，在这里配置循环班。</div>
          </section>

          <section class="auto-generate-panel">
            <div class="auto-generate-copy">
              <strong>生成排班</strong>
              <span>生成范围为长白班开始日期至结束日期。点击生成时会先保存当前配置，再替换本规则旧自动排班；手动排班和其他规则数据会保留。</span>
            </div>
          </section>
        </el-form>
      </div>

      <template #footer>
        <el-button v-if="autoRuleForm.isEdit" type="danger" plain :disabled="autoRuleForm.saving"
          style="margin-right:auto" @click="onAutoRuleDelete">删除规则</el-button>
        <el-button :disabled="autoRuleForm.saving" @click="autoRuleForm.visible = false">取 消</el-button>
        <el-button type="primary" plain :loading="autoRuleForm.saving" @click="onAutoRuleSave">保存规则</el-button>
        <el-button type="primary" :loading="autoRuleForm.saving" @click="onAutoRuleGenerate">
          <QtIcon name="calendar" :size="13" />&nbsp;生成排班
        </el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup>
import { onMounted, reactive, ref, computed, onActivated} from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { scheduleApi } from '../api/schedule';
import { shiftApi } from '../api/shift';
import http from '../api';
import { useAuthStore } from '../stores/auth';
import QtIcon from '../components/QtIcon.vue';
import dayjs from 'dayjs';

const auth = useAuthStore();
// 所有角色均可查看全部排班；工作人员为只读视角，不出现排班操作按钮
const isStaff = computed(() => auth.user?.identity === 'staff');
const isAdmin = computed(() => auth.user?.identity === 'admin');

const loading = ref(false);
const users = ref([]);
const shifts = ref([]);
const days = ref([]);
const query = reactive({ month: dayjs().format('YYYY-MM'), user_id: '', shift_id: '' });

// 日历格子：当月每天 + 按人员/班次筛选后的排班条目
const calendarDays = computed(() => {
    if (!query.month) return [];
    const daysInMonth = dayjs(`${query.month}-01`).daysInMonth();
    const map = new Map((days.value || []).map((d) => [d.date, d]));
    const result = [];
    for (let d = 1; d <= daysInMonth; d++) {
        const dateStr = `${query.month}-${String(d).padStart(2, '0')}`;
        const raw = map.get(dateStr) || {};
        const cells = (raw.cells || []).filter((c) =>
            (!query.user_id || c.user_id === query.user_id) &&
            (!query.shift_id || c.shift_id === query.shift_id)
        );
        const restMembers = (raw.rest_members || []).filter((member) =>
            !query.user_id || member.user_id === query.user_id
        );
        const isToday = dayjs(dateStr).isSame(dayjs(), 'day');
        result.push({
            date: dateStr,
            dayOfMonth: d,
            dayOfWeek: dayjs(dateStr).day(),
            weekday: ['周日', '周一', '周二', '周三', '周四', '周五', '周六'][dayjs(dateStr).day()],
            isWeekend: [0, 6].includes(dayjs(dateStr).day()),
            isToday,
            isPast: dayjs(dateStr).isBefore(dayjs(), 'day'),
            isSelected: isToday, // 当前日期默认选中
            holiday: raw.holiday || null, // 所属假期（仅日历标注，不过滤手动排班）
            cells,
            restMembers,
        });
    }
    return result;
});

// 纸本月历表头：周一开头（与纸质月历一致）
const weekHeads = [
    { cn: '一', en: 'Mon' }, { cn: '二', en: 'Tue' }, { cn: '三', en: 'Wed' },
    { cn: '四', en: 'Thu' }, { cn: '五', en: 'Fri' }, { cn: '六', en: 'Sat' }, { cn: '日', en: 'Sun' },
];
// 1 号前面的空位数量：周一为第一列时 (day() + 6) % 7
const leadingBlanks = computed(() => {
    if (!query.month) return 0;
    return (dayjs(`${query.month}-01`).day() + 6) % 7;
});
const monthYear = computed(() => (query.month || '').slice(0, 4));
const monthLabel = computed(() => {
    const m = Number((query.month || '').slice(5, 7));
    return m ? `${m}月` : '';
});

async function load() {
    if (!query.month) return;
    loading.value = true;
    try {
        const [year, mon] = query.month.split('-').map(Number);
        const res = await scheduleApi.calendar({ year, month: mon });
        days.value = res.data.days || [];
    } finally {
        loading.value = false;
    }
}

// ===== 寒暑假 =====
const holidays = ref([]);
const holidayDialog = reactive({ visible: false, loading: false });
const holidayForm = reactive({ visible: false, isEdit: false, editId: null, saving: false, data: { name: '', range: [] } });
const holidayFormRef = ref();
const holidayRules = {
    name: [{ required: true, message: '请输入假期名称', trigger: 'blur' }],
    range: [{ required: true, type: 'array', len: 2, message: '请选择开始和结束日期', trigger: 'change' }],
};

async function loadHolidays() {
    holidayDialog.loading = true;
    try {
        const res = await http.get('/holidays');
        holidays.value = res.data || [];
    } finally {
        holidayDialog.loading = false;
    }
}

function openHolidayDialog() {
    holidayDialog.visible = true;
    loadHolidays();
}

function openHolidayCreate() {
    holidayForm.isEdit = false;
    holidayForm.editId = null;
    Object.assign(holidayForm.data, { name: '', range: [] });
    holidayForm.visible = true;
}

function openHolidayEdit(row) {
    holidayForm.isEdit = true;
    holidayForm.editId = row.id;
    Object.assign(holidayForm.data, { name: row.name, range: [row.start_date, row.end_date] });
    holidayForm.visible = true;
}

async function onHolidaySave() {
    await holidayFormRef.value.validate();
    const [start_date, end_date] = holidayForm.data.range || [];
    holidayForm.saving = true;
    try {
        const payload = { name: holidayForm.data.name, start_date, end_date };
        if (holidayForm.isEdit) {
            await http.put(`/holidays/${holidayForm.editId}`, payload);
        } else {
            await http.post('/holidays', payload);
        }
        ElMessage.success('已保存');
        holidayForm.visible = false;
        await Promise.all([loadHolidays(), load()]);
    } finally {
        holidayForm.saving = false;
    }
}

async function onHolidayDelete(row) {
    await ElMessageBox.confirm(`确定删除假期「${row.name}」吗？`, '提示', { type: 'warning' });
    await http.delete(`/holidays/${row.id}`);
    ElMessage.success('已删除');
    await Promise.all([loadHolidays(), load()]);
}

// ===== 自动排班 =====
const autoRules = ref([]);
const autoRuleSelectedUser = ref(null);
const autoRulePageLoading = ref(false);
const autoRuleForm = reactive({
    visible: false, isEdit: false, editId: null, saving: false,
    lastGeneratedAt: '',
    data: { long_white_shift_id: null, start_date: '', end_date: '', members: [] },
});
const autoRuleFormRef = ref();
const autoRuleRules = {
    long_white_shift_id: [{ required: true, message: '请选择长白班班次', trigger: 'change' }],
    start_date: [{ required: true, message: '请选择开始日期', trigger: 'change' }],
    end_date: [{ required: true, message: '请选择结束日期', trigger: 'change' }],
    members: [{ required: true, type: 'array', min: 1, message: '请至少添加一名人员', trigger: 'change' }],
};

const availableAutoUsers = computed(() => {
    const selected = new Set(autoRuleForm.data.members.map(m => m.user_id));
    return users.value.filter(u => !selected.has(u.id));
});

function userName(userId) {
    return users.value.find(u => u.id === userId)?.username || `用户${userId}`;
}

async function loadAutoRules() {
    autoRulePageLoading.value = true;
    try {
        const res = await scheduleApi.autoRules();
        autoRules.value = res.data || [];
        return autoRules.value;
    } finally {
        autoRulePageLoading.value = false;
    }
}

async function openAutoRuleDialog() {
    autoRuleForm.visible = true;
    const rows = await loadAutoRules();
    if (rows.length) {
        openAutoRuleEdit(rows[0]);
    } else {
        openAutoRuleCreate();
    }
}

function openAutoRuleCreate() {
    autoRuleForm.isEdit = false;
    autoRuleForm.editId = null;
    autoRuleForm.lastGeneratedAt = '';
    Object.assign(autoRuleForm.data, { long_white_shift_id: null, start_date: '', end_date: '', members: [] });
    autoRuleSelectedUser.value = null;
    autoRuleForm.visible = true;
}

function openAutoRuleEdit(row) {
    autoRuleForm.isEdit = true;
    autoRuleForm.editId = row.id;
    autoRuleForm.lastGeneratedAt = row.last_generated_at || '';
    Object.assign(autoRuleForm.data, {
        long_white_shift_id: row.long_white_shift_id,
        start_date: row.start_date,
        end_date: row.end_date,
        members: (row.members || []).map(m => ({
            user_id: m.user_id,
            cycle: (m.cycle && m.cycle.length ? m.cycle : ['rest']).map(id => (id === null || id === '' ? 'rest' : id)),
        })),
    });
    autoRuleSelectedUser.value = null;
    autoRuleForm.visible = true;
}

function addAutoMember(userId) {
    if (!userId || autoRuleForm.data.members.some(m => m.user_id === userId)) return;
    autoRuleForm.data.members.push({ user_id: userId, cycle: ['rest'] });
    autoRuleSelectedUser.value = null;
}

function removeAutoMember(index) {
    autoRuleForm.data.members.splice(index, 1);
}

function moveAutoMember(index, direction) {
    const target = index + direction;
    if (target < 0 || target >= autoRuleForm.data.members.length) return;
    const list = autoRuleForm.data.members;
    [list[index], list[target]] = [list[target], list[index]];
}

function addCycleDay(member) {
    member.cycle.push('rest');
}

function removeCycleDay(member, index) {
    if (member.cycle.length <= 1) return;
    member.cycle.splice(index, 1);
}

async function buildAutoRulePayload() {
    const valid = await autoRuleFormRef.value.validate().catch(() => false);
    if (!valid) return null;
    if (!autoRuleForm.data.members.length) {
        ElMessage.warning('请至少添加一名人员');
        return null;
    }
    if (autoRuleForm.data.end_date < autoRuleForm.data.start_date) {
        ElMessage.warning('结束日期不能早于开始日期');
        return null;
    }
    return {
        long_white_shift_id: autoRuleForm.data.long_white_shift_id,
        start_date: autoRuleForm.data.start_date,
        end_date: autoRuleForm.data.end_date,
        members: autoRuleForm.data.members.map(m => ({
            user_id: m.user_id,
            cycle: m.cycle.map(id => (id === 'rest' || id === '' ? null : id)),
        })),
    };
}

async function persistAutoRule(showMessage = true) {
    const payload = await buildAutoRulePayload();
    if (!payload) return null;
    const wasEdit = autoRuleForm.isEdit;
    const res = wasEdit
        ? await scheduleApi.updateAutoRule(autoRuleForm.editId, payload)
        : await scheduleApi.createAutoRule(payload);
    const row = res.data;
    autoRuleForm.isEdit = true;
    autoRuleForm.editId = row.id;
    autoRuleForm.lastGeneratedAt = row.last_generated_at || autoRuleForm.lastGeneratedAt;
    if (showMessage) {
        ElMessage.success(wasEdit ? '规则已更新' : '规则已保存');
    }
    return row;
}

async function onAutoRuleSave() {
    autoRuleForm.saving = true;
    try {
        await persistAutoRule();
    } finally {
        autoRuleForm.saving = false;
    }
}

async function onAutoRuleDelete() {
    try {
        await ElMessageBox.confirm('确定删除该自动排班规则吗？已生成的排班和休息结果会保留。', '提示', { type: 'warning' });
    } catch {
        return;
    }
    autoRuleForm.saving = true;
    try {
        await scheduleApi.deleteAutoRule(autoRuleForm.editId);
        ElMessage.success('规则已删除');
        autoRuleForm.visible = false;
        await load();
    } finally {
        autoRuleForm.saving = false;
    }
}

async function onAutoRuleGenerate() {
    try {
        await ElMessageBox.confirm(
            '将按长白班开始日期至结束日期生成排班和休息结果，并替换本规则已生成的旧结果；手动排班和其他规则数据会保留。是否继续？',
            '生成确认',
            { type: 'warning', confirmButtonText: '确认生成', cancelButtonText: '取消' },
        );
    } catch {
        return;
    }
    autoRuleForm.saving = true;
    try {
        const row = await persistAutoRule(false);
        if (!row) return;
        await scheduleApi.generateAutoRule(row.id, { generate_until: row.end_date });
        ElMessage.success('排班生成完成');
        autoRuleForm.visible = false;
        await load();
    } finally {
        autoRuleForm.saving = false;
    }
}

// 导出用当前月份的起止日期
function monthRange() {
    const start = dayjs(`${query.month}-01`).format('YYYY-MM-DD');
    const end = dayjs(`${query.month}-01`).endOf('month').format('YYYY-MM-DD');
    return [start, end];
}

async function onExport() {
    try {
        const [start_date, end_date] = monthRange();
        const res = await scheduleApi.export({
            start_date,
            end_date,
            user_id: query.user_id || undefined,
            shift_id: query.shift_id || undefined,
        });
        const blob = new Blob([res], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' });
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = `排班导出_${new Date().toISOString().slice(0, 10)}.xlsx`;
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        URL.revokeObjectURL(url);
        ElMessage.success('导出成功');
    } catch {
        ElMessage.error('导出失败，请重试');
    }
}

async function loadOptions() {
    const [userRes, shiftRes] = await Promise.all([
        http.get('/users/options'),
        http.get('/shifts/options'),
    ]);
    users.value = userRes.data || [];
    shifts.value = shiftRes.data || [];
}

// ===== 当天详情 =====
const dayDialog = reactive({ visible: false, date: '', title: '', cells: [], restMembers: [] });
function openDayDetail(day) {
    dayDialog.date = day.date;
    const restCount = day.restMembers.length;
    dayDialog.title = `${day.dayOfMonth} 日排班详情（排班 ${day.cells.length} 人${restCount ? ` · 休息 ${restCount} 人` : ''}）`;
    dayDialog.cells = day.cells;
    dayDialog.restMembers = day.restMembers;
    dayDialog.visible = true;
}

// ===== 新增/编辑弹窗 =====
const formRef = ref();
const dialog = reactive({ visible: false, isEdit: false, saving: false, editId: null });
const form = reactive({ user_id: '', date: '', shift_id: '' });

const rules = {
    user_id: [{ required: true, message: '请选择人员', trigger: 'change' }],
    date: [{ required: true, message: '请选择日期', trigger: 'change' }],
    shift_id: [{ required: true, message: '请选择班次', trigger: 'change' }],
};

function resetForm() {
    Object.assign(form, { user_id: '', date: '', shift_id: '' });
}

function openCreate(date = '') {
    dialog.isEdit = false;
    dialog.editId = null;
    resetForm();
    if (date) form.date = date;
    dialog.visible = true;
}

function openEdit(cell, date) {
    dialog.isEdit = true;
    dialog.editId = cell.id;
    Object.assign(form, { user_id: cell.user_id, date, shift_id: cell.shift_id });
    dialog.visible = true;
}

async function onSave() {
    await formRef.value.validate();
    dialog.saving = true;
    try {
        if (dialog.isEdit) {
            await scheduleApi.update(dialog.editId, form);
            ElMessage.success('已保存');
        } else {
            await scheduleApi.create(form);
            ElMessage.success('已添加');
        }
        dialog.visible = false;
        await load();
        refreshDayDialog();
    } finally {
        dialog.saving = false;
    }
}

async function onDelete(row, date) {
    await ElMessageBox.confirm(`确定删除 ${row.username} ${date} 的排班吗？`, '提示', { type: 'warning' });
    await scheduleApi.destroy(row.id);
    ElMessage.success('已删除');
    await load();
    refreshDayDialog();
}

// 编辑弹窗内的删除：用当前表单数据，删除后关闭编辑弹窗
async function onDeleteFromEdit() {
    const name = users.value.find((u) => u.id === form.user_id)?.username || '';
    try {
        await ElMessageBox.confirm(`确定删除 ${name} ${form.date} 的排班吗？`, '提示', { type: 'warning' });
    } catch {
        return; // 用户取消确认，保持编辑弹窗
    }
    await scheduleApi.destroy(dialog.editId);
    ElMessage.success('已删除');
    dialog.visible = false;
    await load();
    refreshDayDialog();
}

// 详情弹窗打开时，编辑/删除后同步刷新它的数据
function refreshDayDialog() {
    if (!dayDialog.visible || !dayDialog.date) return;
    const hit = days.value.find((d) => d.date === dayDialog.date);
    dayDialog.cells = ((hit?.cells || []).filter((c) =>
        (!query.user_id || c.user_id === query.user_id) &&
        (!query.shift_id || c.shift_id === query.shift_id)
    ));
    dayDialog.restMembers = (hit?.rest_members || []).filter((member) =>
        !query.user_id || member.user_id === query.user_id
    );
    const restCount = dayDialog.restMembers.length;
    dayDialog.title = `${Number(dayDialog.date.slice(-2))} 日排班详情（排班 ${dayDialog.cells.length} 人${restCount ? ` · 休息 ${restCount} 人` : ''}）`;
}

const batchFormRef = ref();
const batchDialog = reactive({ visible: false, saving: false });
const batchForm = reactive({ user_ids: [], dateRange: [], shift_id: '' });

const batchRules = {
    user_ids: [{ required: true, message: '请选择人员', trigger: 'change', type: 'array' }],
    dateRange: [{ required: true, message: '请选择日期范围', trigger: 'change', type: 'array' }],
    shift_id: [{ required: true, message: '请选择班次', trigger: 'change' }],
};

function openBatch() {
    Object.assign(batchForm, { user_ids: [], dateRange: [], shift_id: '' });
    batchDialog.visible = true;
}

async function onBatchSave() {
    await batchFormRef.value.validate();
    batchDialog.saving = true;
    try {
        const res = await scheduleApi.batch({
            user_ids: batchForm.user_ids,
            start_date: batchForm.dateRange[0],
            end_date: batchForm.dateRange[1],
            shift_id: batchForm.shift_id,
        });
        ElMessage.success(`新增 ${res.data.created} 条，跳过 ${res.data.skipped} 条`);
        batchDialog.visible = false;
        load();
    } finally {
        batchDialog.saving = false;
    }
}

// ===== Excel 导入 =====
const importUploadRef = ref();
const importFile = ref(null);
const importDialog = reactive({ visible: false, saving: false });

async function downloadTemplate() {
    try {
        const res = await scheduleApi.template();
        const blob = new Blob([res], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' });
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = '排班导入模板.xlsx';
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        URL.revokeObjectURL(url);
    } catch {
        ElMessage.error('模板下载失败，请重试');
    }
}

function openImport() {
    importFile.value = null;
    importDialog.visible = true;
}

function onImportFileChange(file) {
    importFile.value = file.raw || null;
}

function onImportFileRemove() {
    importFile.value = null;
}

async function onImport() {
    if (!importFile.value) return;
    importDialog.saving = true;
    try {
        const formData = new FormData();
        formData.append('file', importFile.value);
        const res = await scheduleApi.importExcel(formData);
        const { created, updated, failed, errors } = res.data;
        let msg = `新增 ${created} 条，覆盖 ${updated} 条`;
        if (failed > 0) {
            msg += `，失败 ${failed} 条`;
        }
        if (failed > 0) {
            ElMessageBox.alert(
                (errors || []).map((e) => `<div>${e}</div>`).join('') + (failed > (errors || []).length ? `<div>……其余 ${failed - errors.length} 条略</div>` : ''),
                msg,
                { dangerouslyUseHTMLString: true, type: 'warning' }
            );
        } else {
            ElMessage.success(msg);
            importDialog.visible = false;
        }
        load();
    } finally {
        importDialog.saving = false;
    }
}

onMounted(() => {
    loadOptions();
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
/* ===== 纸本月历外观 ===== */
.cal-sheet {
    flex: 1;
    margin: -14px -18px;
    padding-bottom: 14px;
    border-radius: 6px;
    background: #edf4fa;
    overflow: auto;
}

.cal-title {
    display: flex;
    align-items: baseline;
    gap: 10px;
    padding: 14px 20px 10px;
    background: linear-gradient(180deg, #dbeaf7 0%, #edf4fa 100%);
}

.cal-title-year {
    font-size: 24px;
    font-weight: 700;
    letter-spacing: 2px;
    color: #b3ccdf;
}

.cal-title-month {
    font-size: 26px;
    font-weight: 700;
    letter-spacing: 1px;
    color: #1f5f9e;
}

.cal-title-sub {
    font-size: 12px;
    color: #8aa6bd;
    margin-left: 2px;
}

.cal-weekbar {
    display: grid;
    grid-template-columns: repeat(7, 1fr);
    gap: 8px;
    padding: 0 12px 8px;
}

.cal-wkh {
    display: flex;
    align-items: baseline;
    gap: 4px;
    background: #2e75b6;
    color: #fff;
    font-size: 12px;
    padding: 4px 8px;
    border-radius: 3px;
}

.cal-wkh em {
    font-style: normal;
    font-weight: 600;
}

.cal-wkh i {
    font-style: normal;
    font-size: 10px;
    opacity: .8;
}

.cal-wkh.is-sat {
    background: #e07b52;
}

.cal-wkh.is-sun {
    background: #e07b52;
}

.cal-grid {
    display: grid;
    grid-template-columns: repeat(7, 1fr);
    gap: 8px;
    padding: 0 12px;
    align-items: stretch;
}

.cal-day {
    display: flex;
    flex-direction: column;
    min-height: 130px;
    background: #fff;
    border: 1px solid #cfe0ef;
    border-radius: 3px;
    overflow: hidden;
}

/* 1 号前的空位：纯空白，不放任何日期/数据 */
.cal-day.cal-blank {
    background: transparent;
    border: 1px dashed #dbe7f2;
}

/* 今天：默认选中态 */
.cal-day.is-today,
.cal-day.is-selected {
    border-color: #2e75b6;
    box-shadow: 0 0 0 2px rgba(46, 117, 182, .25);
}

/* 已过去的日期整体置灰，仍可点开查看历史排班 */
.cal-day.is-past {
    background: #f7f8fa;
    border-color: #e4e7ed;
}
.cal-day.is-past .cal-strip,
.cal-day.is-past .cal-strip.is-sat,
.cal-day.is-past .cal-strip.is-sun {
    background: #c4cad3;
}
.cal-day.is-past .cal-body {
    background-image: none;
    background: #f7f8fa;
    opacity: .55;
}
.cal-day.is-past .cal-cell {
    background: #eef0f3;
}
.cal-day.is-past .cal-cell:hover {
    background: #e4e7ec;
}
.cal-day.is-past .cal-total,
.cal-day.is-past .cal-add {
    color: #f4f6f8;
}

/* 今日标记 */
.cal-today-mark {
    margin-right: auto;
    font-size: 10px;
    font-weight: 600;
    line-height: 16px;
    height: 16px;
    padding: 0 5px;
    border-radius: 8px;
    background: rgba(255, 255, 255, .92);
    color: #2e75b6;
}

/* 日期彩条：工作日蓝 / 周六橙 / 周日橙红 */
.cal-strip {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 6px;
    padding: 3px 8px;
    background: #2e75b6;
    color: #fff;
}

.cal-strip.is-sat {
    background: #e8a33d;
}

/* 周日日期条与周六同色，不用红色 */
.cal-strip.is-sun {
    background: #e8a33d;
}

.cal-daynum {
    font-size: 15px;
    font-weight: 700;
    line-height: 20px;
    letter-spacing: .5px;
    cursor: pointer;
}

.cal-strip-right {
    display: flex;
    align-items: center;
    gap: 6px;
    flex: none;
}

.cal-total {
    font-size: 11px;
    color: #eaf3fb;
    white-space: nowrap;
    cursor: pointer;
}

.cal-total:hover {
    color: #fff;
    text-decoration: underline;
}

.cal-add {
    width: 16px;
    height: 16px;
    line-height: 15px;
    border-radius: 50%;
    background: rgba(255, 255, 255, .24);
    color: #fff;
    font-size: 13px;
    text-align: center;
    cursor: pointer;
}

.cal-add:hover {
    background: rgba(255, 255, 255, .45);
}

/* 条目区：淡蓝横纹，仿纸质月历书写线 */
.cal-body {
    flex: 1;
    padding: 4px 5px 5px;
    background-image: repeating-linear-gradient(180deg, transparent 0, transparent 21px, #eef4fa 21px, #eef4fa 22px);
}

.cal-cell {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    font-size: 12px;
    height: 22px;
    padding: 0 8px;
    border-radius: 3px;
    background: #eaf2fa;
    margin-bottom: 2px;
    overflow: hidden;
    cursor: pointer;
}

.cal-cell:hover {
    background: #d9e8f7;
}

.cal-more {
    margin-top: 2px;
    padding: 2px 0;
    font-size: 11px;
    color: #2e75b6;
    text-align: center;
    cursor: pointer;
}

.cal-more:hover {
    text-decoration: underline;
}

.cal-rest {
    display: flex;
    align-items: center;
    gap: 5px;
    min-height: 22px;
    margin-top: 3px;
    padding: 2px 6px;
    border: 1px dashed #c8cdd4;
    border-radius: 3px;
    background: #f4f5f7;
    color: #7c8490;
    font-size: 11px;
    cursor: pointer;
    overflow: hidden;
}

.cal-rest:hover {
    background: #eceef1;
}

.cal-rest-label {
    flex: none;
    padding: 0 4px;
    border-radius: 3px;
    background: #e1e4e8;
    color: #6b7280;
    font-weight: 600;
}

.cal-rest-names {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.cal-cell :deep(.el-tag) {
    height: 18px;
    padding: 0 5px;
    font-size: 11px;
    flex: none;
}

.cal-cell .cal-name {
    font-weight: 500;
    white-space: nowrap;
    flex: none;
}

.cal-cell .cal-shift {
    color: var(--text-muted);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    flex: 1;
    min-width: 0;
    text-align: right;
}

.cal-cell.cal-empty {
    color: var(--text-muted);
    justify-content: center;
    cursor: default;
}


.day-list {
    max-height: 420px;
    overflow-y: auto;
}

.day-item {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 10px 4px;
    border-bottom: 1px solid var(--border);
}

.day-item:last-child {
    border-bottom: none;
}

.day-name {
    font-weight: 500;
    min-width: 80px;
}

.day-shift {
    color: var(--text-muted);
    flex: 1;
}

.day-ops {
    display: flex;
    gap: 12px;
    white-space: nowrap;
}

.day-rest-section {
    margin-top: 14px;
    padding-top: 14px;
    border-top: 1px solid var(--border);
}

.day-rest-title {
    margin-bottom: 10px;
    font-size: 13px;
    font-weight: 600;
    color: var(--text-secondary);
}

.day-rest-list {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}

.day-rest-item {
    padding: 4px 10px;
    border-radius: 4px;
    background: #f4f5f7;
    color: var(--text-muted);
    font-size: 12px;
}

.staff-hint {
    margin-left: auto;
    font-size: 12px;
    color: var(--text-muted);
}

/* 假期日期标注：浅色底纹 + 假期名标签，不影响手动排班展示 */
.cal-day.is-holiday {
    background: #fffaf0;
    border-color: #f0d9a8;
}
.cal-day.is-past.is-holiday {
    background: #fbf7ee;
    border-color: #e8dec9;
}
.cal-holiday-tag {
    display: inline-block;
    margin: 4px 6px 2px;
    padding: 1px 6px;
    max-width: calc(100% - 12px);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    font-size: 10px;
    line-height: 15px;
    border-radius: 3px;
    background: #fff0d4;
    color: #b26a00;
    border: 1px solid #f5d9a6;
}
.holiday-toolbar {
    display: flex;
    justify-content: flex-end;
    margin-bottom: 12px;
}
.holiday-empty {
    text-align: center;
    padding: 32px 0;
    font-size: 13px;
    color: var(--text-muted);
}

/* 自动排班配置页 */
:global(.auto-rule-page-dialog) {
    display: flex;
    flex-direction: column;
    max-height: 94vh;
    border-radius: 12px;
    overflow: hidden;
}
:global(.auto-rule-page-dialog .el-dialog__header) {
    margin-right: 0;
    padding: 20px 24px 16px;
    border-bottom: 1px solid var(--border);
}
:global(.auto-rule-page-dialog .el-dialog__body) {
    padding: 0 24px 20px;
    overflow: auto;
}
:global(.auto-rule-page-dialog .el-dialog__footer) {
    padding: 14px 24px;
    border-top: 1px solid var(--border);
    background: #fff;
}
.auto-page-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
}
.auto-page-head h3 {
    margin: 0 0 6px;
    font-size: 19px;
    font-weight: 600;
    color: var(--text);
}
.auto-page-head p {
    margin: 0;
    font-size: 13px;
    color: var(--text-muted);
}
.auto-page-body {
    min-height: 320px;
    padding-top: 18px;
}
.auto-section {
    border: 1px solid var(--border);
    border-radius: 10px;
    padding: 18px 20px;
    margin-bottom: 16px;
    background: #fff;
}
.auto-section-title {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-bottom: 16px;
}
.auto-section-title.has-action {
    justify-content: space-between;
}
.auto-section-title-main {
    display: flex;
    align-items: center;
    gap: 12px;
    min-width: 0;
}
.auto-step {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 32px;
    height: 32px;
    flex-shrink: 0;
    border-radius: 9px;
    background: var(--primary-bg);
    color: var(--primary);
    font-size: 13px;
    font-weight: 600;
}
.auto-section-heading {
    display: flex;
    align-items: baseline;
    gap: 12px;
}
.auto-section-heading strong {
    font-size: 15px;
    font-weight: 600;
    color: var(--text);
}
.auto-section-heading span {
    font-size: 12px;
    color: var(--text-muted);
}
.auto-grid-3 {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 16px;
}
.auto-grid-3 :deep(.el-form-item) {
    margin-bottom: 4px;
}
.auto-grid-3 :deep(.el-form-item__label) {
    padding-bottom: 6px;
    line-height: 20px;
    color: var(--text-secondary);
}
.auto-note {
    margin-top: 14px;
    padding: 10px 12px;
    border-radius: 7px;
    background: var(--bg-soft);
    color: var(--text-muted);
    font-size: 12px;
    line-height: 1.7;
}
.auto-note-top {
    margin-top: 0;
    margin-bottom: 14px;
}
.auto-member-order {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px;
}
.auto-member-row {
    display: flex;
    align-items: center;
    gap: 10px;
    min-height: 48px;
    padding: 8px 12px;
    border: 1px solid var(--border);
    border-radius: 8px;
    background: var(--bg-soft);
}
.auto-member-index {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 24px;
    height: 24px;
    flex-shrink: 0;
    border-radius: 50%;
    background: var(--primary-bg);
    color: var(--primary);
    font-size: 12px;
    font-weight: 600;
}
.auto-member-name {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    font-size: 13px;
    color: var(--text);
}
.auto-member-actions {
    display: flex;
    flex-shrink: 0;
    gap: 2px;
}
.auto-cycle-person {
    border: 1px solid var(--border);
    border-radius: 9px;
    padding: 14px;
    margin-bottom: 12px;
    background: var(--bg-soft);
}
.auto-cycle-person:last-child {
    margin-bottom: 0;
}
.auto-cycle-hd {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 12px;
}
.auto-cycle-name {
    font-size: 14px;
    font-weight: 600;
    color: var(--text);
}
.auto-muted {
    font-size: 12px;
    color: var(--text-muted);
    font-weight: 400;
}
.auto-cycle-row {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
}
.auto-cycle-item {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 5px 8px;
    border: 1px solid var(--border);
    border-radius: 7px;
    background: #fff;
}
.auto-cycle-day {
    font-size: 12px;
    color: var(--text-muted);
    white-space: nowrap;
}
.auto-inline-empty {
    padding: 28px 0;
    text-align: center;
    color: var(--text-muted);
    font-size: 13px;
}
.auto-generate-panel {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 24px;
    padding: 16px 20px;
    border: 1px solid #d9ecff;
    border-radius: 10px;
    background: var(--primary-bg);
}
.auto-generate-copy {
    display: flex;
    flex-direction: column;
    gap: 6px;
    max-width: 680px;
}
.auto-generate-copy strong {
    font-size: 14px;
    color: var(--primary-dark);
}
.auto-generate-copy span {
    font-size: 12px;
    line-height: 1.6;
    color: var(--text-secondary);
}
@media (max-width: 900px) {
    :global(.auto-rule-page-dialog) {
        width: 96% !important;
    }
    .auto-grid-3,
    .auto-member-order {
        grid-template-columns: 1fr;
    }
    .auto-section-title.has-action {
        align-items: flex-start;
        flex-direction: column;
    }
    .auto-generate-panel {
        align-items: flex-start;
        flex-direction: column;
    }
}
</style>
