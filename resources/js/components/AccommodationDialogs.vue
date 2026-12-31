<template>
  <!-- 住宿人员详情弹窗（只读档案）——住宿管理 / 房源管理共用 -->
  <el-dialog v-model="showVisible" title="住宿详情" width="880px" destroy-on-close>
    <!-- 详情按分组展示：基本信息 / 房间信息 / 调宿信息 / 退宿信息 / 签署协议 -->
    <el-descriptions title="基本信息" :column="2" border class="acm-desc">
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
    </el-descriptions>

    <el-descriptions title="房间信息" :column="2" border class="acm-desc">
      <el-descriptions-item label="房间号">{{ detail.room_no || '—' }}</el-descriptions-item>
      <el-descriptions-item label="床位号">{{ detail.bed_no ? detail.bed_no + '号床' : '—' }}</el-descriptions-item>
      <el-descriptions-item label="房间类型">{{ detail.room_type || '—' }}</el-descriptions-item>
      <el-descriptions-item label="床位标准">{{ detail.bed_standard || '—' }}</el-descriptions-item>
      <el-descriptions-item label="经费来源">{{ detail.funding_source || '—' }}</el-descriptions-item>
      <el-descriptions-item label="住宿状态">{{ detail.stay_status_label || '—' }}</el-descriptions-item>
      <el-descriptions-item label="入住时间">{{ detail.check_in_at || '—' }}</el-descriptions-item>
      <el-descriptions-item label="操作人">{{ detail.created_by_name || '—' }}</el-descriptions-item>
    </el-descriptions>

    <!-- 调宿信息：办过调宿即展示（退宿后 biz_type 变 checkout 也能识别） -->
    <el-descriptions v-if="showTransferDetail" title="调宿信息" :column="2" border class="acm-desc">
      <el-descriptions-item label="调宿时间">{{ detail.check_in_at || '—' }}</el-descriptions-item>
      <el-descriptions-item label="调整申请">{{ detail.has_transfer_label || '—' }}</el-descriptions-item>
      <el-descriptions-item label="房卡">{{ detail.card_transferred_label || '—' }}</el-descriptions-item>
    </el-descriptions>

    <!-- 退宿信息：仅已填退宿时间或办过退宿时展示 -->
    <el-descriptions v-if="showCheckoutDetail" title="退宿信息" :column="2" border class="acm-desc">
      <el-descriptions-item label="退宿时间">{{ detail.check_out_at || '—' }}</el-descriptions-item>
      <el-descriptions-item label="退宿转单">{{ detail.has_checkout_order_label || '—' }}</el-descriptions-item>
      <el-descriptions-item label="房卡">{{ detail.card_returned_label || '—' }}</el-descriptions-item>
    </el-descriptions>

    <!-- 物品与门禁：门禁系统为统一字段（退宿态显示已取消/未取消）；物品清理/家具仅在办过调宿/退宿后出现 -->
    <el-descriptions title="物品与门禁" :column="2" border class="acm-desc">
      <el-descriptions-item label="门禁系统">{{ accessSystemLabel }}</el-descriptions-item>
      <el-descriptions-item label="床垫">{{ detail.mattress_label || '—' }}</el-descriptions-item>
      <el-descriptions-item label="床品">{{ detail.bedding_label || '—' }}</el-descriptions-item>
      <el-descriptions-item v-if="showTransferDetail || showCheckoutDetail" label="物品清理完成">{{ detail.is_belongings_cleared_label || '—' }}</el-descriptions-item>
      <el-descriptions-item v-if="showTransferDetail || showCheckoutDetail" label="家具">{{ detail.furniture_state_label || '—' }}</el-descriptions-item>
    </el-descriptions>

    <el-descriptions title="办理信息" :column="2" border class="acm-desc">
      <el-descriptions-item label="外国人住宿登记">{{ detail.foreigner_label || '—' }}</el-descriptions-item>
      <el-descriptions-item label="手续办理是否完成">{{ detail.is_procedure_done_label || '—' }}</el-descriptions-item>
      <el-descriptions-item label="协议签署" :span="2">
        <el-checkbox-group :model-value="detailAgreementItems" disabled>
          <el-checkbox value="safety">安全员责任书</el-checkbox>
          <el-checkbox value="furniture">家具确认单</el-checkbox>
          <el-checkbox value="agreement">住宿协议状态</el-checkbox>
        </el-checkbox-group>
      </el-descriptions-item>
      <el-descriptions-item label="手续办理是否完成">{{ detail.is_procedure_done_label || '—' }}</el-descriptions-item>
    </el-descriptions>

    <el-descriptions title="备注" :column="1" border class="acm-desc">
      <el-descriptions-item>{{ detail.remark || '—' }}</el-descriptions-item>
    </el-descriptions>
    <template #footer><el-button @click="showVisible = false">关 闭</el-button></template>
  </el-dialog>

  <!-- 住宿登记弹窗（安排入住 / 编辑 / 调宿 / 退宿 复用）——两页共用同一套表单 -->
  <el-dialog v-model="formVisible" :title="formTitle"
    :width="(mode === 'checkin' || mode === 'edit' || mode === 'preCheckin') ? '960px' : '640px'"
    :close-on-click-modal="false" destroy-on-close @opened="clearPersonValidation">
    <el-form ref="personFormRef" :model="personForm" :rules="personRules" label-width="132px">
      <!-- 安排入住 / 编辑 / 预安排入住：全字段，按 基本信息 / 房间信息 / 签署协议 / 备注 分组 -->
      <el-row v-if="mode === 'checkin' || mode === 'edit' || mode === 'preCheckin'" :gutter="16">
        <el-col :span="24"><div class="form-sec-title">基本信息</div></el-col>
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
        <template v-if="!processCheckinCompact">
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
        </template>
        <!-- 房间信息：楼层→房间号→床位号联动；编辑时可改房间（换房直接改这条记录） -->
        <el-col :span="24"><div class="form-sec-title">房间信息</div></el-col>
        <el-col :span="12">
          <el-form-item label="楼层" prop="floor">
            <el-select v-model="roomFloor" clearable filterable placeholder="先选楼层" style="width:100%" @change="onRoomFloorChange">
              <el-option v-for="f in floors" :key="f" :label="f + ' 层'" :value="f" />
            </el-select>
          </el-form-item>
        </el-col>
        <el-col :span="12">
          <el-form-item label="房间号" prop="room_id">
            <el-select v-model="personForm.room_id" :placeholder="roomFloor != null ? (roomFloor + ' 层的房间') : '请选择房间'" style="width:100%" filterable @change="onRoomChange">
              <el-option v-for="r in filteredRooms" :key="r.id" :label="r.room_no + '（' + (r.living_count||0) + '/' + r.beds + ' 人）'" :value="r.id" :disabled="r.id !== personForm.room_id && (!r.beds || (r.living_count||0) >= r.beds)" />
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
        <template v-if="!processCheckinCompact">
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
        </template>
        <el-col :span="12">
          <el-form-item label="住宿状态">
            <el-select v-model="personForm.stay_status" placeholder="请选择" style="width:100%">
              <el-option v-for="s in stayStatusOptions" :key="s.value" :label="s.label" :value="s.value" />
            </el-select>
          </el-form-item>
        </el-col>
        <template v-if="!processCheckinCompact">
          <el-col :span="12">
            <el-form-item label="入住时间" prop="check_in_at">
              <el-date-picker v-model="personForm.check_in_at" type="date" value-format="YYYY-MM-DD" style="width:100%" />
            </el-form-item>
          </el-col>
          <el-col v-if="!showCheckoutInfo" :span="12">
            <el-form-item label="退宿时间" prop="check_out_at">
              <el-date-picker v-model="personForm.check_out_at" type="date" value-format="YYYY-MM-DD" style="width:100%" />
            </el-form-item>
          </el-col>
        </template>

        <!-- 调宿信息：办过调宿即展示（含退宿后再编辑） -->
        <template v-if="mode === 'edit' && showTransferInfo">
          <el-col :span="24"><div class="form-sec-title">调宿信息</div></el-col>
          <el-col :span="12">
            <el-form-item label="调宿时间">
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
            <el-form-item label="房卡">
              <el-radio-group v-model="personForm.card_transferred">
                <el-radio :value="true">已调</el-radio><el-radio :value="false">未调</el-radio>
              </el-radio-group>
            </el-form-item>
          </el-col>
        </template>

        <!-- 退宿信息：已填退宿时间或办过退宿的记录展示，编辑时可修改 -->
        <template v-if="mode === 'edit' && showCheckoutInfo">
          <el-col :span="24"><div class="form-sec-title">退宿信息</div></el-col>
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
            <el-form-item label="房卡">
              <el-radio-group v-model="personForm.card_returned">
                <el-radio :value="true">已退</el-radio><el-radio :value="false">未退</el-radio>
              </el-radio-group>
            </el-form-item>
          </el-col>
        </template>

        <!-- 物品与门禁 / 办理信息 / 备注：安排入住和住宿办理展示；房源管理编辑仅保留基本信息和房间信息 -->
        <template v-if="mode !== 'preCheckin' && !(mode === 'edit' && compactEdit)">
        <el-col :span="24"><div class="form-sec-title">物品与门禁</div></el-col>
        <el-col :span="12">
          <el-form-item label="门禁系统">
            <el-radio-group v-if="showCheckoutInfo" v-model="personForm.access_action">
              <el-radio value="cancel">已取消</el-radio><el-radio value="keep">未取消</el-radio>
            </el-radio-group>
            <el-radio-group v-else v-model="personForm.access_control">
              <el-radio value="authorized">已授权</el-radio><el-radio value="unauthorized">未授权</el-radio>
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
        <el-col v-if="showTransferInfo || showCheckoutInfo" :span="12">
          <el-form-item label="物品清理完成">
            <el-radio-group v-model="personForm.is_belongings_cleared">
              <el-radio :value="true">是</el-radio><el-radio :value="false">否</el-radio>
            </el-radio-group>
          </el-form-item>
        </el-col>
        <el-col v-if="showTransferInfo || showCheckoutInfo" :span="12">
          <el-form-item label="家具">
            <el-radio-group v-model="personForm.furniture_state">
              <el-radio value="complete">齐全完好</el-radio>
              <el-radio value="missing">家具缺失</el-radio>
              <el-radio value="damaged">家具破损</el-radio>
            </el-radio-group>
          </el-form-item>
        </el-col>

        <el-col :span="24"><div class="form-sec-title">办理信息</div></el-col>
        <el-col :span="12">
          <el-form-item label="外国人住宿登记">
            <el-radio-group v-model="personForm.foreigner_registration">
              <el-radio value="registered">已登记</el-radio><el-radio value="unregistered">未登记</el-radio>
            </el-radio-group>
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
          <el-form-item label="协议签署">
            <el-checkbox-group v-model="personAgreementItems">
              <el-checkbox value="safety">安全员责任书</el-checkbox>
              <el-checkbox value="furniture">家具确认单</el-checkbox>
              <el-checkbox value="agreement">住宿协议状态</el-checkbox>
            </el-checkbox-group>
          </el-form-item>
        </el-col>
        <el-col :span="24">
          <el-form-item label="备注"><el-input v-model.trim="personForm.remark" type="textarea" :rows="2" placeholder="选填" /></el-form-item>
        </el-col>
        </template>
      </el-row>

      <!-- 调宿：预调宿只留基础字段；真办理展示完整办理字段 -->
      <el-row v-else-if="mode === 'transfer' || mode === 'preTransfer'" :gutter="16">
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
        <template v-if="mode !== 'preTransfer'">
        <el-col :span="12">
          <el-form-item label="调宿时间" prop="check_in_at">
            <el-date-picker v-model="personForm.check_in_at" type="date" value-format="YYYY-MM-DD" style="width:100%" />
          </el-form-item>
        </el-col>
        <el-col :span="12">
          <el-form-item label="计划调宿日期">
            <el-date-picker v-model="personForm.planned_transfer_at" type="date" value-format="YYYY-MM-DD"
              placeholder="选填，填未来日期则到期自动调宿" style="width:100%" />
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
          <el-form-item label="房卡">
            <el-radio-group v-model="personForm.card_transferred">
              <el-radio :value="true">已调</el-radio><el-radio :value="false">未调</el-radio>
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
        </template>
      </el-row>

      <!-- 退宿：预退宿只留学号/姓名/房间号；真办理展示完整办理字段 -->
      <el-row v-else-if="mode === 'checkout' || mode === 'preCheckout'" :gutter="16">
        <el-col :span="12">
          <el-form-item label="学号"><el-input :model-value="personForm.student_no" disabled /></el-form-item>
        </el-col>
        <el-col :span="12">
          <el-form-item label="姓名"><el-input :model-value="personForm.name" disabled /></el-form-item>
        </el-col>
        <el-col :span="12">
          <el-form-item label="房间号"><el-input :model-value="personForm.room_no || '—'" disabled /></el-form-item>
        </el-col>
        <template v-if="mode !== 'preCheckout'">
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
          <el-form-item label="房卡">
            <el-radio-group v-model="personForm.card_returned">
              <el-radio :value="true">已退</el-radio><el-radio :value="false">未退</el-radio>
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
              <el-radio value="complete">齐全完好</el-radio><el-radio value="missing">家具缺失</el-radio>
            </el-radio-group>
          </el-form-item>
        </el-col>
        <el-col :span="24">
          <el-form-item label="备注"><el-input v-model.trim="personForm.remark" type="textarea" :rows="2" placeholder="选填" /></el-form-item>
        </el-col>
        </template>
      </el-row>
    </el-form>
    <template #footer>
      <el-button @click="formVisible = false">取 消</el-button>
      <el-button type="primary" :loading="saving" @click="onPersonSave">保 存</el-button>
    </template>
  </el-dialog>
</template>

<script setup>
import { computed, nextTick, reactive, ref } from 'vue';
import { ElMessage } from 'element-plus';
import { accommodationApi } from '../api/accommodation';
import { accommodationRequestApi } from '../api/accommodationRequest';
import { roomApi } from '../api/room';
import { useAuthStore } from '../stores/auth';

const auth = useAuthStore();

const emit = defineEmits(['saved']);

// ---------- 详情弹窗 ----------
const showVisible = ref(false);
const detail = ref({});
const detailAgreementItems = computed(() => {
    const d = detail.value || {};
    return [
        ...(d.safety_duty_status === 'signed' ? ['safety'] : []),
        ...(d.furniture_confirm === 'signed' ? ['furniture'] : []),
        ...(d.agreement_status === 'signed' ? ['agreement'] : []),
    ];
});
// 详情分组显隐：调宿看是否办过调宿（退宿后 biz_type 变 checkout 仍要显示）；
// 物品清理/家具是调宿、退宿公共字段，办过调宿/退宿任一即展示（归物品与门禁分组）
const showTransferDetail = computed(() => !!(detail.value.has_transfer_history || detail.value.biz_type === 'transfer'));
const showCheckoutDetail = computed(() => !!(detail.value.check_out_at || detail.value.biz_type === 'checkout'));
// 门禁系统统一展示：退宿态=已取消/未取消（门禁处理 access_action），正常态=已授权/未授权（门禁授权 access_control）
const accessSystemLabel = computed(() => {
    const d = detail.value || {};
    if (d.check_out_at || d.biz_type === 'checkout') {
        if (d.access_action === 'cancel') return '已取消';
        if (d.access_action === 'keep') return '未取消';
    }
    return d.access_control === 'authorized' ? '已授权' : d.access_control === 'unauthorized' ? '未授权' : '—';
});
async function openDetail(record) {
    const res = await accommodationApi.show(record.id);
    detail.value = res.data || {};
    showVisible.value = true;
}

// keep-alive 页面切走又切回时（如在住宿办理办理完成后回到房源管理），若详情弹窗仍开着，
// 静默重拉该条最新状态，避免残留旧快照（如床位仍显示「待入住」）
async function refreshDetail() {
    if (!showVisible.value || !detail.value?.id) return;
    try {
        const res = await accommodationApi.show(detail.value.id);
        detail.value = res.data || {};
    } catch {
        // 记录可能已被删除，静默关闭弹窗
        showVisible.value = false;
    }
}

// ---------- 表单弹窗（安排入住 / 编辑 / 调宿 / 退宿 / 预操作 / 办理） ----------
const formVisible = ref(false);
const saving = ref(false);
const mode = ref('checkin');          // checkin | edit | transfer | checkout | preCheckin | preTransfer | preCheckout
const editId = ref(null);
const bizType = ref('checkin');       // 编辑时保留原记录 biz_type
const processingRequest = ref(null);  // 住宿办理：当前正在办理的预操作单（非空则走 process 接口）
const formTitle = ref('');
const personFormRef = ref();
const compactEdit = ref(false); // 房源管理的人员编辑：隐藏下方办理字段
const processCheckinCompact = ref(false); // 住宿办理的入住：只保留指定字段和办理信息
function clearPersonValidation() {
    nextTick(() => personFormRef.value?.clearValidate());
}

// 房间/楼层选项（首次打开时加载一次）
const allRooms = ref([]);
const floors = ref([]);
async function ensureRooms() {
    if (!allRooms.value.length) {
        const [opt, options] = await Promise.all([
            roomApi.all({ type: 'dorm' }),
            roomApi.options().catch(() => ({ data: { floors: [] } })),
        ]);
        allRooms.value = opt.data || [];
        floors.value = options.data?.floors || [...new Set(allRooms.value.map((r) => r.floor))].filter((f) => f != null).sort((a, b) => a - b);
    }
}

// 楼层 → 房间号 → 床位号 三级联动
const roomFloor = ref(null);
const bedOptions = ref([]);
const filteredRooms = computed(() => roomFloor.value == null
    ? allRooms.value
    : allRooms.value.filter((r) => r.floor === roomFloor.value));
const selectedRoom = computed(() => allRooms.value.find((r) => r.id === personForm.room_id) || {});

function onRoomFloorChange() {
    personForm.floor = roomFloor.value;
    personForm.room_id = null;
    personForm.bed_no = null;
    bedOptions.value = [];
}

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

// 住宿状态可选项；已退宿仅用于回显历史记录，禁止手动选择
const stayStatusOptions = [
    { value: 'pending_checkin', label: '待入住' },
    { value: 'normal', label: '已入住' },
    { value: 'pending_checkout', label: '待退宿' },
    { value: 'moved_out', label: '已退宿', disabled: true },
];

// 编辑时：办过调宿 / 办过退宿的记录才展示对应分组（与详情一致）
// hasTransferHistory 由后端 has_transfer_history 派生（退宿后 biz_type 变 checkout，仍能识别办过调宿）
const hasTransferHistory = ref(false);
const showTransferInfo = computed(() => bizType.value === 'transfer' || hasTransferHistory.value);
const showCheckoutInfo = computed(() => bizType.value === 'checkout' || !!personForm.check_out_at);

const personForm = reactive({
    name: '', student_no: '', gender: '', room_id: null, floor: null,
    student_category: '', student_status: '', grade: '', leave_year: '', nationality: '',
    passport_no: '', contact: '', college: '', major: '', class_name: '',
    bed_standard: '', funding_source: '', room_type: '', bed_no: '',
    stay_status: 'pending_checkin',
    check_in_at: '', check_out_at: '', planned_transfer_at: '', remark: '',
    foreigner_registration: '', mattress: '', bedding: '',
    access_control: '', agreement_status: '', safety_duty_status: '', furniture_confirm: '',
    is_procedure_done: false,
    // 调宿/退宿精简弹窗字段
    from_room_no: '', room_no: '',
    has_transfer_application: null, has_checkout_order: null,
    card_returned: null, card_transferred: null,
    is_belongings_cleared: null, furniture_state: '', access_action: null,
});

// 协议签署复选框组 ↔ 三个状态字段（勾选=已签）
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

const personRules = computed(() => {
    const rules = {
        name: [{ required: true, message: '请填写姓名', trigger: 'blur' }],
        student_no: [{ required: true, message: '请填写学号', trigger: 'blur' }],
        gender: [{ required: true, message: '请选择性别', trigger: 'change' }],
        room_id: [{ required: true, message: '请选择房间', trigger: 'change' }],
    };
    if (mode.value === 'checkin' || mode.value === 'preCheckin') {
        rules.floor = [{ required: true, message: '请选择楼层', trigger: 'change' }];
        rules.bed_no = [{ required: true, message: '请选择床位号', trigger: 'change' }];
    }
    if (mode.value === 'transfer') {
        rules.check_in_at = [{ required: true, message: '请选择调宿时间', trigger: 'change' }];
        rules.bed_no = [
            { required: true, message: '请选择床位号', trigger: 'change' },
        ];
    } else if (mode.value === 'preTransfer') {
        delete rules.gender; // 预调宿不填性别，床位号办理时再确定
    } else if (mode.value === 'checkout') {
        delete rules.room_id; // 退宿不选房间，房间号仅只读展示
        rules.check_out_at = [{ required: true, message: '请选择退宿时间', trigger: 'change' }];
    } else if (mode.value === 'preCheckout') {
        delete rules.room_id; // 预退宿只留学号/姓名/房间号
        delete rules.gender;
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
        check_in_at: '', check_out_at: '', planned_transfer_at: '', remark: '',
        foreigner_registration: '', mattress: '', bedding: '',
        access_control: '', agreement_status: '', safety_duty_status: '', furniture_confirm: '',
        is_procedure_done: false,
        from_room_no: '', room_no: '',
        has_transfer_application: null, has_checkout_order: null,
        is_belongings_cleared: null, furniture_state: '', access_action: null,
    });
    hasTransferHistory.value = false;
    roomFloor.value = null;
    bedOptions.value = [];
}

/** 将详情字段回填到表单 */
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
        check_in_at: d.check_in_at || '', check_out_at: d.check_out_at || '',
        planned_transfer_at: d.planned_transfer_at || '', remark: d.remark || '',
        foreigner_registration: d.foreigner_registration || '',
        mattress: d.mattress || '', bedding: d.bedding || '',
        access_control: d.access_control || '',
        agreement_status: d.agreement_status || '',
        safety_duty_status: d.safety_duty_status || '', furniture_confirm: d.furniture_confirm || '',
        is_procedure_done: !!d.is_procedure_done,
        from_room_no: d.original_room_no || '', room_no: d.room_no || '',
        has_transfer_application: d.has_transfer_application ?? null,
        has_checkout_order: d.has_checkout_order ?? null,
        card_returned: d.card_returned ?? null,
        card_transferred: d.card_transferred ?? null,
        is_belongings_cleared: d.is_belongings_cleared ?? null,
        furniture_state: d.furniture_state || '',
        access_action: d.access_action || null,
    });
}

/** 预安排入住：房源管理入口，只填基本信息+房间信息，提交只写申请单 */
async function openPreCheckin({ room = null, bedNo = null } = {}) {
    await openCheckin({ room, bedNo }, 'preCheckin');
}

/** 安排入住：room 存在则带出房间号；bedNo 存在则预置空闲床位 */
async function openCheckin({ room = null, bedNo = null } = {}, targetMode = 'checkin', compactProcess = false) {
    await ensureRooms();
    processingRequest.value = null;
    compactEdit.value = false;
    processCheckinCompact.value = compactProcess;
    mode.value = targetMode;
    bizType.value = 'checkin';
    editId.value = null;
    formTitle.value = targetMode === 'preCheckin' ? '预安排入住' : '安排入住';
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
    formVisible.value = true;
}

/** 编辑：复用 update 接口，带回全部档案字段（与房源管理编辑完全同构） */
async function openEdit(record, options = {}) {
    await ensureRooms();
    compactEdit.value = !!options.compact;
    processCheckinCompact.value = false;
    const res = await accommodationApi.show(record.id);
    const d = res.data || {};
    mode.value = 'edit';
    bizType.value = d.biz_type || 'checkin';
    editId.value = d.id;
    formTitle.value = '编辑住宿信息';
    resetPersonForm();
    hasTransferHistory.value = !!d.has_transfer_history; // 退宿后 biz_type 变 checkout，仍凭此显示调宿信息分组
    fillPersonForm(d);
    if (personForm.room_id) {
        const room = allRooms.value.find((r) => r.id === personForm.room_id);
        roomFloor.value = room?.floor ?? null;
        personForm.floor = roomFloor.value;
        // onRoomChange 会清空 personForm.bed_no，先存下回填的原床位号
        const originalBedNo = personForm.bed_no;
        await onRoomChange();
        // 编辑时保留本人原床位：恢复床位号 + 把该床位标记为可选
        if (originalBedNo != null && originalBedNo !== '') {
            const mine = bedOptions.value.find((b) => b.bed_no === Number(originalBedNo));
            if (mine) { mine.occupied = false; mine.label = `床位 ${mine.bed_no}（当前床位）`; }
            personForm.bed_no = Number(originalBedNo);
        }
    }
    formVisible.value = true;
}

/** 调宿：选新房间，走 transfer 接口 */
async function openTransfer(student, room = null) {
    await ensureRooms();
    processingRequest.value = null;
    mode.value = 'transfer';
    bizType.value = 'transfer';
    editId.value = student.id;
    formTitle.value = '调宿';
    resetPersonForm();
    Object.assign(personForm, {
        name: student.name, student_no: student.student_no, gender: student.gender,
        room_id: null, from_room_no: room?.room_no || student.room_no || '', remark: '',
        check_in_at: new Date().toISOString().slice(0, 10),
    });
    formVisible.value = true;
}

/** 退宿：走 checkout 接口 */
async function openCheckout(student, room = null) {
    await ensureRooms();
    processingRequest.value = null;
    mode.value = 'checkout';
    bizType.value = 'checkout';
    editId.value = student.id;
    formTitle.value = '退宿';
    resetPersonForm();
    Object.assign(personForm, {
        name: student.name, student_no: student.student_no, gender: student.gender,
        room_id: room?.id || null, room_no: room?.room_no || student.room_no || '',
        check_out_at: new Date().toISOString().slice(0, 10), remark: '',
    });
    formVisible.value = true;
}

/** 预调宿：房源管理入口，只创建申请单，不填调宿时间/房卡/物品等办理字段 */
async function openPreTransfer(student, room = null) {
    await ensureRooms();
    processingRequest.value = null;
    mode.value = 'preTransfer';
    bizType.value = 'transfer';
    editId.value = student.id;
    formTitle.value = '预调宿';
    resetPersonForm();
    Object.assign(personForm, {
        name: student.name, student_no: student.student_no, gender: student.gender,
        room_id: null, from_room_no: room?.room_no || student.room_no || '',
    });
    formVisible.value = true;
}

/** 预退宿：房源管理入口，只留学号/姓名/房间号，退宿时间到住宿办理时再填 */
async function openPreCheckout(student, room = null) {
    await ensureRooms();
    processingRequest.value = null;
    mode.value = 'preCheckout';
    bizType.value = 'checkout';
    editId.value = student.id;
    formTitle.value = '预退宿';
    resetPersonForm();
    Object.assign(personForm, {
        name: student.name, student_no: student.student_no, gender: student.gender,
        room_id: room?.id || null, room_no: room?.room_no || student.room_no || '',
    });
    formVisible.value = true;
}

/** 住宿办理：打开预操作单对应的完整表单，办理时执行真操作并关闭申请单 */
async function openProcess(request) {
    await ensureRooms();
    const type = request.type;
    const label = request.type_label || '';
    if (type === 'checkin') {
        const room = allRooms.value.find((r) => r.id === request.room_id) || null;
        await openCheckin({ room: room ? { ...room, room_no: request.room_no } : null, bedNo: null }, 'checkin', true);
        // 预安排入住已占该床位（bedOptions 里为 occupied），办理入住即补完本人这条记录，
        // 故解除本人床位禁用并预置床位号，让用户看到预安排时选好的床位。
        if (request.bed_no) {
            const mine = bedOptions.value.find((b) => b.bed_no === Number(request.bed_no));
            if (mine) { mine.occupied = false; mine.label = `床位 ${mine.bed_no}（预安排）`; }
            personForm.bed_no = Number(request.bed_no);
        }
        Object.assign(personForm, {
            name: request.name, student_no: request.student_no, gender: request.gender || '',
            // 是否完成手续由办理人明确选择；选「否」只保存信息并发送补办待办
            stay_status: 'pending_checkin', is_procedure_done: false,
            check_in_at: personForm.check_in_at || new Date().toISOString().slice(0, 10),
        });
    } else if (type === 'transfer') {
        await openTransfer(
            { id: request.accommodation_id, name: request.name, student_no: request.student_no, gender: request.gender, room_no: request.from_room_no },
            { room_no: request.from_room_no }
        );
        const room = allRooms.value.find((r) => r.id === request.room_id);
        if (room) {
            roomFloor.value = room.floor ?? null;
            personForm.room_id = room.id;
            await onRoomChange();
            if (request.bed_no) personForm.bed_no = Number(request.bed_no);
        }
    } else {
        await openCheckout(
            { id: request.accommodation_id, name: request.name, student_no: request.student_no, gender: request.gender, room_no: request.from_room_no || request.room_no },
            { id: request.room_id, room_no: request.from_room_no || request.room_no }
        );
    }
    processingRequest.value = request;
    formTitle.value = '办理' + label;
    formVisible.value = true;
}

async function onPersonSave() {
    await personFormRef.value.validate();
    saving.value = true;
    try {
        // 预操作（房源管理）：只建申请单，不动 accommodations；住宿办理红点=未办理申请数，建单后即时刷新
        if (mode.value === 'preCheckin') {
            await accommodationRequestApi.store({
                type: 'checkin', student_no: personForm.student_no, name: personForm.name,
                gender: personForm.gender, room_id: personForm.room_id,
                bed_no: personForm.bed_no ? Number(personForm.bed_no) : null,
            });
            ElMessage.success('已创建预安排入住申请单，请到「住宿办理」处理');
            formVisible.value = false;
            auth.refreshPendingCounts();
            emit('saved');
            return;
        }
        if (mode.value === 'preTransfer') {
            await accommodationRequestApi.store({
                type: 'transfer', student_no: personForm.student_no, name: personForm.name,
                room_id: personForm.room_id, bed_no: personForm.bed_no ? Number(personForm.bed_no) : null,
                accommodation_id: editId.value,
            });
            ElMessage.success('已创建预调宿申请单，请到「住宿办理」处理');
            formVisible.value = false;
            auth.refreshPendingCounts();
            emit('saved');
            return;
        }
        if (mode.value === 'preCheckout') {
            await accommodationRequestApi.store({
                type: 'checkout', student_no: personForm.student_no, name: personForm.name,
                accommodation_id: editId.value,
            });
            ElMessage.success('已创建预退宿申请单，请到「住宿办理」处理');
            formVisible.value = false;
            auth.refreshPendingCounts();
            emit('saved');
            return;
        }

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
        if (mode.value === 'checkin') {
            const payload = {
                ...common, room_id: personForm.room_id, biz_type: 'checkin',
                check_in_at: personForm.check_in_at || null, check_out_at: personForm.check_out_at || null,
            };
            if (processingRequest.value) {
                await accommodationRequestApi.process(processingRequest.value.id, payload);
            } else {
                await accommodationApi.store(payload);
            }
        } else if (mode.value === 'edit') {
            await accommodationApi.update(editId.value, {
                ...common, room_id: personForm.room_id, biz_type: bizType.value,
                check_in_at: personForm.check_in_at || null, check_out_at: personForm.check_out_at || null,
                // 调宿/退宿办理字段：编辑时同详情一样按条件展示并允许修改
                has_transfer_application: personForm.has_transfer_application,
                has_checkout_order: personForm.has_checkout_order,
                card_returned: personForm.card_returned,
                card_transferred: personForm.card_transferred,
                is_belongings_cleared: personForm.is_belongings_cleared,
                furniture_state: personForm.furniture_state || null,
                access_action: personForm.access_action || null,
            });
        } else if (mode.value === 'transfer') {
            const payload = {
                room_id: personForm.room_id, check_in_at: personForm.check_in_at,
                bed_no: personForm.bed_no ? Number(personForm.bed_no) : null,
                planned_transfer_at: personForm.planned_transfer_at || null,
                has_transfer_application: personForm.has_transfer_application,
                card_transferred: personForm.card_transferred,
                is_belongings_cleared: personForm.is_belongings_cleared,
                furniture_state: personForm.furniture_state || null,
                remark: personForm.remark || null,
            };
            if (processingRequest.value) {
                await accommodationRequestApi.process(processingRequest.value.id, { biz_type: 'transfer', ...common, ...payload });
            } else {
                await accommodationApi.transfer(editId.value, payload);
            }
        } else if (mode.value === 'checkout') {
            const payload = {
                check_out_at: personForm.check_out_at,
                has_checkout_order: personForm.has_checkout_order,
                card_returned: personForm.card_returned,
                is_belongings_cleared: personForm.is_belongings_cleared,
                furniture_state: personForm.furniture_state || null,
                remark: personForm.remark || null,
            };
            if (processingRequest.value) {
                await accommodationRequestApi.process(processingRequest.value.id, { biz_type: 'checkout', ...payload });
            } else {
                await accommodationApi.checkout(editId.value, payload);
            }
        }
        ElMessage.success(mode.value === 'transfer' && personForm.planned_transfer_at
            ? '计划调宿已登记，到期自动办理'
            : (processingRequest.value ? '办理完成' : '已保存'));
        formVisible.value = false;
        // 办理会推动申请单转 processed / 产生补办待办，红点随之变化
        auth.refreshPendingCounts();
        emit('saved');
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
        saving.value = false;
    }
}

defineExpose({ openDetail, openCheckin, openEdit, openTransfer, openCheckout, openPreCheckin, openPreTransfer, openPreCheckout, openProcess, refreshDetail });
</script>

<style scoped>
/* 详情分组区块：标题行 + 区块间距 */
.acm-desc { margin-bottom: 18px; }
.acm-desc:last-child { margin-bottom: 0; }
.acm-desc :deep(.el-descriptions__title) { font-size: 14px; font-weight: 600; color: var(--el-text-color-primary); }
.acm-desc :deep(.el-descriptions__label) { width: 140px; font-weight: 500; }

/* 表单分组标题：与详情分组同风格 */
.form-sec-title {
    font-size: 14px;
    font-weight: 600;
    color: var(--el-text-color-primary);
    padding: 4px 0 10px;
    margin-bottom: 4px;
    border-bottom: 1px solid var(--el-border-color-lighter);
}
/* 表单标签不折行（如「手续办理是否完成」8 字标签） */
:deep(.el-form-item__label) {
    white-space: nowrap;
}
</style>
