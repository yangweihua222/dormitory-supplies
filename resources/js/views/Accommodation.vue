<template>
  <div class="qt-page">
    <!-- Tab：待办 / 已办结 -->
    <div class="acm-tabs">
      <el-radio-group v-model="query.tab" @change="onTabChange">
        <el-radio-button value="todo">待办（手续未完成）</el-radio-button>
        <el-radio-button value="done">已办结</el-radio-button>
      </el-radio-group>
      <span class="acm-tab-tip">{{ query.tab === 'todo' ? '只显示手续办理未完成的人员，按人逐条跟进' : '显示手续已办理完成的人员' }}</span>
    </div>

    <!-- 按人搜索 + 操作 -->
    <div class="qt-filter-bar">
      <div class="qt-filter">
        <span class="qt-filter-label">姓名/学号</span>
        <el-input v-model.trim="query.keyword" placeholder="输入姓名或学号" clearable style="width:220px" @keyup.enter="search" />
      </div>
      <el-button type="primary" @click="search"><QtIcon name="search" :size="13" />&nbsp;查询</el-button>

      <el-dropdown @command="onImportCommand" style="margin-left:auto;">
        <el-button>导入<QtIcon name="chevron" :size="12" /></el-button>
        <template #dropdown>
          <el-dropdown-menu>
            <el-dropdown-item command="room">导入房源（excel）</el-dropdown-item>
            <el-dropdown-item command="person">导入住宿人（excel）</el-dropdown-item>
            <el-dropdown-item command="tpl-room" divided>下载房源导入模板</el-dropdown-item>
            <el-dropdown-item command="tpl-person">下载住宿导入模板</el-dropdown-item>
          </el-dropdown-menu>
        </template>
      </el-dropdown>
      <el-dropdown @command="onExportCommand">
        <el-button>导出<QtIcon name="chevron" :size="12" /></el-button>
        <template #dropdown>
          <el-dropdown-menu>
            <el-dropdown-item command="room">导出房源</el-dropdown-item>
            <el-dropdown-item command="person">导出住宿人</el-dropdown-item>
          </el-dropdown-menu>
        </template>
      </el-dropdown>
      <el-button type="primary" @click="openCreate('checkin')">
        <QtIcon name="plus" :size="13" />&nbsp;安排入住
      </el-button>
    </div>

    <!-- 按人列表 -->
    <div class="qt-table-wrap">
      <el-table :data="rows" v-loading="loading" style="width:100%">
        <el-table-column type="index" label="序号" width="70" :index="(i) => (query.page - 1) * query.pageSize + i + 1" />
        <el-table-column prop="name" label="姓名" width="100" />
        <el-table-column prop="student_no" label="学号" width="130" />
        <el-table-column prop="gender_label" label="性别" width="70" />
        <el-table-column label="房间/床位" width="130">
          <template #default="{ row }">
            <span>{{ row.room_no || '—' }}<template v-if="row.bed_no"> / {{ row.bed_no }}号床</template></span>
          </template>
        </el-table-column>
        <el-table-column label="学生类别" width="100">
          <template #default="{ row }"><span>{{ row.student_category || '—' }}</span></template>
        </el-table-column>
        <el-table-column prop="college" label="学院" min-width="150" show-overflow-tooltip>
          <template #default="{ row }"><span>{{ row.college || '—' }}</span></template>
        </el-table-column>
        <el-table-column prop="major" label="专业" min-width="160" show-overflow-tooltip>
          <template #default="{ row }"><span>{{ row.major || '—' }}</span></template>
        </el-table-column>
        <el-table-column label="入住时间" width="115">
          <template #default="{ row }"><span>{{ row.check_in_at || '—' }}</span></template>
        </el-table-column>
        <el-table-column label="手续完成" width="100">
          <template #default="{ row }"><ValueTag :value="row.is_procedure_done_label" good="是" /></template>
        </el-table-column>
        <el-table-column label="操作" width="200" fixed="right">
          <template #default="{ row }">
            <a class="qt-link" @click="openShow(row)"><QtIcon name="eye" :size="13" /> 详情</a>
            <a class="qt-link" @click="openEdit(row)"><QtIcon name="edit" :size="13" /> 编辑</a>
            <a v-if="row.can_hand_over" class="qt-link" @click="onHandover(row)">
              <QtIcon name="refresh" :size="13" /> 交接
            </a>
            <span v-else class="qt-link muted"><QtIcon name="refresh" :size="13" /> 交接</span>
          </template>
        </el-table-column>
        <template #empty><el-empty :description="query.tab === 'todo' ? '待办已清空' : '暂无已办结记录'" /></template>
      </el-table>

      <div style="display:flex;justify-content:flex-end;margin-top:14px;">
        <el-pagination background layout="total, prev, pager, next" :total="total"
          :page-size="query.pageSize" :current-page="query.page"
          @current-change="(p) => load(p)" />
      </div>
    </div>

    <!-- ================= 详情弹窗（只读档案） ================= -->
    <el-dialog v-model="showDialog.visible" title="住宿详情" width="900px" destroy-on-close>
      <el-descriptions :column="2" border class="acm-desc">
        <el-descriptions-item label="姓名">{{ detail.name || '—' }}</el-descriptions-item>
        <el-descriptions-item label="学号">{{ detail.student_no || '—' }}</el-descriptions-item>
        <el-descriptions-item label="性别">{{ detail.gender_label || '—' }}</el-descriptions-item>
        <el-descriptions-item label="国籍">{{ detail.nationality || '—' }}</el-descriptions-item>
        <el-descriptions-item label="护照号">{{ detail.passport_no || '—' }}</el-descriptions-item>
        <el-descriptions-item label="学生类别">{{ detail.student_category || '—' }}</el-descriptions-item>
        <el-descriptions-item label="学生状态">{{ detail.student_status || '—' }}</el-descriptions-item>
        <el-descriptions-item label="年级">{{ detail.grade || '—' }}</el-descriptions-item>
        <el-descriptions-item label="离校年度">{{ detail.leave_year || '—' }}</el-descriptions-item>
        <el-descriptions-item label="联系方式">{{ detail.contact || '—' }}</el-descriptions-item>
        <el-descriptions-item label="学院">{{ detail.college || '—' }}</el-descriptions-item>
        <el-descriptions-item label="专业">{{ detail.major || '—' }}</el-descriptions-item>
        <el-descriptions-item label="学制">{{ detail.schooling || '—' }}</el-descriptions-item>
        <el-descriptions-item label="班级">{{ detail.class_name || '—' }}</el-descriptions-item>
        <el-descriptions-item label="房间号">{{ detail.room_no || '—' }}</el-descriptions-item>
        <el-descriptions-item label="床位号">{{ detail.bed_no ? detail.bed_no + '号床' : '—' }}</el-descriptions-item>
        <el-descriptions-item label="入住时间">{{ detail.check_in_at || '—' }}</el-descriptions-item>
        <el-descriptions-item label="退宿时间">{{ detail.check_out_at || '—' }}</el-descriptions-item>
        <el-descriptions-item label="住宿状态">{{ detail.status_label || '—' }}</el-descriptions-item>
        <el-descriptions-item label="业务类型">{{ detail.biz_type_label || '—' }}</el-descriptions-item>
        <el-descriptions-item label="床位标准">{{ detail.bed_standard || '—' }}</el-descriptions-item>
        <el-descriptions-item label="经费来源">{{ detail.funding_source || '—' }}</el-descriptions-item>
        <el-descriptions-item label="房间类型">{{ detail.room_type || '—' }}</el-descriptions-item>
        <el-descriptions-item label="操作人">{{ detail.created_by_name || '—' }}</el-descriptions-item>
        <el-descriptions-item label="住宿协议">{{ detail.agreement_label || '—' }}</el-descriptions-item>
        <el-descriptions-item label="安全员责任书">{{ detail.safety_duty_label || '—' }}</el-descriptions-item>
        <el-descriptions-item label="家具确认单">{{ detail.furniture_confirm_label || '—' }}</el-descriptions-item>
        <el-descriptions-item label="外国人住宿登记">{{ detail.foreigner_label || '—' }}</el-descriptions-item>
        <el-descriptions-item label="床垫">{{ detail.mattress_label || '—' }}</el-descriptions-item>
        <el-descriptions-item label="床品">{{ detail.bedding_label || '—' }}</el-descriptions-item>
        <el-descriptions-item label="门禁系统">{{ detail.access_control_label || '—' }}</el-descriptions-item>
        <el-descriptions-item label="手续办理是否完成">{{ detail.is_procedure_done_label || '—' }}</el-descriptions-item>
        <el-descriptions-item label="备注" :span="2">{{ detail.remark || '—' }}</el-descriptions-item>
      </el-descriptions>
      <template #footer>
        <el-button @click="showDialog.visible = false">关 闭</el-button>
      </template>
    </el-dialog>

    <!-- ================= 导入弹窗 ================= -->
    <el-dialog v-model="importDialog.visible" :title="importDialog.title" width="520px" destroy-on-close>
      <div class="acm-import">
        <p class="acm-import-tip">上传 Excel 后系统自动解析入库，按判重规则跳过已存在记录。</p>
        <el-button link type="primary" @click="onDownloadTemplate">下载导入模板</el-button>
        <el-upload ref="uploadRef" class="acm-upload" :auto-upload="false" :limit="1"
          accept=".xlsx,.xls" :on-change="onFileChange" :on-exceed="onExceed">
          <el-button type="primary" plain>选择 Excel 文件</el-button>
          <template #tip><div class="acm-upload-tip">支持 .xlsx / .xls，单次一个文件</div></template>
        </el-upload>
        <div v-if="importResult" class="acm-import-result">
          <el-alert :title="importMessage" :type="importResult?.errors?.length ? 'warning' : 'success'" :closable="false" show-icon />
          <div v-if="importResult?.errors?.length" class="acm-import-errors">
            <div v-for="(e, i) in importResult.errors.slice(0, 10)" :key="i">{{ e }}</div>
          </div>
        </div>
      </div>
      <template #footer>
        <el-button @click="importDialog.visible = false">取 消</el-button>
        <el-button type="primary" :loading="importDialog.saving" :disabled="!importFile" @click="onImportSubmit">确 定 导 入</el-button>
      </template>
    </el-dialog>

    <!-- ================= 登记/编辑弹窗（住宿登记 / 调宿 / 退宿） ================= -->
    <el-dialog v-model="dialog.visible" :title="dialogTitle" width="900px"
      :close-on-click-modal="false" destroy-on-close>
      <el-tabs v-if="dialog.showTabs && !dialog.isEdit" v-model="form.biz_type">
        <el-tab-pane label="入住" name="checkin" />
        <el-tab-pane label="调宿" name="transfer" />
        <el-tab-pane label="退宿" name="checkout" />
      </el-tabs>

      <el-form ref="formRef" :model="form" :rules="rules" label-width="140px" class="acm-form">
        <el-row :gutter="16">
          <el-col :span="12">
            <el-form-item label="学号" prop="student_no">
              <el-input v-model.trim="form.student_no" placeholder="请输入学号" />
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="姓名" prop="name">
              <el-input v-model.trim="form.name" placeholder="请输入姓名" />
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="护照号" prop="passport_no">
              <el-input v-model.trim="form.passport_no" placeholder="选填" />
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="国籍" prop="nationality">
              <el-input v-model.trim="form.nationality" placeholder="选填" />
            </el-form-item>
          </el-col>

          <!-- 房间号（编辑时锁定原房间） -->
          <el-col v-if="form.biz_type !== 'transfer'" :span="12">
            <el-form-item label="房间号" prop="room_id">
              <el-select v-model="form.room_id" placeholder="请选择房间号" :disabled="form.lockRoom" style="width:100%" filterable>
                <el-option v-for="r in rooms" :key="r.id" :label="roomLabel(r)" :value="r.id" :disabled="roomFull(r)" />
              </el-select>
            </el-form-item>
          </el-col>
          <template v-else>
            <el-col :span="12">
              <el-form-item label="原房间号">
                <el-select v-model="form.original_room_id" disabled style="width:100%">
                  <el-option v-for="r in rooms" :key="r.id" :label="roomLabel(r)" :value="r.id" />
                </el-select>
              </el-form-item>
            </el-col>
            <el-col :span="12">
              <el-form-item label="新房间号" prop="room_id">
                <el-select v-model="form.room_id" placeholder="请选择新房间号" style="width:100%" filterable>
                  <el-option v-for="r in rooms" :key="r.id" :label="roomLabel(r)" :value="r.id" :disabled="roomFull(r)" />
                </el-select>
              </el-form-item>
            </el-col>
          </template>

          <!-- 档案字段（xlsx） -->
          <el-col :span="12">
            <el-form-item label="学生类别">
              <el-select v-model="form.student_category" clearable placeholder="选填" style="width:100%">
                <el-option v-for="v in ['本科','硕士','博士','非学历']" :key="v" :label="v" :value="v" />
              </el-select>
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="学生状态">
              <el-select v-model="form.student_status" clearable placeholder="选填" style="width:100%">
                <el-option v-for="v in ['在读','复学']" :key="v" :label="v" :value="v" />
              </el-select>
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="年级"><el-input v-model.trim="form.grade" placeholder="选填，如 2026" /></el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="离校年度"><el-input v-model.trim="form.leave_year" placeholder="选填，如 2029" /></el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="学院"><el-input v-model.trim="form.college" placeholder="选填" /></el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="专业"><el-input v-model.trim="form.major" placeholder="选填" /></el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="班级"><el-input v-model.trim="form.class_name" placeholder="选填" /></el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="联系方式"><el-input v-model.trim="form.contact" placeholder="选填" /></el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="床位标准"><el-input v-model.trim="form.bed_standard" placeholder="选填，数字" /></el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="经费来源">
              <el-select v-model="form.funding_source" clearable placeholder="选填" style="width:100%">
                <el-option v-for="v in ['自费','奖学金生']" :key="v" :label="v" :value="v" />
              </el-select>
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="房间类型">
              <el-select v-model="form.room_type" clearable placeholder="选填" style="width:100%">
                <el-option v-for="v in ['两人间','三人间','值班室']" :key="v" :label="v" :value="v" />
              </el-select>
            </el-form-item>
          </el-col>

          <!-- 时间 -->
          <el-col v-if="form.biz_type === 'checkout'" :span="12">
            <el-form-item label="入住时间">
              <el-date-picker v-model="form.check_in_at" type="date" value-format="YYYY-MM-DD" placeholder="可选" style="width:100%" />
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item v-if="form.biz_type === 'checkout'" label="退宿时间" prop="check_out_at">
              <el-date-picker v-model="form.check_out_at" type="date" value-format="YYYY-MM-DD" placeholder="请选择退宿时间" style="width:100%" />
            </el-form-item>
            <el-form-item v-else :label="form.biz_type === 'transfer' ? '调宿时间' : '入住时间'" prop="check_in_at">
              <el-date-picker v-model="form.check_in_at" type="date" value-format="YYYY-MM-DD"
                :placeholder="form.biz_type === 'transfer' ? '请选择调宿时间' : '请选择入住时间'" style="width:100%" />
            </el-form-item>
          </el-col>

          <!-- 入住专属字段 -->
          <template v-if="form.biz_type === 'checkin'">
            <el-col :span="12">
              <el-form-item label="外国人住宿登记">
                <el-radio-group v-model="form.foreigner_registration">
                  <el-radio value="registered">已登记</el-radio><el-radio value="unregistered">未登记</el-radio>
                </el-radio-group>
              </el-form-item>
            </el-col>
            <el-col :span="12">
              <el-form-item label="床垫">
                <el-radio-group v-model="form.mattress">
                  <el-radio value="issued">已发</el-radio><el-radio value="unissued">未发</el-radio>
                </el-radio-group>
              </el-form-item>
            </el-col>
            <el-col :span="12">
              <el-form-item label="床品">
                <el-radio-group v-model="form.bedding">
                  <el-radio value="purchased">已购</el-radio><el-radio value="unpurchased">未购</el-radio>
                </el-radio-group>
              </el-form-item>
            </el-col>
          </template>

          <!-- 退宿 / 调宿专属字段 -->
          <template v-else>
            <el-col :span="12">
              <el-form-item v-if="form.biz_type === 'checkout'" label="退宿转单">
                <el-radio-group v-model="form.has_checkout_order">
                  <el-radio :value="true">有</el-radio><el-radio :value="false">无</el-radio>
                </el-radio-group>
              </el-form-item>
              <el-form-item v-else label="调整申请">
                <el-radio-group v-model="form.has_transfer_application">
                  <el-radio :value="true">有</el-radio><el-radio :value="false">无</el-radio>
                </el-radio-group>
              </el-form-item>
            </el-col>
            <el-col :span="12">
              <el-form-item label="物品清理完成">
                <el-radio-group v-model="form.is_belongings_cleared">
                  <el-radio :value="true">是</el-radio><el-radio :value="false">否</el-radio>
                </el-radio-group>
              </el-form-item>
            </el-col>
            <el-col :span="12">
              <el-form-item label="家具">
                <el-radio-group v-model="form.furniture_state">
                  <el-radio value="complete">齐全完好</el-radio>
                  <el-radio value="missing">家具缺失</el-radio>
                  <el-radio value="damaged">家具破损</el-radio>
                </el-radio-group>
              </el-form-item>
            </el-col>
          </template>

          <!-- 通用 -->
          <el-col :span="12">
            <el-form-item label="性别" prop="gender">
              <el-radio-group v-model="form.gender">
                <el-radio value="male">男</el-radio>
                <el-radio value="female">女</el-radio>
              </el-radio-group>
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="门禁系统">
              <el-radio-group v-model="form.access_control">
                <el-radio value="authorized">{{ form.biz_type === 'checkout' ? '已取消' : '已授权' }}</el-radio>
                <el-radio value="unauthorized">{{ form.biz_type === 'checkout' ? '未取消' : '未授权' }}</el-radio>
              </el-radio-group>
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="协议签署">
              <el-checkbox-group v-model="agreementItems">
                <el-checkbox value="safety">安全员责任书</el-checkbox>
                <el-checkbox value="furniture">家具确认单</el-checkbox>
                <el-checkbox value="agreement">住宿协议状态</el-checkbox>
              </el-checkbox-group>
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="手续办理是否完成">
              <el-radio-group v-model="form.is_procedure_done">
                <el-radio :value="true">是</el-radio><el-radio :value="false">否</el-radio>
              </el-radio-group>
            </el-form-item>
          </el-col>

          <el-col :span="24">
            <el-form-item label="备注">
              <el-input v-model.trim="form.remark" type="textarea" :rows="2" placeholder="选填" />
            </el-form-item>
          </el-col>
        </el-row>
      </el-form>

      <template #footer>
        <el-button @click="dialog.visible = false">取 消</el-button>
        <el-button type="primary" :loading="dialog.saving" @click="onSave">保 存</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup>
import { computed, h, onMounted, reactive, ref } from 'vue';
import { ElMessage, ElMessageBox, ElTag } from 'element-plus';
import { accommodationApi } from '../api/accommodation';
import { roomApi } from '../api/room';
import QtIcon from '../components/QtIcon.vue';

/** 值标签：好值绿、坏值黄、空显示 — */
const ValueTag = (props) => {
    if (!props.value) return h('span', { class: 'cell-muted' }, '—');
    return h(ElTag, {
        type: props.value === props.good ? 'success' : 'warning',
        disableTransitions: true,
        size: 'small',
    }, () => props.value);
};
ValueTag.props = ['value', 'good'];

const rows = ref([]);
const total = ref(0);
const loading = ref(false);
const rooms = ref([]);
const query = reactive({ tab: 'todo', keyword: '', page: 1, pageSize: 10 });

/** 下拉显示剩余床位，如「101（3/4 人）」 */
const roomLabel = (r) => (r.beds ? `${r.room_no}（${r.living_count ?? 0}/${r.beds} 人）` : r.room_no);
const roomFull = (r) => {
    if (dialog.isEdit) return false;
    return !r.beds || (r.living_count ?? 0) >= r.beds;
};

async function load(page = 1) {
    query.page = page;
    loading.value = true;
    try {
        const res = await accommodationApi.people(query);
        rows.value = res.data.list || [];
        total.value = res.data.total || 0;
    } finally {
        loading.value = false;
    }
}
function search() { load(1); }
function onTabChange() { load(1); }

// ============ 详情弹窗 ============
const showDialog = reactive({ visible: false });
const detail = ref({});
async function openShow(row) {
    const res = await accommodationApi.show(row.id);
    detail.value = res.data || {};
    showDialog.visible = true;
}

// ============ 导入 / 导出 ============
const importDialog = reactive({ visible: false, title: '', saving: false, kind: 'room' });
const importFile = ref(null);
const importResult = ref(null);
const uploadRef = ref();

const importMessage = computed(() => {
    const r = importResult.value;
    if (!r) return '';
    return r.message || `已导入 ${r.imported || 0} 条${r.skipped ? '，跳过重复 ' + r.skipped + ' 条' : ''}`;
});

function onImportCommand(cmd) {
    // 模板下载：tpl-room / tpl-person 直接触发下载，不打开导入弹窗
    if (cmd === 'tpl-room' || cmd === 'tpl-person') {
        downloadTemplate(cmd === 'tpl-room' ? 'room' : 'person');
        return;
    }
    importDialog.kind = cmd;
    importDialog.title = cmd === 'room' ? '导入房源（excel）' : '导入住宿人（excel）';
    importFile.value = null;
    importResult.value = null;
    importDialog.visible = true;
}
function onFileChange(file) { importFile.value = file.raw; }
function onExceed(files) { ElMessage.warning('一次只能上传一个文件'); }

/** 下载导入模板：kind=room|person；导入弹窗内按钮与导入下拉共用 */
async function downloadTemplate(kind) {
    try {
        const isRoom = kind === 'room';
        const res = isRoom ? await roomApi.template() : await accommodationApi.template();
        const blob = res instanceof Blob ? res : new Blob([res]);
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = isRoom ? '房源导入模板.xlsx' : '住宿导入模板.xlsx';
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        URL.revokeObjectURL(url);
    } catch {
        ElMessage.error('模板下载失败');
    }
}
function onDownloadTemplate() { downloadTemplate(importDialog.kind); }

async function onImportSubmit() {
    if (!importFile.value) return;
    importDialog.saving = true;
    try {
        const fd = new FormData();
        fd.append('file', importFile.value);
        const res = importDialog.kind === 'room'
            ? await roomApi.import(fd)
            : await accommodationApi.import(fd);
        importResult.value = res.data || res;
        ElMessage.success(res.message || '导入完成');
        load(1);
    } catch (e) {
        importResult.value = e?.data ? { ...e.data } : null;
        ElMessage.error(e?.message || '导入失败');
    } finally {
        importDialog.saving = false;
    }
}

async function onExportCommand(cmd) {
    try {
        const res = cmd === 'room'
            ? await roomApi.export({})
            : await accommodationApi.export({ keyword: query.keyword || undefined });
        const blob = res instanceof Blob ? res : new Blob([res]);
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = cmd === 'room' ? '房源信息导出.xlsx' : '住宿信息导出.xlsx';
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        URL.revokeObjectURL(url);
        ElMessage.success('导出成功');
    } catch {
        ElMessage.error('导出失败，请重试');
    }
}

// ============ 登记 / 编辑弹窗 ============
const formRef = ref();
const dialog = reactive({ visible: false, isEdit: false, saving: false, editId: null, showTabs: true });

const form = reactive({
    biz_type: 'checkin',
    room_id: null,
    original_room_id: null,
    original_room_no: '',
    source_id: null,
    lockRoom: false,
    student_no: '', name: '', passport_no: '', nationality: '', gender: '',
    student_category: '', student_status: '', grade: '', leave_year: '',
    college: '', major: '', class_name: '', contact: '', bed_standard: '',
    funding_source: '', room_type: '', schooling: '',
    check_in_at: '', check_out_at: '',
    safety_duty_status: '', furniture_confirm: '', foreigner_registration: '',
    mattress: '', bedding: '', access_control: '', agreement_status: '',
    has_checkout_order: null, is_belongings_cleared: null, furniture_state: '',
    access_action: '', has_transfer_application: null,
    is_procedure_done: false, remark: '',
});

const dialogTitle = computed(() => {
    if (dialog.isEdit) return '编辑住宿信息';
    return { checkin: '新增住宿登记', transfer: '新增调宿登记', checkout: '新增退宿登记' }[form.biz_type] || '新增住宿登记';
});

const agreementItems = computed({
    get() {
        return [
            ...(form.safety_duty_status === 'signed' ? ['safety'] : []),
            ...(form.furniture_confirm === 'signed' ? ['furniture'] : []),
            ...(form.agreement_status === 'signed' ? ['agreement'] : []),
        ];
    },
    set(val) {
        form.safety_duty_status = val.includes('safety') ? 'signed' : 'unsigned';
        form.furniture_confirm = val.includes('furniture') ? 'signed' : 'unsigned';
        form.agreement_status = val.includes('agreement') ? 'signed' : 'unsigned';
    },
});

const rules = {
    student_no: [{ required: true, message: '请填写学号', trigger: 'blur' }],
    name: [{ required: true, message: '请填写姓名', trigger: 'blur' }],
    room_id: [{ required: true, message: '请选择房间号', trigger: 'change' }],
    gender: [{ required: true, message: '请选择性别', trigger: 'change' }],
    check_in_at: [{ required: true, message: '请选择时间', trigger: 'change' }],
    check_out_at: [{ required: true, message: '请选择退宿时间', trigger: 'change' }],
};

function resetForm() {
    Object.assign(form, {
        biz_type: 'checkin', room_id: null, original_room_id: null, original_room_no: '', source_id: null, lockRoom: false,
        student_no: '', name: '', passport_no: '', nationality: '', gender: '',
        student_category: '', student_status: '', grade: '', leave_year: '',
        college: '', major: '', class_name: '', contact: '', bed_standard: '',
        funding_source: '', room_type: '', schooling: '',
        check_in_at: '', check_out_at: '',
        safety_duty_status: '', furniture_confirm: '', foreigner_registration: '',
        mattress: '', bedding: '', access_control: '', agreement_status: '',
        has_checkout_order: null, is_belongings_cleared: null, furniture_state: '',
        access_action: '', has_transfer_application: null,
        is_procedure_done: false, remark: '',
    });
}

/** 新增：安排入住（房间号自选） */
function openCreate(biz = 'checkin', room = null) {
    dialog.isEdit = false;
    dialog.editId = null;
    dialog.showTabs = !room;
    resetForm();
    form.biz_type = biz;
    if (room) {
        form.room_id = room.id;
        form.lockRoom = true;
    }
    form.check_in_at = new Date().toISOString().slice(0, 10);
    dialog.visible = true;
}

/** 编辑：带回全部档案字段，房间锁定为原房间 */
function openEdit(row) {
    dialog.isEdit = true;
    dialog.editId = row.id;
    dialog.showTabs = false;
    resetForm();
    Object.assign(form, {
        biz_type: row.biz_type, room_id: row.room_id, source_id: row.id, lockRoom: true,
        student_no: row.student_no, name: row.name,
        passport_no: row.passport_no || '', nationality: row.nationality || '', gender: row.gender,
        student_category: row.student_category || '', student_status: row.student_status || '',
        grade: row.grade || '', leave_year: row.leave_year || '',
        college: row.college || '', major: row.major || '', class_name: row.class_name || '',
        contact: row.contact || '', bed_standard: row.bed_standard || '',
        funding_source: row.funding_source || '', room_type: row.room_type || '', schooling: row.schooling || '',
        check_in_at: row.check_in_at || '', check_out_at: row.check_out_at || '',
        safety_duty_status: row.safety_duty_status || '', furniture_confirm: row.furniture_confirm || '',
        foreigner_registration: row.foreigner_registration || '', mattress: row.mattress || '',
        bedding: row.bedding || '', access_control: row.access_control || '', agreement_status: row.agreement_status || '',
        has_checkout_order: row.has_checkout_order, is_belongings_cleared: row.is_belongings_cleared,
        furniture_state: row.furniture_state || '', access_action: row.access_action || '',
        has_transfer_application: row.has_transfer_application,
        is_procedure_done: !!row.is_procedure_done, remark: row.remark || '',
    });
    dialog.visible = true;
}

function buildPayload() {
    return {
        biz_type: form.biz_type,
        room_id: form.room_id,
        student_no: form.student_no,
        name: form.name,
        passport_no: form.passport_no || null,
        nationality: form.nationality || null,
        gender: form.gender,
        student_category: form.student_category || null,
        student_status: form.student_status || null,
        grade: form.grade || null,
        leave_year: form.leave_year ? Number(form.leave_year) : null,
        college: form.college || null,
        major: form.major || null,
        class_name: form.class_name || null,
        contact: form.contact || null,
        bed_standard: form.bed_standard || null,
        funding_source: form.funding_source || null,
        room_type: form.room_type || null,
        schooling: form.schooling || null,
        check_in_at: form.check_in_at || null,
        check_out_at: form.check_out_at || null,
        safety_duty_status: form.safety_duty_status || null,
        furniture_confirm: form.furniture_confirm || null,
        foreigner_registration: form.foreigner_registration || null,
        mattress: form.mattress || null,
        bedding: form.bedding || null,
        access_control: form.access_control || null,
        agreement_status: form.agreement_status || null,
        has_checkout_order: form.has_checkout_order,
        is_belongings_cleared: form.is_belongings_cleared,
        furniture_state: form.furniture_state || null,
        access_action: form.access_action || null,
        has_transfer_application: form.has_transfer_application,
        is_procedure_done: !!form.is_procedure_done,
        remark: form.remark || null,
    };
}

async function onSave() {
    await formRef.value.validate();
    dialog.saving = true;
    try {
        if (dialog.isEdit) {
            await accommodationApi.update(dialog.editId, buildPayload());
            ElMessage.success('已保存');
        } else {
            const res = await accommodationApi.store(buildPayload());
            ElMessage.success(res.message || '已保存');
        }
        dialog.visible = false;
        load(1);
    } catch (e) {
        if (e?.data?.errors) {
            const errs = e.data.errors;
            formRef.value.fields?.forEach((f) => {
                const msg = errs[f.prop]?.[0];
                if (msg) { f.validateMessage = msg; f.validateState = 'error'; }
            });
        }
    } finally {
        dialog.saving = false;
    }
}

async function onHandover(row) {
    await ElMessageBox.confirm(
        `确定交接 ${row.room_no || '—'} ${row.name} 的住宿记录吗？交接后将通知次日值班人员。`,
        '交接确认', { type: 'info' }
    );
    const res = await accommodationApi.handover(row.id);
    ElMessage.success(res.message || '交接完成');
    load(1);
}

onMounted(async () => {
    const opt = await roomApi.all({ type: 'dorm' });
    rooms.value = opt.data || [];
    load();
});
</script>

<style scoped>
.acm-tabs { display: flex; align-items: center; gap: 14px; margin-bottom: 14px; }
.acm-tab-tip { font-size: 12px; color: var(--text-muted); }
.cell-muted { color: var(--text-muted); }
.acm-desc :deep(.el-descriptions__label) { width: 140px; font-weight: 500; }
.acm-import { padding: 4px 0; }
.acm-import-tip { font-size: 13px; color: var(--text-muted); margin: 0 0 8px; }
.acm-upload { margin-top: 14px; }
.acm-upload-tip { font-size: 12px; color: var(--text-muted); margin-top: 6px; }
.acm-import-result { margin-top: 16px; }
.acm-import-errors { margin-top: 8px; max-height: 160px; overflow: auto; font-size: 12px; color: var(--text-muted); line-height: 1.8; }
</style>
