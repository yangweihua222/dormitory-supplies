<template>
  <div class="qt-page">
    <!-- 顶部：统计 -->
    <div class="rg-stats">
      <div class="rg-stat"><div class="rg-stat-n">{{ gridStats.total }}</div><div class="rg-stat-l">房间总数</div></div>
      <div class="rg-stat s-full"><div class="rg-stat-n">{{ gridStats.full }}</div><div class="rg-stat-l">已住满</div></div>
      <div class="rg-stat s-partial"><div class="rg-stat-n">{{ gridStats.partial }}</div><div class="rg-stat-l">未住满</div></div>
      <div class="rg-stat s-empty"><div class="rg-stat-n">{{ gridStats.empty }}</div><div class="rg-stat-l">空房</div></div>
      <div class="rg-stat"><div class="rg-stat-n">{{ gridStats.occupied }} / {{ gridStats.beds }}</div><div class="rg-stat-l">已住 / 总床位</div></div>
      <div class="rg-stat s-rate"><div class="rg-stat-n">{{ occupancyRate }}%</div><div class="rg-stat-l">入住率</div></div>
    </div>

    <!-- 网格筛选条 -->
    <div class="qt-filter-bar">
      <div class="qt-filter">
        <span class="qt-filter-label">楼层</span>
        <el-select v-model="gq.floor" placeholder="全部" clearable style="width:120px">
          <el-option v-for="f in floors" :key="f" :label="f + ' 层'" :value="f" />
        </el-select>
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">房间性别</span>
        <el-select v-model="gq.gender" placeholder="全部" clearable style="width:110px">
          <el-option v-for="g in genders" :key="g" :label="g" :value="g" />
        </el-select>
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">宿舍类型</span>
        <el-select v-model="gq.dorm_type" placeholder="全部" clearable style="width:150px">
          <el-option v-for="t in dormTypes" :key="t" :label="t" :value="t" />
        </el-select>
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">状态</span>
        <el-select v-model="gq.state" placeholder="全部" clearable style="width:120px">
          <el-option label="未住满" value="partial" /><el-option label="已住满" value="full" />
          <el-option label="空房" value="empty" />
        </el-select>
      </div>
      <div class="qt-filter">
        <span class="qt-filter-label">房间号</span>
        <el-input v-model.trim="gq.room_no" placeholder="搜索" clearable style="width:130px" @keyup.enter="loadGrid" />
      </div>
      <el-button type="primary" @click="loadGrid"><QtIcon name="search" :size="13" />&nbsp;查询</el-button>
      <el-dropdown @command="onImportCommand">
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
      <el-dropdown @command="onRoomExportCommand">
        <el-button>导出<QtIcon name="chevron" :size="12" /></el-button>
        <template #dropdown>
          <el-dropdown-menu>
            <el-dropdown-item command="room">导出房源</el-dropdown-item>
            <el-dropdown-item command="person">导出住宿人</el-dropdown-item>
          </el-dropdown-menu>
        </template>
      </el-dropdown>
      <el-button type="primary" plain @click="openArrangeCheckin"><QtIcon name="plus" :size="13" />&nbsp;安排入住</el-button>
      <el-button type="primary" @click="openCreate"><QtIcon name="plus" :size="13" />&nbsp;添加房源</el-button>
      <div class="rg-legend">
        <span><i class="rg-dot s-partial"></i>未住满</span>
        <span><i class="rg-dot s-full"></i>已住满</span>
        <span><i class="rg-dot s-empty"></i>空房</span>
      </div>
    </div>

    <!-- 网格视图（唯一视图） -->
    <div v-loading="gridLoading">
      <div v-for="grp in gridFloors" :key="grp.floor" class="rg-floor">
        <div class="rg-floor-h">
          <span class="rg-floor-badge">{{ grp.floor == null ? '未分层' : grp.floor + ' 层' }}</span>
          <span class="rg-floor-cnt">{{ grp.rooms.length }} 间</span>
          <span class="rg-floor-line"></span>
        </div>
        <div class="rg-grid">
          <div v-for="r in grp.rooms" :key="r.id" class="rg-room" :class="'rg-' + r.state"
               @click="openBeds(r)">
            <span v-if="r.gender" class="rg-gender" :class="r.gender === '女' ? 'f' : 'm'">{{ r.gender }}</span>
            <div class="rg-room-no">{{ r.room_no }}</div>
            <div class="rg-room-type" :title="r.dorm_type || ''">{{ r.dorm_type || '—' }}</div>
            <div class="rg-room-occ">{{ r.occupied + ' / ' + r.beds }}</div>
            <div class="rg-bar"><i :style="{width: r.beds ? Math.min(100, r.occupied / r.beds * 100) + '%' : '0%'}"></i></div>
            <div class="rg-room-ops">
              <el-button link size="small" type="primary" title="编辑房源" @click.stop="openEdit(r)"><QtIcon name="edit" :size="13" /></el-button>
              <el-button link size="small" type="danger" title="删除房源" @click.stop="onDelete(r)"><QtIcon name="trash" :size="13" /></el-button>
            </div>
          </div>
        </div>
      </div>
      <el-empty v-if="!gridFloors.length && !gridLoading" description="暂无符合条件的房间" />
    </div>

    <!-- 新增/编辑弹窗（字段严格按 房源信息.xlsx 的 10 列） -->
    <el-dialog v-model="dialog.visible" :title="dialog.isEdit ? '编辑房源' : '添加房源'"
      width="620px" :close-on-click-modal="false" destroy-on-close>
      <el-form ref="formRef" :model="form" :rules="rules" label-width="120px">
        <el-form-item label="房间号" prop="room_no">
          <el-input v-model.trim="form.room_no" placeholder="如：302" />
        </el-form-item>
        <el-form-item label="房间性别" prop="gender">
          <el-select v-model="form.gender" placeholder="请选择" clearable style="width:100%">
            <el-option v-for="g in genders" :key="g" :label="g" :value="g" />
          </el-select>
        </el-form-item>
        <el-form-item label="床位数" prop="beds">
          <el-input-number v-model="form.beds" :min="0" :max="99" />
        </el-form-item>
        <el-form-item label="住宿标准" prop="lodging_standard">
          <el-input v-model="form.lodging_standard" placeholder="请输入住宿标准" />
        </el-form-item>
        <el-form-item label="宿舍类型名称" prop="dorm_type">
          <el-select v-model="form.dorm_type" placeholder="请选择或填写" filterable allow-create clearable style="width:100%">
            <el-option v-for="t in dormTypes" :key="t" :label="t" :value="t" />
          </el-select>
        </el-form-item>
        <el-form-item label="楼层" prop="floor">
          <el-input-number v-model="form.floor" :min="0" :max="200" controls-position="right" />
        </el-form-item>
        <el-form-item label="房间面积(平米)" prop="area">
          <el-input-number v-model="form.area" :min="0" :precision="2" controls-position="right" />
        </el-form-item>
        <el-form-item label="是否加长床位" prop="extended_bed">
          <el-switch v-model="form.extended_bed" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="dialog.visible = false">取 消</el-button>
        <el-button type="primary" :loading="dialog.saving" @click="onSave">保 存</el-button>
      </template>
    </el-dialog>

    <!-- 房间床位窗 -->
    <el-dialog v-model="bedsDialog.visible" width="720px" :close-on-click-modal="false" destroy-on-close>
      <template #header>
        <div class="rg-beds-title">
          <span>房间 {{ bedsInfo.room_no }}</span>
          <el-tag size="small" type="info">{{ bedsInfo.occupied }} / {{ bedsInfo.beds }} 已住</el-tag>
          <span class="rg-beds-ops">
            <el-button size="small" type="success" plain @click="openArrangeCheckin(bedsInfo.room)">安排入住</el-button>
          </span>
        </div>
      </template>
      <div v-loading="bedsDialog.loading">
        <div class="rg-beds-grid">
          <div v-for="b in bedsInfo.bed_list" :key="b.bed_no" class="rg-bed"
               :class="b.occupied ? 'used' : 'free'"
               :title="b.occupied ? '' : '点击安排入住'"
               @click="!b.occupied && openArrangeCheckin(bedsInfo.room, b.bed_no)">
            <template v-if="b.occupied && b.student">
              <div class="rg-bed-no">床位 {{ b.bed_no }} · {{ b.student.stay_status_label || '待入住' }}</div>
              <div class="rg-bed-name">{{ b.student.name }}
                <span class="rg-bed-sex">{{ b.student.gender_label || b.student.gender }}</span></div>
              <div class="rg-bed-line">{{ b.student.student_no }}</div>
              <div class="rg-bed-line" v-if="b.student.nationality">国籍：{{ b.student.nationality }}</div>
              <div class="rg-bed-ops">
                <a @click="openPersonShow(b.student)">详情</a>
                <a @click="openPersonEdit(b.student)">编辑</a>
                <a @click="openPersonTransfer(b.student, bedsInfo.room)">调宿</a>
                <a @click="openPersonCheckout(b.student, bedsInfo.room)">退宿</a>
                <a class="danger" @click="onPersonDelete(b.student)">删除</a>
              </div>
            </template>
            <template v-else-if="b.occupied">
              <div class="rg-bed-no">床位 {{ b.bed_no }} · 办理中</div>
              <div class="rg-bed-name">已占用</div>
            </template>
            <template v-else>
              <div class="rg-bed-free">○ 床位 {{ b.bed_no }} · 空闲</div>
              <div class="rg-bed-add-tip">点击安排入住</div>
            </template>
          </div>
        </div>
        <div class="rg-room-info">
          <div class="rg-sec-t">房源信息</div>
          <el-descriptions :column="1" border size="small" class="rg-field-tbl">
            <el-descriptions-item label="房间号">{{ bedsInfo.room?.room_no ?? '—' }}</el-descriptions-item>
            <el-descriptions-item label="房间性别">{{ bedsInfo.room?.gender || '—' }}</el-descriptions-item>
            <el-descriptions-item label="床位数">{{ bedsInfo.room?.beds ?? '—' }}</el-descriptions-item>
            <el-descriptions-item label="住宿标准">{{ bedsInfo.room?.lodging_standard ?? '—' }}</el-descriptions-item>
            <el-descriptions-item label="宿舍类型名称">{{ bedsInfo.room?.dorm_type || '—' }}</el-descriptions-item>
            <el-descriptions-item label="楼层">{{ bedsInfo.room?.floor != null ? bedsInfo.room.floor + ' 层' : '—' }}</el-descriptions-item>
            <el-descriptions-item label="房间面积(平米)">{{ bedsInfo.room?.area || '—' }}</el-descriptions-item>
            <el-descriptions-item label="是否加长床位">{{ bedsInfo.room?.extended_bed ? '是' : '否' }}</el-descriptions-item>
            <el-descriptions-item label="操作人">{{ bedsInfo.room?.updated_by_name || '—' }}</el-descriptions-item>
            <el-descriptions-item label="修改时间">{{ bedsInfo.room?.updated_at || '—' }}</el-descriptions-item>
          </el-descriptions>
        </div>
      </div>
    </el-dialog>

    <!-- 人员详情弹窗（只读档案） -->
    <el-dialog v-model="personDialog.showVisible" title="住宿人员详情" width="880px" destroy-on-close>
      <el-descriptions :column="2" border class="acm-desc">
        <el-descriptions-item label="姓名">{{ personDetail.name || '—' }}</el-descriptions-item>
        <el-descriptions-item label="学号">{{ personDetail.student_no || '—' }}</el-descriptions-item>
        <el-descriptions-item label="性别">{{ personDetail.gender_label || '—' }}</el-descriptions-item>
        <el-descriptions-item label="国籍">{{ personDetail.nationality || '—' }}</el-descriptions-item>
        <el-descriptions-item label="护照号">{{ personDetail.passport_no || '—' }}</el-descriptions-item>
        <el-descriptions-item label="学生类别">{{ personDetail.student_category || '—' }}</el-descriptions-item>
        <el-descriptions-item label="学生状态">{{ personDetail.student_status || '—' }}</el-descriptions-item>
        <el-descriptions-item label="年级">{{ personDetail.grade || '—' }}</el-descriptions-item>
        <el-descriptions-item label="离校年度">{{ personDetail.leave_year || '—' }}</el-descriptions-item>
        <el-descriptions-item label="联系方式">{{ personDetail.contact || '—' }}</el-descriptions-item>
        <el-descriptions-item label="学院">{{ personDetail.college || '—' }}</el-descriptions-item>
        <el-descriptions-item label="专业">{{ personDetail.major || '—' }}</el-descriptions-item>
        <el-descriptions-item label="学制">{{ personDetail.schooling || '—' }}</el-descriptions-item>
        <el-descriptions-item label="班级">{{ personDetail.class_name || '—' }}</el-descriptions-item>
        <el-descriptions-item label="房间号">{{ personDetail.room_no || '—' }}</el-descriptions-item>
        <el-descriptions-item label="床位号">{{ personDetail.bed_no ? personDetail.bed_no + '号床' : '—' }}</el-descriptions-item>
        <el-descriptions-item label="入住时间">{{ personDetail.check_in_at || '—' }}</el-descriptions-item>
        <el-descriptions-item label="退宿时间">{{ personDetail.check_out_at || '—' }}</el-descriptions-item>
        <el-descriptions-item label="住宿状态">{{ personDetail.stay_status_label || '—' }}</el-descriptions-item>
        <el-descriptions-item label="床位标准">{{ personDetail.bed_standard || '—' }}</el-descriptions-item>
        <el-descriptions-item label="经费来源">{{ personDetail.funding_source || '—' }}</el-descriptions-item>
        <el-descriptions-item label="房间类型">{{ personDetail.room_type || '—' }}</el-descriptions-item>
        <el-descriptions-item label="操作人">{{ personDetail.created_by_name || '—' }}</el-descriptions-item>
        <el-descriptions-item label="协议签署" :span="2">
          <el-checkbox-group :model-value="personDetailAgreementItems" disabled>
            <el-checkbox value="safety">安全员责任书</el-checkbox>
            <el-checkbox value="furniture">家具确认单</el-checkbox>
            <el-checkbox value="agreement">住宿协议状态</el-checkbox>
          </el-checkbox-group>
        </el-descriptions-item>
        <el-descriptions-item label="外国人住宿登记">{{ personDetail.foreigner_label || '—' }}</el-descriptions-item>
        <el-descriptions-item label="床垫">{{ personDetail.mattress_label || '—' }}</el-descriptions-item>
        <el-descriptions-item label="床品">{{ personDetail.bedding_label || '—' }}</el-descriptions-item>
        <el-descriptions-item label="门禁系统">{{ personDetail.access_control_label || '—' }}</el-descriptions-item>
        <el-descriptions-item label="家具">{{ personDetail.furniture_state_label || '—' }}</el-descriptions-item>
        <el-descriptions-item label="手续办理是否完成">{{ personDetail.is_procedure_done_label || '—' }}</el-descriptions-item>
        <el-descriptions-item label="备注" :span="2">{{ personDetail.remark || '—' }}</el-descriptions-item>
      </el-descriptions>
      <template #footer><el-button @click="personDialog.showVisible = false">关 闭</el-button></template>
    </el-dialog>

    <!-- 住宿登记弹窗（安排入住 / 编辑人 / 调宿 / 退宿复用） -->
    <el-dialog v-model="personDialog.formVisible" :title="personDialog.formTitle"
      :width="(personDialog.mode === 'checkin' || personDialog.mode === 'edit') ? '960px' : '640px'"
      :close-on-click-modal="false" destroy-on-close>
      <el-form ref="personFormRef" :model="personForm" :rules="personRules" label-width="110px">
        <!-- 安排入住 / 编辑：全字段 -->
        <el-row v-if="personDialog.mode === 'checkin' || personDialog.mode === 'edit'" :gutter="16">
          <el-col :span="12">
            <el-form-item label="学号" prop="student_no"><el-input v-model.trim="personForm.student_no" placeholder="请输入" /></el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="姓名" prop="name"><el-input v-model.trim="personForm.name" placeholder="请输入" /></el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="性别" prop="gender">
              <el-radio-group v-model="personForm.gender"><el-radio value="male">男</el-radio><el-radio value="female">女</el-radio></el-radio-group>
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="学生类别">
              <el-select v-model="personForm.student_category" clearable placeholder="选填" style="width:100%">
                <el-option v-for="v in ['本科','硕士','博士','非学历']" :key="v" :label="v" :value="v" />
              </el-select>
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="学生状态">
              <el-select v-model="personForm.student_status" clearable placeholder="选填" style="width:100%">
                <el-option v-for="v in ['在读','复学']" :key="v" :label="v" :value="v" />
              </el-select>
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="年级"><el-input v-model.trim="personForm.grade" placeholder="选填，如 2026" /></el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="离校年度"><el-input v-model.trim="personForm.leave_year" placeholder="选填，如 2029" /></el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="国籍"><el-input v-model.trim="personForm.nationality" placeholder="选填" /></el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="护照号"><el-input v-model.trim="personForm.passport_no" placeholder="选填" /></el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="联系方式"><el-input v-model.trim="personForm.contact" placeholder="选填" /></el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="学院"><el-input v-model.trim="personForm.college" placeholder="选填" /></el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="专业"><el-input v-model.trim="personForm.major" placeholder="选填" /></el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="班级"><el-input v-model.trim="personForm.class_name" placeholder="选填" /></el-form-item>
          </el-col>
          <!-- 房间/住宿字段：两列，按 楼层→房间号→床位号→房间编码→床位标准→房间类型→经费来源→住宿状态→入住时间→退宿时间 -->
          <el-col :span="12">
            <el-form-item label="楼层" prop="floor">
              <el-select v-model="roomFloor" clearable filterable placeholder="先选楼层" style="width:100%" :disabled="personDialog.mode === 'edit'" @change="onRoomFloorChange">
                <el-option v-for="f in floors" :key="f" :label="f + ' 层'" :value="f" />
              </el-select>
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="房间号" prop="room_id">
              <el-select v-model="personForm.room_id" :placeholder="roomFloor != null ? (roomFloor + ' 层的房间') : '请选择房间'" style="width:100%" filterable :disabled="personDialog.mode === 'edit'" @change="onRoomChange">
                <el-option v-for="r in filteredRooms" :key="r.id" :label="r.room_no + '（' + (r.living_count||0) + '/' + r.beds + ' 人）'" :value="r.id" :disabled="!r.beds || (r.living_count||0) >= r.beds" />
              </el-select>
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="床位号" prop="bed_no">
              <el-select v-model="personForm.bed_no" clearable filterable placeholder="先选房间" style="width:100%">
                <el-option v-for="b in bedOptions" :key="b.bed_no" :label="b.label" :value="b.bed_no" :disabled="b.occupied" />
              </el-select>
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="房间编码"><el-input :model-value="selectedRoom.room_code || ''" placeholder="选择房间后带出" disabled /></el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="床位标准"><el-input :model-value="selectedRoom.lodging_standard ?? ''" placeholder="选择房间后带出" disabled /></el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="房间类型"><el-input :model-value="selectedRoom.dorm_type || ''" placeholder="选择房间后带出" disabled /></el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="经费来源">
              <el-select v-model="personForm.funding_source" clearable placeholder="选填" style="width:100%">
                <el-option v-for="v in ['自费','奖学金生']" :key="v" :label="v" :value="v" />
              </el-select>
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="住宿状态">
              <el-select v-model="personForm.stay_status" placeholder="请选择" style="width:100%">
                <el-option v-for="s in stayStatusOptions" :key="s.value" :label="s.label" :value="s.value" />
              </el-select>
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="入住时间" prop="check_in_at">
              <el-date-picker v-model="personForm.check_in_at" type="date" value-format="YYYY-MM-DD" style="width:100%" />
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="退宿时间" prop="check_out_at">
              <el-date-picker v-model="personForm.check_out_at" type="date" value-format="YYYY-MM-DD" style="width:100%" />
            </el-form-item>
          </el-col>
          <!-- 与住宿管理编辑表单统一的 6 类字段 -->
          <el-col :span="12">
            <el-form-item label="门禁系统">
              <el-radio-group v-model="personForm.access_control">
                <el-radio value="authorized">已授权</el-radio><el-radio value="unauthorized">未授权</el-radio>
              </el-radio-group>
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="外国人住宿登记">
              <el-radio-group v-model="personForm.foreigner_registration">
                <el-radio value="registered">已登记</el-radio><el-radio value="unregistered">未登记</el-radio>
              </el-radio-group>
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="床垫">
              <el-radio-group v-model="personForm.mattress">
                <el-radio value="issued">已发</el-radio><el-radio value="unissued">未发</el-radio>
              </el-radio-group>
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="床品">
              <el-radio-group v-model="personForm.bedding">
                <el-radio value="purchased">已购</el-radio><el-radio value="unpurchased">未购</el-radio>
              </el-radio-group>
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="协议签署">
              <el-checkbox-group v-model="personAgreementItems">
                <el-checkbox value="safety">安全员责任书</el-checkbox>
                <el-checkbox value="furniture">家具确认单</el-checkbox>
                <el-checkbox value="agreement">住宿协议状态</el-checkbox>
              </el-checkbox-group>
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="手续办理是否完成">
              <el-radio-group v-model="personForm.is_procedure_done">
                <el-radio :value="true">是</el-radio><el-radio :value="false">否</el-radio>
              </el-radio-group>
            </el-form-item>
          </el-col>
          <el-col :span="24">
            <el-form-item label="备注"><el-input v-model.trim="personForm.remark" type="textarea" :rows="2" placeholder="选填" /></el-form-item>
          </el-col>
        </el-row>

        <!-- 调宿：精简字段 -->
        <el-row v-else-if="personDialog.mode === 'transfer'" :gutter="16">
          <el-col :span="12">
            <el-form-item label="学号"><el-input :model-value="personForm.student_no" disabled /></el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="姓名"><el-input :model-value="personForm.name" disabled /></el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="原房间号"><el-input :model-value="personForm.from_room_no || '—'" disabled /></el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="楼层">
              <el-select v-model="roomFloor" clearable filterable placeholder="先选楼层" style="width:100%" @change="onRoomFloorChange">
                <el-option v-for="f in floors" :key="f" :label="f + ' 层'" :value="f" />
              </el-select>
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="目标房间" prop="room_id">
              <el-select v-model="personForm.room_id" :placeholder="roomFloor != null ? (roomFloor + ' 层的房间') : '请选择新房间'" style="width:100%" filterable @change="onRoomChange">
                <el-option v-for="r in filteredRooms" :key="r.id" :label="r.room_no + '（' + (r.living_count||0) + '/' + r.beds + ' 人）'" :value="r.id" :disabled="!r.beds || (r.living_count||0) >= r.beds" />
              </el-select>
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="床位号" prop="bed_no">
              <el-select v-model="personForm.bed_no" clearable filterable placeholder="选择房间后选床位" style="width:100%">
                <el-option v-for="b in bedOptions" :key="b.bed_no" :label="b.label" :value="b.bed_no" :disabled="b.occupied" />
              </el-select>
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="调宿时间" prop="check_in_at">
              <el-date-picker v-model="personForm.check_in_at" type="date" value-format="YYYY-MM-DD" style="width:100%" />
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="调整申请">
              <el-radio-group v-model="personForm.has_transfer_application">
                <el-radio :value="true">有</el-radio><el-radio :value="false">无</el-radio>
              </el-radio-group>
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="物品清理完成">
              <el-radio-group v-model="personForm.is_belongings_cleared">
                <el-radio :value="true">是</el-radio><el-radio :value="false">否</el-radio>
              </el-radio-group>
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="家具">
              <el-radio-group v-model="personForm.furniture_state">
                <el-radio value="complete">齐全完好</el-radio><el-radio value="missing">家具缺失</el-radio><el-radio value="damaged">家具破损</el-radio>
              </el-radio-group>
            </el-form-item>
          </el-col>
          <el-col :span="24">
            <el-form-item label="备注"><el-input v-model.trim="personForm.remark" type="textarea" :rows="2" placeholder="选填" /></el-form-item>
          </el-col>
        </el-row>

        <!-- 退宿：精简字段 -->
        <el-row v-else-if="personDialog.mode === 'checkout'" :gutter="16">
          <el-col :span="12">
            <el-form-item label="学号"><el-input :model-value="personForm.student_no" disabled /></el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="姓名"><el-input :model-value="personForm.name" disabled /></el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="房间号"><el-input :model-value="personForm.room_no || '—'" disabled /></el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="退宿时间" prop="check_out_at">
              <el-date-picker v-model="personForm.check_out_at" type="date" value-format="YYYY-MM-DD" style="width:100%" />
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="退宿转单">
              <el-radio-group v-model="personForm.has_checkout_order">
                <el-radio :value="true">有</el-radio><el-radio :value="false">无</el-radio>
              </el-radio-group>
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="物品清理完成">
              <el-radio-group v-model="personForm.is_belongings_cleared">
                <el-radio :value="true">是</el-radio><el-radio :value="false">否</el-radio>
              </el-radio-group>
            </el-form-item>
          </el-col>
          <el-col :span="12">
            <el-form-item label="家具">
              <el-radio-group v-model="personForm.furniture_state">
                <el-radio value="complete">齐全完好</el-radio><el-radio value="missing">家具缺失</el-radio><el-radio value="damaged">家具破损</el-radio>
              </el-radio-group>
            </el-form-item>
          </el-col>
          <el-col :span="24">
            <el-form-item label="备注"><el-input v-model.trim="personForm.remark" type="textarea" :rows="2" placeholder="选填" /></el-form-item>
          </el-col>
        </el-row>
      </el-form>
      <template #footer>
        <el-button @click="personDialog.formVisible = false">取 消</el-button>
        <el-button type="primary" :loading="personDialog.saving" @click="onPersonSave">保 存</el-button>
      </template>
    </el-dialog>

    <!-- 导入弹窗 -->
    <el-dialog v-model="importDialog.visible" :title="importDialog.title" width="520px" destroy-on-close>
      <div class="acm-import">
        <p class="acm-import-tip">上传 Excel 后系统自动解析入库，按判重规则跳过已存在记录。</p>
        <el-button link type="primary" @click="onDownloadTemplate">下载导入模板</el-button>
        <el-upload :auto-upload="false" :limit="1" accept=".xlsx,.xls" :on-change="onImportFileChange">
          <el-button type="primary" plain>选择 Excel 文件</el-button>
          <template #tip><div class="acm-upload-tip">支持 .xlsx / .xls，单次一个文件</div></template>
        </el-upload>
        <div v-if="importResult" class="acm-import-result">
          <el-alert :title="importResult.message || '导入完成'" :type="importResult.errors?.length ? 'warning' : 'success'" :closable="false" show-icon />
          <div v-if="importResult.errors?.length" class="acm-import-errors">
            <div v-for="(e, i) in importResult.errors.slice(0, 10)" :key="i">{{ e }}</div>
          </div>
        </div>
      </div>
      <template #footer>
        <el-button @click="importDialog.visible = false">取 消</el-button>
        <el-button type="primary" :loading="importDialog.saving" :disabled="!importFile" @click="onImportSubmit">确 定 导 入</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { roomApi } from '../api/room';
import { accommodationApi } from '../api/accommodation';
import QtIcon from '../components/QtIcon.vue';

// ---------- 网格视图 ----------
const gridLoading = ref(false);
const gridFloors = ref([]);
const gridStats = ref({ total: 0, full: 0, partial: 0, empty: 0, beds: 0, occupied: 0 });
const genders = ref(['男', '女']);
const dormTypes = ref([]);
const floors = ref([]);
const gq = reactive({ floor: null, gender: '', dorm_type: '', state: '', room_no: '' });
const occupancyRate = computed(() => gridStats.value.beds
    ? Math.round(gridStats.value.occupied / gridStats.value.beds * 100) : 0);

async function loadGrid() {
    gridLoading.value = true;
    try {
        const params = {};
        if (gq.floor !== null && gq.floor !== '') params.floor = gq.floor;
        if (gq.gender) params.gender = gq.gender;
        if (gq.dorm_type) params.dorm_type = gq.dorm_type;
        if (gq.state) params.state = gq.state;
        if (gq.room_no) params.room_no = gq.room_no;
        const res = await roomApi.grid(params);
        gridFloors.value = res.data.floors || [];
        gridStats.value = res.data.stats || gridStats.value;
    } finally {
        gridLoading.value = false;
    }
}

// ---------- 房间床位窗 ----------
const bedsDialog = reactive({ visible: false, loading: false });
const bedsInfo = reactive({ room: null, room_id: null, room_no: '', beds: 0, occupied: 0, bed_list: [] });
async function openBeds(r) {
    Object.assign(bedsInfo, { room: r, room_id: r.id, room_no: r.room_no, beds: r.beds, occupied: r.occupied, bed_list: [] });
    bedsDialog.visible = true;
    bedsDialog.loading = true;
    try {
        const res = await roomApi.beds(r.id);
        Object.assign(bedsInfo, res.data || {});
        bedsInfo.room = r;
    } finally {
        bedsDialog.loading = false;
    }
}

// ---------- 新增/编辑弹窗 ----------
const formRef = ref();
const dialog = reactive({ visible: false, isEdit: false, saving: false, editId: null });

/** 表单字段严格对齐 房源信息.xlsx 的可填列；修改人/修改时间由系统自动录入，不在表单展示 */
function emptyForm() {
    return {
        room_no: '', gender: '', beds: 4, lodging_standard: '',
        dorm_type: '', floor: null, area: null, extended_bed: false,
    };
}
const form = reactive(emptyForm());

const rules = {
    room_no: [{ required: true, message: '请填写房间号', trigger: 'blur' }],
    beds: [{ required: true, message: '请填写床位数', trigger: 'change' }],
    floor: [{ required: true, message: '请填写楼层', trigger: 'change' }],
};

function openCreate() {
    dialog.isEdit = false;
    dialog.editId = null;
    Object.assign(form, emptyForm());
    dialog.visible = true;
}

function openEdit(row) {
    if (!row) return;
    bedsDialog.visible = false;
    dialog.isEdit = true;
    dialog.editId = row.id;
    Object.assign(form, emptyForm(), {
        room_no: row.room_no,
        gender: row.gender || '',
        beds: row.beds ?? 4,
        lodging_standard: row.lodging_standard ?? '',
        dorm_type: row.dorm_type || '',
        floor: row.floor ?? null,
        area: row.area ?? null,
        extended_bed: !!row.extended_bed,
    });
    dialog.visible = true;
}

async function onSave() {
    await formRef.value.validate();
    const payload = {
        room_no: form.room_no,
        gender: form.gender || null,
        beds: form.beds,
        lodging_standard: form.lodging_standard === '' ? null : form.lodging_standard,
        dorm_type: form.dorm_type || null,
        floor: form.floor ?? null,
        area: form.area ?? null,
        extended_bed: !!form.extended_bed,
    };
    dialog.saving = true;
    try {
        if (dialog.isEdit) {
            await roomApi.update(dialog.editId, payload);
            ElMessage.success('已保存');
        } else {
            await roomApi.store(payload);
            ElMessage.success('已添加');
        }
        dialog.visible = false;
        loadGrid();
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

async function onDelete(row) {
    if (!row) return;
    await ElMessageBox.confirm(`确定删除房间「${row.room_no}」吗？`, '提示', { type: 'warning' });
    const res = await roomApi.destroy(row.id);
    // 后端删除保护（如房间有在住学生）返回 HTTP 200 + code!=0，拦截器不会抛错，需在此按业务码处理
    if (res?.code !== 0) {
        ElMessage.error(res?.message || '删除失败');
        return;
    }
    bedsDialog.visible = false;
    ElMessage.success('已删除');
    loadGrid();
}

// ---------- 人员操作：详情 / 删人 / 编辑 / 调宿 / 退宿 / 安排入住 ----------
const allRooms = ref([]);
async function ensureRooms() {
    if (!allRooms.value.length) {
        const opt = await roomApi.all({ type: 'dorm' });
        allRooms.value = opt.data || [];
    }
}

// ---------- 安排入住 / 调宿：楼层 → 房间号 → 床位号 三级联动 ----------
const roomFloor = ref(null);       // 楼层筛选（不属于学生档案，仅用于过滤房间下拉）
const bedOptions = ref([]);        // 当前房间的床位列表：{ bed_no, occupied, label }
// 房间下拉：按所选楼层过滤；未选楼层时显示全部（可直接输入房间号搜索）
const filteredRooms = computed(() => roomFloor.value == null
    ? allRooms.value
    : allRooms.value.filter((r) => r.floor === roomFloor.value));

// 切换楼层：清空房间/床位，重新联动
function onRoomFloorChange() {
    personForm.floor = roomFloor.value;
    personForm.room_id = null;
    personForm.bed_no = null;
    bedOptions.value = [];
}

// 选房间后：带出房间属性 + 加载床位列表（含有人/没人）
async function onRoomChange() {
    personForm.bed_no = null;
    const room = selectedRoom.value;
    bedOptions.value = [];
    if (!room || !room.id) {
        personForm.bed_standard = '';
        personForm.room_type = '';
        return;
    }
    // 房间属性带入学生档案（保存时随档案落库）
    personForm.bed_standard = room.lodging_standard ?? '';
    personForm.room_type = room.dorm_type || '';
    try {
        const res = await roomApi.beds(room.id);
        bedOptions.value = (res.data?.bed_list || []).map((b) => ({
            bed_no: b.bed_no,
            occupied: !!b.occupied,
            label: `床位 ${b.bed_no}${b.occupied ? '（' + (b.student?.name || '已住') + '，不可选）' : '（空）'}`,
        }));
    } catch { bedOptions.value = []; }
}

const personDialog = reactive({ showVisible: false, formVisible: false, saving: false, mode: 'checkin', editId: null, bizType: 'checkin', formTitle: '' });
const personDetail = ref({});
// 详情「协议签署」与编辑页同口径：勾选=已签，不勾选=未签
const personDetailAgreementItems = computed(() => {
    const d = personDetail.value || {};
    return [
        ...(d.safety_duty_status === 'signed' ? ['safety'] : []),
        ...(d.furniture_confirm === 'signed' ? ['furniture'] : []),
        ...(d.agreement_status === 'signed' ? ['agreement'] : []),
    ];
});
const personFormRef = ref();
// 住宿状态可选项（下拉只给三项；已退宿为客观派生展示，不作为手选值）
const stayStatusOptions = [
    { value: 'pending_checkin', label: '待入住' },
    { value: 'normal', label: '正常' },
    { value: 'pending_checkout', label: '待退宿' },
];
const personForm = reactive({
    name: '', student_no: '', gender: '', room_id: null, floor: null,
    student_category: '', student_status: '', grade: '', leave_year: '', nationality: '',
    passport_no: '', contact: '', college: '', major: '', class_name: '',
    bed_standard: '', funding_source: '', room_type: '', bed_no: '',
    stay_status: 'pending_checkin',
    check_in_at: '', check_out_at: '', remark: '',
    // 与住宿管理编辑统一的字段
    foreigner_registration: '', mattress: '', bedding: '',
    access_control: '', agreement_status: '', safety_duty_status: '', furniture_confirm: '',
    is_procedure_done: false,
    // 调宿/退宿精简弹窗字段
    from_room_no: '', room_no: '',
    has_transfer_application: null, has_checkout_order: null,
    is_belongings_cleared: null, furniture_state: '',
});
// 协议签署复选框组 ↔ 三个状态字段（与住宿管理编辑同口径：勾选=已签）
const personAgreementItems = computed({
    get() {
        return [
            ...(personForm.safety_duty_status === 'signed' ? ['safety'] : []),
            ...(personForm.furniture_confirm === 'signed' ? ['furniture'] : []),
            ...(personForm.agreement_status === 'signed' ? ['agreement'] : []),
        ];
    },
    set(val) {
        personForm.safety_duty_status = val.includes('safety') ? 'signed' : 'unsigned';
        personForm.furniture_confirm = val.includes('furniture') ? 'signed' : 'unsigned';
        personForm.agreement_status = val.includes('agreement') ? 'signed' : 'unsigned';
    },
});
// 选房间后带出楼层 / 房间编码
const selectedRoom = computed(() => allRooms.value.find((r) => r.id === personForm.room_id) || {});
const personRules = computed(() => {
    const rules = {
        name: [{ required: true, message: '请填写姓名', trigger: 'blur' }],
        student_no: [{ required: true, message: '请填写学号', trigger: 'blur' }],
        gender: [{ required: true, message: '请选择性别', trigger: 'change' }],
        room_id: [{ required: true, message: '请选择房间', trigger: 'change' }],
    };
    if (personDialog.mode === 'checkin') {
        rules.floor = [{ required: true, message: '请选择楼层', trigger: 'change' }];
        rules.bed_no = [{ required: true, message: '请选择床位号', trigger: 'change' }];
    }
    if (personDialog.mode === 'transfer') {
        rules.check_in_at = [{ required: true, message: '请选择调宿时间', trigger: 'change' }];
        rules.bed_no = [
            { required: true, message: '请填写床位号', trigger: 'blur' },
            { pattern: /^[1-9]\d*$/, message: '床位号需为正整数', trigger: 'blur' },
        ];
    } else if (personDialog.mode === 'checkout') {
        delete rules.room_id; // 退宿不选房间，房间号仅只读展示
        rules.check_out_at = [{ required: true, message: '请选择退宿时间', trigger: 'change' }];
    }
    return rules;
});

function resetPersonForm() {
    Object.assign(personForm, {
        name: '', student_no: '', gender: '', room_id: null, floor: null,
        student_category: '', student_status: '', grade: '', leave_year: '', nationality: '',
        passport_no: '', contact: '', college: '', major: '', class_name: '',
        bed_standard: '', funding_source: '', room_type: '', bed_no: '',
        stay_status: 'pending_checkin',
        check_in_at: '', check_out_at: '', remark: '',
        foreigner_registration: '', mattress: '', bedding: '',
        access_control: '', agreement_status: '', safety_duty_status: '', furniture_confirm: '',
        is_procedure_done: false,
        from_room_no: '', room_no: '',
        has_transfer_application: null, has_checkout_order: null,
        is_belongings_cleared: null, furniture_state: '',
    });
    roomFloor.value = null;
    bedOptions.value = [];
}

async function openPersonShow(student) {
    const res = await accommodationApi.show(student.id);
    personDetail.value = res.data || {};
    personDialog.showVisible = true;
}

/** 将详情字段回填到表单（安排入住全字段） */
function fillPersonForm(d) {
    Object.assign(personForm, {
        name: d.name || '', student_no: d.student_no || '', gender: d.gender || '', room_id: d.room_id || null,
        student_category: d.student_category || '', student_status: d.student_status || '',
        grade: d.grade || '', leave_year: d.leave_year || '', nationality: d.nationality || '',
        passport_no: d.passport_no || '', contact: d.contact || '', college: d.college || '',
        major: d.major || '', class_name: d.class_name || '',
        bed_standard: d.bed_standard ?? '', funding_source: d.funding_source || '', room_type: d.room_type || '',
        bed_no: d.bed_no ?? '',
        stay_status: d.stay_status || 'pending_checkin',
        check_in_at: d.check_in_at || '', check_out_at: d.check_out_at || '', remark: d.remark || '',
        foreigner_registration: d.foreigner_registration || '',
        mattress: d.mattress || '', bedding: d.bedding || '',
        access_control: d.access_control || '',
        agreement_status: d.agreement_status || '',
        safety_duty_status: d.safety_duty_status || '', furniture_confirm: d.furniture_confirm || '',
        is_procedure_done: !!d.is_procedure_done,
        from_room_no: d.original_room_no || '', room_no: d.room_no || '',
        has_transfer_application: d.has_transfer_application ?? null,
        has_checkout_order: d.has_checkout_order ?? null,
        is_belongings_cleared: d.is_belongings_cleared ?? null,
        furniture_state: d.furniture_state || '',
    });
}

/** 安排入住：room 存在则带出房间号；bedNo 存在则预置空闲床位；mode=checkin 走 store */
async function openArrangeCheckin(room = null, bedNo = null) {
    await ensureRooms();
    personDialog.mode = 'checkin';
    personDialog.bizType = 'checkin';
    personDialog.editId = null;
    personDialog.formTitle = '安排入住';
    resetPersonForm();
    // 入住时间默认留空，由用户自行填写
    if (room) {
        roomFloor.value = room.floor ?? null;
        personForm.floor = roomFloor.value;
        personForm.room_id = room.id;
        await onRoomChange(); // 带出房间属性 + 加载床位
        // 从空闲床位卡点击进入：预置该床位号（onRoomChange 会先清空床位，故在其后设置）
        if (bedNo != null && bedOptions.value.some((b) => b.bed_no === bedNo && !b.occupied)) {
            personForm.bed_no = bedNo;
        }
    }
    personDialog.formVisible = true;
}

/** 编辑人：复用 update 接口，带回全部档案字段 */
async function openPersonEdit(student) {
    await ensureRooms();
    const res = await accommodationApi.show(student.id);
    const d = res.data || {};
    personDialog.mode = 'edit';
    personDialog.bizType = d.biz_type || 'checkin';
    personDialog.editId = d.id;
    personDialog.formTitle = '编辑住宿信息';
    resetPersonForm();
    fillPersonForm(d);
    if (personForm.room_id) {
        const room = allRooms.value.find((r) => r.id === personForm.room_id);
        roomFloor.value = room?.floor ?? null;
        personForm.floor = roomFloor.value;
        // onRoomChange 会清空 personForm.bed_no，先存下回填的原床位号
        const originalBedNo = personForm.bed_no;
        await onRoomChange();
        // 编辑时保留本人原床位：恢复床位号 + 把该床位标记为可选（onRoomChange 加载时本人床位 occupied=true）
        if (originalBedNo != null && originalBedNo !== '') {
            const mine = bedOptions.value.find((b) => b.bed_no === Number(originalBedNo));
            if (mine) { mine.occupied = false; mine.label = `床位 ${mine.bed_no}（当前床位）`; }
            personForm.bed_no = Number(originalBedNo);
        }
    }
    personDialog.formVisible = true;
}

/** 调宿：选新房间，走 transfer 接口 */
async function openPersonTransfer(student, room) {
    await ensureRooms();
    personDialog.mode = 'transfer';
    personDialog.bizType = 'transfer';
    personDialog.editId = student.id;
    personDialog.formTitle = '调宿';
    resetPersonForm();
    Object.assign(personForm, {
        name: student.name, student_no: student.student_no, gender: student.gender,
        room_id: null, from_room_no: room?.room_no || student.room_no || '', remark: '',
        check_in_at: new Date().toISOString().slice(0, 10),
    });
    personDialog.formVisible = true;
}

/** 退宿：走 checkout 接口 */
async function openPersonCheckout(student, room) {
    await ensureRooms();
    personDialog.mode = 'checkout';
    personDialog.bizType = 'checkout';
    personDialog.editId = student.id;
    personDialog.formTitle = '退宿';
    resetPersonForm();
    Object.assign(personForm, {
        name: student.name, student_no: student.student_no, gender: student.gender,
        room_id: room?.id || null, room_no: room?.room_no || student.room_no || '',
        check_out_at: new Date().toISOString().slice(0, 10), remark: '',
    });
    personDialog.formVisible = true;
}

async function onPersonSave() {
    await personFormRef.value.validate();
    personDialog.saving = true;
    try {
        // 安排入住全字段
        const archive = {
            student_category: personForm.student_category || null,
            student_status: personForm.student_status || null,
            grade: personForm.grade || null,
            leave_year: personForm.leave_year ? Number(personForm.leave_year) : null,
            nationality: personForm.nationality || null,
            passport_no: personForm.passport_no || null,
            contact: personForm.contact || null,
            college: personForm.college || null,
            major: personForm.major || null,
            class_name: personForm.class_name || null,
            bed_standard: personForm.bed_standard || null,
            funding_source: personForm.funding_source || null,
            room_type: personForm.room_type || null,
            bed_no: personForm.bed_no ? Number(personForm.bed_no) : null,
            stay_status: personForm.stay_status || null,
            foreigner_registration: personForm.foreigner_registration || null,
            mattress: personForm.mattress || null,
            bedding: personForm.bedding || null,
            access_control: personForm.access_control || null,
            agreement_status: personForm.agreement_status || null,
            safety_duty_status: personForm.safety_duty_status || null,
            furniture_confirm: personForm.furniture_confirm || null,
            is_procedure_done: !!personForm.is_procedure_done,
            remark: personForm.remark || null,
        };
        const common = {
            name: personForm.name, student_no: personForm.student_no, gender: personForm.gender,
            ...archive,
        };
        if (personDialog.mode === 'checkin') {
            await accommodationApi.store({
                ...common, room_id: personForm.room_id, biz_type: 'checkin',
                check_in_at: personForm.check_in_at || null, check_out_at: personForm.check_out_at || null,
            });
        } else if (personDialog.mode === 'edit') {
            await accommodationApi.update(personDialog.editId, {
                ...common, room_id: personForm.room_id, biz_type: personDialog.bizType,
                check_in_at: personForm.check_in_at || null, check_out_at: personForm.check_out_at || null,
            });
        } else if (personDialog.mode === 'transfer') {
            await accommodationApi.transfer(personDialog.editId, {
                room_id: personForm.room_id, check_in_at: personForm.check_in_at,
                bed_no: personForm.bed_no ? Number(personForm.bed_no) : null,
                has_transfer_application: personForm.has_transfer_application,
                is_belongings_cleared: personForm.is_belongings_cleared,
                furniture_state: personForm.furniture_state || null,
                remark: personForm.remark || null,
            });
        } else if (personDialog.mode === 'checkout') {
            await accommodationApi.checkout(personDialog.editId, {
                check_out_at: personForm.check_out_at,
                has_checkout_order: personForm.has_checkout_order,
                is_belongings_cleared: personForm.is_belongings_cleared,
                furniture_state: personForm.furniture_state || null,
                remark: personForm.remark || null,
            });
        }
        ElMessage.success('已保存');
        personDialog.formVisible = false;
        refreshBeds();
    } catch (e) {
        if (e?.data?.errors) {
            const errs = e.data.errors;
            personFormRef.value.fields?.forEach((f) => {
                const msg = errs[f.prop]?.[0];
                if (msg) { f.validateMessage = msg; f.validateState = 'error'; }
            });
        } else {
            ElMessage.error(e?.message || '保存失败');
        }
    } finally {
        personDialog.saving = false;
    }
}

/** 删人：软删该住宿记录，释放床位 */
async function onPersonDelete(student) {
    await ElMessageBox.confirm(
        `确定将「${student.name}」从此房间移除吗？床位将立即释放。`,
        '删除住宿记录', { type: 'warning' }
    );
    const res = await accommodationApi.destroy(student.id);
    if (res?.code !== 0) {
        ElMessage.error(res?.message || '删除失败');
        return;
    }
    ElMessage.success('已移除');
    refreshBeds();
}

function refreshBeds() {
    if (bedsDialog.visible && bedsInfo.room_id) {
        const r = bedsInfo.room;
        openBeds(r);
    }
    loadGrid();
}

// ---------- 导入 / 导出 ----------
const importDialog = reactive({ visible: false, title: '', saving: false, kind: 'room' });
const importFile = ref(null);
const importResult = ref(null);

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
function onImportFileChange(file) { importFile.value = file.raw; }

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
        document.body.appendChild(link); link.click(); document.body.removeChild(link);
        URL.revokeObjectURL(url);
    } catch { ElMessage.error('模板下载失败'); }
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
        loadGrid();
    } catch (e) {
        importResult.value = e?.data ? { ...e.data } : null;
        ElMessage.error(e?.message || '导入失败');
    } finally {
        importDialog.saving = false;
    }
}

async function onRoomExportCommand(cmd) {
    try {
        const res = cmd === 'room' ? await roomApi.export({}) : await accommodationApi.export({});
        const blob = res instanceof Blob ? res : new Blob([res]);
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = cmd === 'room' ? '房源信息导出.xlsx' : '住宿信息导出.xlsx';
        document.body.appendChild(link); link.click(); document.body.removeChild(link);
        URL.revokeObjectURL(url);
        ElMessage.success('导出成功');
    } catch { ElMessage.error('导出失败，请重试'); }
}

onMounted(async () => {
    const opt = await roomApi.options();
    genders.value = opt.data.genders || ['男', '女'];
    dormTypes.value = opt.data.dorm_types || [];
    floors.value = opt.data.floors || [];
    ensureRooms();
    loadGrid();
});
</script>

<style scoped>
/* ===== 网格视图 ===== */
.rg-stats{display:grid;grid-template-columns:repeat(6,1fr);gap:12px;margin-bottom:16px}
.rg-stat{background:#fff;border:1px solid var(--line,#ebeef5);border-radius:10px;padding:14px 16px}
.rg-stat-n{font-size:24px;font-weight:700;line-height:1.1}
.rg-stat-l{font-size:12px;color:var(--text-muted);margin-top:6px}
.rg-stat.s-full .rg-stat-n{color:#f56c6c}.rg-stat.s-partial .rg-stat-n{color:#67c23a}
.rg-stat.s-empty .rg-stat-n{color:#909399}.rg-stat.s-rate .rg-stat-n{color:var(--primary,#409eff)}
.rg-legend{display:flex;gap:14px;align-items:center;margin-left:auto;flex-wrap:wrap}
.rg-legend>span{display:flex;align-items:center;gap:5px;font-size:12px;color:var(--text-muted)}
.rg-dot{width:11px;height:11px;border-radius:3px;display:inline-block}
.rg-dot.s-partial{background:#67c23a}.rg-dot.s-full{background:#f56c6c}
.rg-dot.s-empty{background:#c0c4cc}
.rg-floor{margin-bottom:20px}
.rg-floor-h{display:flex;align-items:center;gap:10px;margin-bottom:10px}
.rg-floor-badge{background:var(--primary,#409eff);color:#fff;font-size:13px;font-weight:600;padding:3px 12px;border-radius:5px}
.rg-floor-cnt{font-size:12px;color:var(--text-muted)}
.rg-floor-line{flex:1;height:1px;background:var(--line,#ebeef5)}
.rg-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(132px,1fr));gap:10px}
.rg-room{border:1.5px solid #d3d4d6;background:#fff;border-radius:9px;padding:12px;cursor:pointer;transition:.15s;position:relative;overflow:hidden}
.rg-room:hover{transform:translateY(-2px);box-shadow:0 5px 14px rgba(0,0,0,.1)}
.rg-room .rg-room-no{font-size:19px;font-weight:700;letter-spacing:.5px}
.rg-room .rg-room-type{font-size:11px;color:var(--text-muted);margin-top:2px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.rg-room .rg-room-occ{font-size:13px;font-weight:600;margin-top:9px}
.rg-room .rg-bar{height:5px;border-radius:3px;background:#eef0f2;margin-top:6px;overflow:hidden}
.rg-room .rg-bar i{display:block;height:100%;border-radius:3px}
.rg-room .rg-gender{position:absolute;top:9px;right:9px;font-size:10px;padding:1px 6px;border-radius:8px}
.rg-gender.m{background:#e8f2ff;color:#409eff}.rg-gender.f{background:#fdeef5;color:#e65a9e}
.rg-room.rg-full{background:#fef0f0;border-color:#fbc4c4}.rg-room.rg-full .rg-room-no,.rg-room.rg-full .rg-room-occ{color:#f56c6c}.rg-room.rg-full .rg-bar i{background:#f56c6c}
.rg-room.rg-partial{background:#f0f9eb;border-color:#c2e7b0}.rg-room.rg-partial .rg-room-no,.rg-room.rg-partial .rg-room-occ{color:#67c23a}.rg-room.rg-partial .rg-bar i{background:#67c23a}
.rg-room.rg-empty .rg-room-no{color:var(--text-primary,#303133)}.rg-room.rg-empty .rg-room-occ{color:#909399}
.rg-room-ops{display:flex;gap:2px;margin-top:6px;margin-right:-6px;justify-content:flex-end}
.rg-room-ops .el-button{padding:2px 5px;height:auto}

/* ===== 床位窗 ===== */
.rg-beds-title{display:flex;align-items:center;gap:10px;font-size:17px;font-weight:700}
.rg-beds-ops{margin-left:auto;display:flex;gap:8px}
.rg-beds-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:10px}
.rg-bed{border:1px solid var(--line,#ebeef5);border-radius:8px;padding:11px 12px;font-size:12px;line-height:1.7}
.rg-bed.used{background:#f0f9eb;border-color:#c2e7b0}
.rg-bed.free{background:#fafafa;border:1px dashed #e4e4e4;display:flex;flex-direction:column;align-items:center;justify-content:center;min-height:76px;cursor:pointer;transition:.15s}
.rg-bed.free:hover{background:#f0f9eb;border-color:#67c23a}
.rg-bed-no{font-weight:700;font-size:12px;color:var(--text-muted)}
.rg-bed-name{font-weight:700;font-size:15px;color:#303133}
.rg-bed-sex{font-size:11px;font-weight:400;color:#67c23a;margin-left:4px}
.rg-bed-line{font-size:11px;color:var(--text-muted)}
.rg-bed-free{font-size:12px;color:var(--text-muted)}
.rg-bed-add-tip{font-size:11px;color:var(--primary,#409eff);margin-top:4px}
.rg-bed-ops{display:flex;flex-wrap:wrap;gap:8px;margin-top:8px;padding-top:7px;border-top:1px dashed var(--line,#ebeef5)}
.rg-bed-ops a{font-size:11px;color:var(--primary,#409eff);cursor:pointer}
.rg-bed-ops a:hover{text-decoration:underline}
.rg-bed-ops a.danger{color:#f56c6c}
/* 人员详情 / 导入 */
.acm-desc :deep(.el-descriptions__label){width:140px;font-weight:500}
.acm-import{padding:4px 0}
.acm-import-tip{font-size:13px;color:var(--text-muted);margin:0 0 8px}
.acm-upload-tip{font-size:12px;color:var(--text-muted);margin-top:6px}
.acm-import-result{margin-top:16px}
.acm-import-errors{margin-top:8px;max-height:160px;overflow:auto;font-size:12px;color:var(--text-muted);line-height:1.8}
/* 房源信息表 */
.rg-room-info{margin-top:18px}
.rg-sec-t{font-size:14px;font-weight:700;padding-left:9px;border-left:3px solid var(--primary,#409eff);line-height:1.2;margin-bottom:12px}
.rg-field-tbl :deep(.el-descriptions__label){width:150px;background:#f7f8fa;color:var(--text-muted);font-weight:500}
.rg-field-tbl :deep(.el-descriptions__content){color:var(--text-primary,#303133)}
@media(max-width:1000px){.rg-stats{grid-template-columns:repeat(3,1fr)}.rg-legend{margin-left:0}}
</style>
