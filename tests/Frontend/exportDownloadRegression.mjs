import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const jsRoot = path.join(root, 'resources/js');

function extractFunction(source, name) {
  const patterns = [
    new RegExp(`(?:async\\s+)?function\\s+${name}\\s*\\(`),
    new RegExp(`const\\s+${name}\\s*=\\s*(?:async\\s*)?\\(`),
  ];
  let start = -1;
  let open = -1;
  for (const re of patterns) {
    const m = re.exec(source);
    if (m) {
      start = m.index;
      open = source.indexOf('{', m.index + m[0].length);
      if (m[0].includes('=>') && source[m.index + m[0].length] === '(') {
        open = source.indexOf('{', m.index + m[0].length);
      }
      break;
    }
  }
  assert.ok(start >= 0 && open >= 0, `找不到函数 ${name}`);

  let depth = 0;
  let quote = null;
  let escaped = false;
  let lineComment = false;
  let blockComment = false;
  for (let i = open; i < source.length; i++) {
    const c = source[i];
    const n = source[i + 1];
    if (lineComment) { if (c === '\n') lineComment = false; continue; }
    if (blockComment) { if (c === '*' && n === '/') { blockComment = false; i++; } continue; }
    if (quote) {
      if (escaped) { escaped = false; continue; }
      if (c === '\\') { escaped = true; continue; }
      if (c === quote) quote = null;
      continue;
    }
    if (c === '/' && n === '/') { lineComment = true; i++; continue; }
    if (c === '/' && n === '*') { blockComment = true; i++; continue; }
    if (c === "'" || c === '"' || c === '`') { quote = c; continue; }
    if (c === '{') depth++;
    if (c === '}' && --depth === 0) return source.slice(start, i + 1);
  }
  throw new Error(`函数 ${name} 括号未闭合`);
}

async function runDownload(file, fnName, args, input) {
  const source = fs.readFileSync(path.join(jsRoot, file), 'utf8');
  const fnSource = extractFunction(source, fnName);
  const helper = file === 'views/Material.vue' && fnName !== 'downloadBlob'
    ? `${extractFunction(source, 'downloadBlob')}\n` : '';
  const urls = new Map();
  let downloadedBlob = null;
  let seq = 0;
  const messages = [];
  const api = {
    export: async () => input, template: async () => input, rectifyExport: async () => input,
    roomChecksExport: async () => input, scrapExport: async () => input,
  };
  const context = {
    Blob, URL: {
      createObjectURL(blob) { const url = `blob:test-${++seq}`; urls.set(url, blob); return url; },
      revokeObjectURL(url) { urls.delete(url); },
    },
    document: {
      createElement() { return { click() { downloadedBlob = urls.get(this.href); }, remove() {} }; },
      body: { appendChild() {}, removeChild() {} },
    },
    ElMessage: { success: (m) => messages.push(['success', m]), error: (m) => messages.push(['error', m]) },
    safetyApi: api, envCleaningApi: api, lostFoundApi: api, repairFollowApi: api,
    roomCleaningApi: api, materialApi: api, appealApi: api, assessmentApi: api,
    attendanceApi: api, fireTrainingApi: api, fireVolunteerApi: api, leaveApi: api,
    roomApi: api, accommodationApi: api, scheduleApi: api,
    api: { value: api }, props: { mode: 'visitor' }, title: { value: '来访记录' },
    query: { categories: [], dateRange: ['2026-12-01', '2026-12-20'] },
    checkQuery: {}, sqQuery: {}, bedsInfo: { room_id: 1, room_no: '306' },
    activeTab: { value: 'all' }, ACTIVE: { ALL: 'all', IN_USE: 'in_use' },
    isStaff: { value: false }, weekAgo: '2026-12-13', today: '2026-12-20',
    monthRange: () => ['2026-12-01', '2026-12-31'],
    exporting: { value: false },
    decodeURIComponent,
  };
  vm.createContext(context);
  vm.runInContext(`${helper}${fnSource}\nglobalThis.__fn = ${fnName};`, context);
  await context.__fn(...args);
  assert.ok(downloadedBlob, `${file}:${fnName} 没有触发下载`);
  assert.ok(downloadedBlob instanceof Blob, `${file}:${fnName} 下载内容不是 Blob`);
  assert.deepEqual(messages.filter(([level]) => level === 'error'), [], `${file}:${fnName} 报错`);
  return Buffer.from(await downloadedBlob.arrayBuffer());
}

const bytes = Buffer.from([0x50, 0x4b, 0x03, 0x04, 0x00, 0xff, 0x10, 0x20, 0x41, 0x42, 0x43]);
const cases = [
  ['views/InspectionRectify.vue', 'onExport', []],
  ['views/EnvCleaning.vue', 'onExport', []],
  ['views/LostFound.vue', 'onExport', []],
  ['views/RepairFollow.vue', 'onExport', []],
  ['views/RoomCleaning.vue', 'onExport', []],
  ['views/RoomSafetyDetail.vue', 'onExportChecks', []],
  ['api/room.js', 'downloadBlob', ['INPUT_BLOB', 'fallback.xlsx']],
  ['views/Material.vue', 'downloadBlob', ['INPUT_BLOB', 'fallback.xlsx']],
  ['views/Material.vue', 'onExport', []],
  ['views/Material.vue', 'downloadTemplate', []],
  ['views/Material.vue', 'onScrapExport', []],
  ['views/AssessAppeal.vue', 'onExport', []],
  ['views/Assessment.vue', 'onExport', []],
  ['views/Attendance.vue', 'handleExport', []],
  ['views/DutyRecords.vue', 'onExport', []],
  ['views/FireTraining.vue', 'onExport', []],
  ['views/FireTraining.vue', 'downloadTemplate', []],
  ['views/FireVolunteer.vue', 'onExport', []],
  ['views/FireVolunteer.vue', 'downloadTemplate', []],
  ['views/Leave.vue', 'onExport', []],
  ['views/Room.vue', 'downloadTemplate', ['room']],
  ['views/Room.vue', 'onRoomExportCommand', ['room']],
  ['views/Safety.vue', 'onExport', []],
  ['views/Schedule.vue', 'onExport', []],
  ['views/Schedule.vue', 'downloadTemplate', []],
];
for (const [file, fn, args] of cases) {
  const input = new Blob([bytes]);
  const actual = await runDownload(file, fn, args.map((a) => a === 'INPUT_BLOB' ? input : a), input);
  assert.deepEqual(actual, bytes, `${file}:${fn} 下载字节与源文件不一致`);
  console.log(`PASS ${file}:${fn} 下载字节一致 (${actual.length} bytes)`);
}

function walk(dir) {
  return fs.readdirSync(dir, { withFileTypes: true }).flatMap((e) => {
    const p = path.join(dir, e.name);
    return e.isDirectory() ? walk(p) : [p];
  });
}
const files = walk(jsRoot).filter((p) => /\.(?:js|vue)$/.test(p));
const blobApis = [];
const badPatterns = [/res\.data\s*instanceof\s*Blob/, /new\s+Blob\(\[res\.data\]\)/];
for (const p of files) {
  const text = fs.readFileSync(p, 'utf8');
  for (const bad of badPatterns) assert.ok(!bad.test(text), `${path.relative(root, p)} 仍含旧 blob 取值错误`);
  if (text.includes("responseType: 'blob'")) blobApis.push(path.relative(jsRoot, p));
}
console.log(`PASS 全项目旧 blob 错误写法清零；blob API 定义文件 ${blobApis.length} 个：${blobApis.join(', ')}`);
