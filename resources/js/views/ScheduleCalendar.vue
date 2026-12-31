<template>
  <div class="calendar-scroll" :class="{ 'is-compact': compact }" v-loading="loading">
    <div class="cal-sheet">
      <div class="cal-title">
        <span class="cal-title-year">{{ year }}</span>
        <span class="cal-title-month">{{ String(month).padStart(2, '0') }} 月</span>
        <span class="cal-title-sub">本月排班</span>
      </div>
      <div class="cal-weekbar">
        <span v-for="(w, i) in weekHeads" :key="w.cn" class="cal-wkh"
          :class="i === 5 ? 'is-sat' : (i === 6 ? 'is-sun' : '')">
          <em>{{ w.cn }}</em><i>{{ w.en }}</i>
        </span>
      </div>
      <div class="cal-grid">
        <div v-for="n in leadingBlanks" :key="'blank-' + n" class="cal-day cal-blank"></div>
        <div v-for="day in calendarDays" :key="day.date" class="cal-day"
          :class="{ 'is-today': day.isToday, 'is-past': day.isPast, 'is-holiday': !!day.holiday }">
          <div class="cal-strip" :class="day.dayOfWeek === 0 ? 'is-sun' : (day.dayOfWeek === 6 ? 'is-sat' : 'is-week')">
            <span class="cal-daynum" @click="$emit('day', day)">{{ String(day.dayOfMonth).padStart(2, '0') }}</span>
            <span v-if="day.isToday" class="cal-today-mark">今</span>
            <span class="cal-strip-right">
              <span v-if="day.cells.length" class="cal-total" @click="$emit('day', day)" title="当天排班总人数">共 {{ day.cells.length }} 人</span>
            </span>
          </div>
          <div class="cal-body" :title="day.holiday ? `${day.holiday}，点击查看当天详情` : '点击查看当天详情'">
            <template v-if="compact">
              <div v-for="entry in compactEntries(day)" :key="entry.key" class="cal-cell"
                :class="{ 'cal-rest-cell': entry.rest }" @click="$emit('day', day)">
                <span class="cal-name">{{ entry.name }}</span>
                <span class="cal-shift">{{ entry.shift }}</span>
              </div>
            </template>
            <template v-else>
              <div v-if="day.holiday" class="cal-holiday-tag" :title="day.holiday">{{ day.holiday }}</div>
              <template v-if="day.cells.length">
                <div v-for="cell in day.cells.slice(0, 4)" :key="cell.id" class="cal-cell" @click="$emit('day', day)">
                  <span class="cal-name">{{ cell.username }}</span>
                  <span class="cal-shift">{{ cell.shift_name }}</span>
                </div>
                <div v-if="day.cells.length > 4" class="cal-more" @click="$emit('day', day)">
                  还有 {{ day.cells.length - 4 }} 人 · 详情
                </div>
              </template>
              <div v-for="member in day.restMembers" :key="`rest-${member.user_id}`"
                class="cal-cell cal-rest-cell" @click="$emit('day', day)">
                <span class="cal-name">{{ member.username }}</span>
                <span class="cal-shift">休息</span>
              </div>
            </template>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue';
import dayjs from 'dayjs';

const props = defineProps({
  compact: { type: Boolean, default: false },
  year: { type: Number, required: true },
  month: { type: Number, required: true },
  days: { type: Array, default: () => [] },
  loading: { type: Boolean, default: false },
});
defineEmits(['day']);

const weekHeads = [
  { cn: '一', en: 'Mon' }, { cn: '二', en: 'Tue' }, { cn: '三', en: 'Wed' },
  { cn: '四', en: 'Thu' }, { cn: '五', en: 'Fri' }, { cn: '六', en: 'Sat' },
  { cn: '日', en: 'Sun' },
];
const first = computed(() => dayjs(`${props.year}-${String(props.month).padStart(2, '0')}-01`));
const leadingBlanks = computed(() => (first.value.day() + 6) % 7);
function compactEntries(day) {
  return [
    ...day.cells.map((cell) => ({ key: `schedule-${cell.id}`, name: cell.username, shift: cell.shift_name, rest: false })),
    ...day.restMembers.map((member) => ({ key: `rest-${member.user_id}`, name: member.username, shift: '休息', rest: true })),
  ].slice(0, 2);
}
const calendarDays = computed(() => {
  const prefix = first.value.format('YYYY-MM');
  const map = new Map((props.days || []).map((d) => [d.date, d]));
  const today = dayjs().format('YYYY-MM-DD');
  return Array.from({ length: first.value.daysInMonth() }, (_, index) => {
    const date = `${prefix}-${String(index + 1).padStart(2, '0')}`;
    const raw = map.get(date) || {};
    return {
      ...raw,
      date,
      dayOfMonth: index + 1,
      dayOfWeek: dayjs(date).day(),
      cells: raw.cells || [],
      restMembers: raw.rest_members || [],
      isToday: date === today,
      isPast: dayjs(date).isBefore(dayjs(), 'day'),
    };
  });
});
</script>

<style scoped>
.calendar-scroll { overflow-x: auto; }
.calendar-scroll.is-compact { overflow: hidden; height: 100%; min-height: 0; }
/* 紧凑版式统一字号体系：标题/表头/日期/正文四档（13/11/12/11），去掉大字装饰与英文副标，颜色收敛为蓝灰两档 */
.calendar-scroll.is-compact .cal-sheet { display: flex; flex-direction: column; min-width: 0; width: 100%; height: 100%; margin: 0; padding-bottom: 4px; }
.calendar-scroll.is-compact .cal-title { flex: none; gap: 6px; padding: 4px 8px; }
.calendar-scroll.is-compact .cal-title-year { font-size: 13px; font-weight: 600; letter-spacing: 0; color: #1f5f9e; }
.calendar-scroll.is-compact .cal-title-month { font-size: 13px; font-weight: 600; }
.calendar-scroll.is-compact .cal-title-sub { font-size: 11px; }
.calendar-scroll.is-compact .cal-weekbar { flex: none; gap: 2px; padding: 0 4px 3px; }
.calendar-scroll.is-compact .cal-wkh { gap: 3px; padding: 2px 4px; font-size: 11px; justify-content: center; }
.calendar-scroll.is-compact .cal-wkh i { display: none; }
.calendar-scroll.is-compact .cal-grid { flex: 1; min-height: 0; grid-auto-rows: minmax(0, 1fr); gap: 2px; padding: 0 4px; }
.calendar-scroll.is-compact .cal-day { min-height: 0; }
.calendar-scroll.is-compact .cal-strip { gap: 2px; padding: 1px 3px; }
.calendar-scroll.is-compact .cal-daynum { font-size: 12px; line-height: 16px; letter-spacing: 0; }
.calendar-scroll.is-compact .cal-today-mark { height: 12px; line-height: 12px; margin-right: auto; padding: 0 3px; font-size: 9px; }
.calendar-scroll.is-compact .cal-total { font-size: 10px; }
.calendar-scroll.is-compact .cal-body { min-height: 0; padding: 2px 3px; background-image: none; }
.calendar-scroll.is-compact .cal-cell { gap: 4px; height: 14px; margin-bottom: 1px; padding: 0 4px; font-size: 11px; line-height: 14px; border-radius: 1px; }
.calendar-scroll.is-compact .cal-cell .cal-name { flex: none; }
.calendar-scroll.is-compact .cal-cell .cal-shift { text-align: right; }
.calendar-scroll.is-compact .cal-holiday-tag { display: none; }
.cal-sheet { min-width: 700px; margin: -6px -8px 0; padding-bottom: 14px; border-radius: 6px; background: #edf4fa; overflow: auto; }
.cal-title { display: flex; align-items: baseline; gap: 10px; padding: 14px 20px 10px; background: linear-gradient(180deg, #dbeaf7 0%, #edf4fa 100%); }
.cal-title-year { font-size: 24px; font-weight: 700; letter-spacing: 2px; color: #b3ccdf; }
.cal-title-month { font-size: 26px; font-weight: 700; letter-spacing: 1px; color: #1f5f9e; }
.cal-title-sub { font-size: 12px; color: #8aa6bd; margin-left: 2px; }
.cal-weekbar { display: grid; grid-template-columns: repeat(7, 1fr); gap: 8px; padding: 0 12px 8px; }
.cal-wkh { display: flex; align-items: baseline; gap: 4px; background: #2e75b6; color: #fff; font-size: 12px; padding: 4px 8px; border-radius: 3px; }
.cal-wkh em { font-style: normal; font-weight: 600; }
.cal-wkh i { font-style: normal; font-size: 10px; opacity: .8; }
.cal-wkh.is-sat, .cal-wkh.is-sun { background: #e07b52; }
.cal-grid { display: grid; grid-template-columns: repeat(7, 1fr); gap: 8px; padding: 0 12px; align-items: stretch; }
.cal-day { display: flex; flex-direction: column; min-height: 130px; background: #fff; border: 1px solid #cfe0ef; border-radius: 3px; overflow: hidden; }
.cal-day.cal-blank { background: transparent; border: 1px dashed #dbe7f2; }
.cal-day.is-today { border-color: #2e75b6; box-shadow: 0 0 0 2px rgba(46, 117, 182, .25); }
.cal-day.is-past { background: #f7f8fa; border-color: #e4e7ed; }
.cal-day.is-past .cal-strip, .cal-day.is-past .cal-strip.is-sat, .cal-day.is-past .cal-strip.is-sun { background: #a8b3c0; }
.cal-day.is-past .cal-body { background-image: none; background: #f7f8fa; }
.cal-day.is-past .cal-cell { background: #eef0f3; color: #8b93a0; }
.cal-day.is-past .cal-total { color: rgba(255, 255, 255, .9); }
.cal-today-mark { margin-right: auto; font-size: 10px; font-weight: 600; line-height: 16px; height: 16px; padding: 0 5px; border-radius: 8px; background: rgba(255, 255, 255, .92); color: #2e75b6; }
.cal-strip { display: flex; align-items: center; justify-content: space-between; gap: 6px; padding: 3px 8px; background: #2e75b6; color: #fff; }
.cal-strip.is-sat, .cal-strip.is-sun { background: #e8a33d; }
.cal-daynum { font-size: 15px; font-weight: 700; line-height: 20px; letter-spacing: .5px; cursor: pointer; }
.cal-strip-right { display: flex; align-items: center; gap: 6px; flex: none; }
.cal-total { font-size: 11px; color: #eaf3fb; white-space: nowrap; cursor: pointer; }
.cal-total:hover { color: #fff; text-decoration: underline; }
.cal-body { flex: 1; padding: 4px 5px 5px; background-image: repeating-linear-gradient(180deg, transparent 0, transparent 21px, #eef4fa 21px, #eef4fa 22px); }
.cal-cell { display: flex; align-items: center; justify-content: space-between; gap: 12px; font-size: 12px; height: 22px; padding: 0 8px; border-radius: 3px; background: #eaf2fa; margin-bottom: 2px; overflow: hidden; cursor: pointer; }
.cal-cell:hover { background: #d9e8f7; }
.cal-more { margin-top: 2px; padding: 2px 0; font-size: 11px; color: #2e75b6; text-align: center; cursor: pointer; }
.cal-more:hover { text-decoration: underline; }
.cal-cell.cal-rest-cell { background: #f4f5f7; color: #7c8490; }
.cal-cell.cal-rest-cell:hover { background: #eceef1; }
.cal-cell .cal-name { font-weight: 500; white-space: nowrap; flex: none; }
.cal-cell .cal-shift { color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; flex: 1; min-width: 0; text-align: right; }
.cal-day.is-holiday { background: #fffaf0; border-color: #f0d9a8; }
.cal-day.is-past.is-holiday { background: #fbf7ee; border-color: #e8dec9; }
.cal-holiday-tag { display: inline-block; margin: 4px 6px 2px; padding: 1px 6px; max-width: calc(100% - 12px); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; border-radius: 3px; background: #fff1d6; color: #b88230; font-size: 11px; }
</style>
