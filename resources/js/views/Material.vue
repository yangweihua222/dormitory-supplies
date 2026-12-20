<template>
  <div class="qt-page">
    <el-tabs v-model="activeTab" class="ec-tabs" @tab-change="onTabChange">
      <el-tab-pane label="全部资产" name="all" />
      <el-tab-pane label="库存资产" name="stock" />
      <el-tab-pane label="在用资产" name="in_use" />
      <el-tab-pane label="报废资产" name="scrapped" />
      <el-tab-pane label="报废审批单" name="scrap" />
    </el-tabs>

    <!-- ============ 资产视图（全部 / 库存 / 在用 / 报废，同一张表按状态筛选） ============ -->
    <template v-if="activeTab !== 'scrap'">
      <div class="qt-filter-bar">
        <template v-if="activeTab === 'in_use'">
          <div class="qt-filter">
            <span class="qt-filter-label">房间</span>
            <el-input v-model.trim="query.location" placeholder="使用地点" clearable style="width:130px" @keyup.enter="search" />
          </div>
          <div class="qt-filter">
            <span class="qt-filter-label">资产名称</span>
            <el-input v-model.trim="query.asset_name" placeholder="名称/类型" clearable style="width:140px" @keyup.enter="search" />
          </div>
          <div class="qt-filter">
            <span class="qt-filter-label">使用状态</span>
            <el-select v-model="query.use_status" placeholder="全部" clearable style="width:110px">
              <el-option v-for="o in useStatuses" :key="o.value" :label="o.label" :value="o.value" />
            </el-select>
          </div>
          <div class="qt-filter">
            <span class="qt-filter-label">管理人</span>
            <el-input v-model.trim="query.manager" placeholder="管理人" clearable style="width:120px" @keyup.enter="search" />
          </div>
        </template>
        <template v-else>
          <div v-if="activeTab === 'all'" class="qt-filter">
            <span class="qt-filter-label">状态</span>
            <el-select v-model="query.status" placeholder="全部状态" clearable style="width:130px">
              <el-option v-for="o in statuses" :key="o.value" :label="o.label" :value="o.value" />
            </el-select>
          </div>
          <div class="qt-filter">
            <span class="qt-filter-label">资产编号</span>
            <el-input v-model.trim="query.asset_no" placeholder="编号" clearable style="width:150px" @keyup.enter="search" />
          </div>
          <div class="qt-filter">
            <span class="qt-filter-label">资产名称</span>
            <el-select v-model="query.asset_name" placeholder="全部" clearable filterable style="width:150px">
              <el-option v-for="o in furnitureTypes" :key="o.value" :label="o.label" :value="o.value" />
            </el-select>
          </div>
        </template>
        <el-button type="primary" @click="search"><QtIcon name="search" :size="13" />&nbsp;查询</el-button>
        <el-button @click="reset"><QtIcon name="refresh" :size="13" />&nbsp;重置</el-button>
        <el-button :loading="exporting" @click="onExport"><QtIcon name="download" :size="13" />&nbsp;导出</el-button>
        <el-button v-if="activeTab === 'stock' || activeTab === 'all'" @click="openImport"><QtIcon name="upload" :size="13" />&nbsp;导入</el-button>
        <el-button v-if="activeTab === 'stock' || activeTab === 'all'" type="primary" style="margin-left:auto;" @click="openCreate">
          <QtIcon name="plus" :size="13" />&nbsp;入库登记
        </el-button>
      </div>

      <div class="qt-table-wrap">
        <!-- 在用：逐件列表 -->
        <el-table v-if="activeTab === 'in_use'" :data="rows" v-loading="loading" style="width:100%" row-key="id">
          <el-table-column type="index" label="序号" width="70" :index="(i) => (query.page - 1) * query.pageSize + i + 1" />
          <el-table-column prop="location" label="使用地点" width="100" />
          <el-table-column prop="asset_name" label="资产名称" min-width="130" />
          <el-table-column prop="asset_no" label="资产编号" min-width="120">
            <template #default="{ row }">{{ row.asset_no || '—' }}</template>
          </el-table-column>
          <el-table-column prop="purchase_date" label="购置年限" width="110">
            <template #default="{ row }">{{ row.purchase_date || '—' }}</template>
          </el-table-column>
          <el-table-column prop="use_status" label="使用状态" width="100">
            <template #default="{ row }">{{ row.use_status || '—' }}</template>
          </el-table-column>
          <el-table-column prop="manager" label="管理人" width="110">
            <template #default="{ row }">{{ row.manager || '—' }}</template>
          </el-table-column>
          <el-table-column prop="remark" label="备注" min-width="130" show-overflow-tooltip>
            <template #default="{ row }">{{ row.remark || '—' }}</template>
          </el-table-column>
          <el-table-column label="操作" width="240" fixed="right">
            <template #default="{ row }">
              <div class="row-actions">
                <a class="qt-link" @click="openEdit(row)"><QtIcon name="edit" :size="13" /> 编辑</a>
                <a class="qt-link" @click="openScrapFor(row)"><QtIcon name="trash" :size="13" /> 申请报废</a>
                <a class="qt-link" @click="onReturn(row)">退库</a>
              </div>
            </template>
          </el-table-column>
          <template #empty><el-empty description="暂无在用资产" /></template>
        </el-table>

        <!-- 库存 / 报废：逐件平铺列表（与在用一致，一行一件） -->
        <el-table v-else :data="rows" v-loading="loading" style="width:100%" row-key="id">
          <el-table-column type="index" label="序号" width="70" :index="(i) => (query.page - 1) * query.pageSize + i + 1" />
          <el-table-column v-if="activeTab === 'all'" label="状态" width="100">
            <template #default="{ row }">
              <el-tag :type="row.status_tag || 'info'" size="small">{{ row.status_label || '—' }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column prop="asset_no" label="资产编号" min-width="130">
            <template #default="{ row }">{{ row.asset_no || '—' }}</template>
          </el-table-column>
          <el-table-column prop="asset_name" label="资产名称" min-width="140">
            <template #default="{ row }">{{ row.asset_name || '—' }}</template>
          </el-table-column>
          <el-table-column prop="spec_model" label="规格型号" min-width="130">
            <template #default="{ row }">{{ row.spec_model || '—' }}</template>
          </el-table-column>
          <el-table-column prop="unit_price" label="单价" width="100">
            <template #default="{ row }">{{ row.unit_price != null ? '¥' + row.unit_price : '—' }}</template>
          </el-table-column>
          <el-table-column prop="purchase_date" label="购置年限" width="110">
            <template #default="{ row }">{{ row.purchase_date || '—' }}</template>
          </el-table-column>
          <el-table-column v-if="activeTab === 'scrapped' || activeTab === 'all'" label="报废原因" min-width="120">
            <template #default="{ row }">{{ reasonLabel(row.scrap_reason) }}</template>
          </el-table-column>
          <el-table-column prop="remark" label="备注" min-width="130" show-overflow-tooltip>
            <template #default="{ row }">{{ row.remark || '—' }}</template>
          </el-table-column>
          <el-table-column v-if="activeTab !== 'scrapped'" label="操作" width="300" fixed="right">
            <template #default="{ row }">
              <div class="row-actions">
                <template v-if="row.status === 'stock'">
                  <a class="qt-link" @click="openUse(row)">领用</a>
                  <a class="qt-link" @click="openEdit(row)"><QtIcon name="edit" :size="13" /> 编辑</a>
                  <a class="qt-link" @click="openScrapFor(row)"><QtIcon name="trash" :size="13" /> 申请报废</a>
                  <a class="qt-link danger" @click="onDelete(row)"><QtIcon name="trash" :size="13" /> 删除</a>
                </template>
                <template v-else-if="row.status === 'in_use'">
                  <a class="qt-link" @click="openEdit(row)"><QtIcon name="edit" :size="13" /> 编辑</a>
                  <a class="qt-link" @click="openScrapFor(row)"><QtIcon name="trash" :size="13" /> 申请报废</a>
                  <a class="qt-link" @click="onReturn(row)">退库</a>
                  <a class="qt-link danger" @click="onDelete(row)"><QtIcon name="trash" :size="13" /> 删除</a>
                </template>
              </div>
            </template>
          </el-table-column>
          <template #empty><el-empty :description="activeTab === 'stock' ? '暂无库存资产' : activeTab === 'all' ? '暂无资产' : '暂无报废资产'" /></template>
        </el-table>

        <div style="display:flex;justify-content:flex-end;margin-top:14px;">
          <el-pagination background layout="total, sizes, prev, pager, next" :total="total"
            :page-sizes="[10, 15, 20, 30]" :page-size="query.pageSize" :current-page="query.page"
            @size-change="(size) => { query.pageSize = size; query.page = 1; load(1); }" @current-change="(p) => load(p)" />
        </div>
      </div>
    </template>

    <!-- ============ 报废审批单 ============ -->
    <template v-else>
      <div class="qt-filter-bar">
        <div class="qt-filter">
          <span class="qt-filter-label">申请人</span>
          <el-input v-model.trim="sqQuery.applicant" placeholder="申请人" clearable style="width:140px" @keyup.enter="loadScrap" />
        </div>
        <div class="qt-filter">
          <span class="qt-filter-label">日期</span>
          <el-date-picker v-model="sqQuery.apply_date" type="date" value-format="YYYY-MM-DD" placeholder="请选择" style="width:150px" />
        </div>
        <el-button type="primary" @click="loadScrap"><QtIcon name="search" :size="13" />&nbsp;查询</el-button>
        <el-button :loading="exporting" @click="onScrapExport"><QtIcon name="download" :size="13" />&nbsp;导出明细</el-button>
        <el-button type="primary" style="margin-left:auto;" @click="openScrapCreate">
          <QtIcon name="plus" :size="13" />&nbsp;新增审批单
        </el-button>
      </div>
      <div class="qt-table-wrap">
        <el-table :data="scrapRows" v-loading="scrapLoading" style="width:100%">
          <el-table-column type="index" label="序号" width="70" :index="(i) => (sqQuery.page - 1) * sqQuery.pageSize + i + 1" />
          <el-table-column prop="form_unit" label="填表单位" min-width="140">
            <template #default="{ row }">{{ row.form_unit || '—' }}</template>
          </el-table-column>
          <el-table-column prop="applicant" label="申请人" width="110">
            <template #default="{ row }">{{ row.applicant || '—' }}</template>
          </el-table-column>
          <el-table-column prop="apply_date" label="日期" width="120">
            <template #default="{ row }">{{ row.apply_date || '—' }}</template>
          </el-table-column>
          <el-table-column prop="total_count" label="总件数" width="100" />
          <el-table-column label="价格合计" width="120">
            <template #default="{ row }">{{ row.total_price != null ? '¥' + row.total_price : '—' }}</template>
          </el-table-column>
          <el-table-column label="操作" width="240" fixed="right">
            <template #default="{ row }">
              <div class="row-actions">
                <a class="qt-link" @click="openScrapDetail(row)"><QtIcon name="eye" :size="13" /> 查看</a>
                <a class="qt-link" @click="onPrint(row)">打印</a>
                <a class="qt-link" @click="openScrapEdit(row)"><QtIcon name="edit" :size="13" /> 编辑</a>
                <a class="qt-link danger" @click="onScrapDelete(row)"><QtIcon name="trash" :size="13" /> 删除</a>
              </div>
            </template>
          </el-table-column>
          <template #empty><el-empty description="暂无报废审批单" /></template>
        </el-table>
        <div style="display:flex;justify-content:flex-end;margin-top:14px;">
          <el-pagination background layout="total, sizes, prev, pager, next" :total="scrapTotal"
            :page-sizes="[10, 15, 20, 30]" :page-size="sqQuery.pageSize" :current-page="sqQuery.page"
            @size-change="(size) => { sqQuery.pageSize = size; sqQuery.page = 1; loadScrap(1); }" @current-change="(p) => loadScrap(p)" />
        </div>
      </div>
    </template>

    <!-- 入库 / 编辑 资产弹窗 -->
    <el-dialog v-model="assetDialog.visible" :title="assetDialogTitle" width="560px" :close-on-click-modal="false" destroy-on-close>
      <el-form ref="assetFormRef" class="ec-form" :model="assetForm" :rules="assetRules" label-width="100px" label-position="left">
        <el-form-item label="资产名称" prop="asset_name">
          <el-select v-model="assetForm.asset_name" filterable allow-create default-first-option placeholder="选择或输入"
            style="width:100%">
            <el-option v-for="o in furnitureTypes" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="资产编号" prop="asset_no">
          <el-input v-model.trim="assetForm.asset_no" placeholder="选填" />
        </el-form-item>
        <el-form-item label="规格型号" prop="spec_model">
          <el-input v-model.trim="assetForm.spec_model" placeholder="选填，如 850*500*2100" />
        </el-form-item>
        <el-form-item label="单价" prop="unit_price">
          <el-input-number v-model="assetForm.unit_price" :min="0" :precision="2" :controls="false" align="left" placeholder="选填" style="width:100%" />
        </el-form-item>
        <el-form-item label="购置年月" prop="purchase_date">
          <el-input v-model.trim="assetForm.purchase_date" placeholder="选填，如 2018 / 2012.8.20" />
        </el-form-item>
        <el-form-item v-if="assetDialog.isEdit && assetDialog.status === 'in_use'" label="使用状态" prop="use_status">
          <el-radio-group v-model="assetForm.use_status">
            <el-radio v-for="o in useStatuses" :key="o.value" :value="o.value">{{ o.label }}</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item v-if="assetDialog.isEdit && assetDialog.status === 'in_use'" label="管理人" prop="manager">
          <el-select v-model="assetForm.manager" filterable clearable placeholder="选择管理人" style="width:100%">
            <el-option v-for="u in userOptions" :key="u.id" :label="u.username" :value="u.username" />
          </el-select>
        </el-form-item>
        <el-form-item label="备注" prop="remark">
          <el-input v-model.trim="assetForm.remark" type="textarea" :rows="2" placeholder="选填" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="assetDialog.visible = false">取消</el-button>
        <el-button type="primary" :loading="assetDialog.saving" @click="onAssetSubmit">保存</el-button>
      </template>
    </el-dialog>

    <!-- 领用弹窗 -->
    <el-dialog v-model="useDialog.visible" title="领用登记" width="480px" :close-on-click-modal="false" destroy-on-close>
      <el-form ref="useFormRef" class="ec-form" :model="useForm" :rules="useRules" label-width="100px" label-position="left">
        <el-form-item label="资产名称">
          <el-input :model-value="useForm.asset_name" disabled />
        </el-form-item>
        <el-form-item label="使用地点" prop="location">
          <el-select v-model="useForm.location" filterable allow-create default-first-option placeholder="选择或输入房间号"
            style="width:100%">
            <el-option v-for="r in roomOptions" :key="r.room_no" :label="r.room_no" :value="r.room_no" />
          </el-select>
        </el-form-item>
        <el-form-item label="使用状态" prop="use_status">
          <el-radio-group v-model="useForm.use_status">
            <el-radio v-for="o in useStatuses" :key="o.value" :value="o.value">{{ o.label }}</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item label="管理人" prop="manager">
          <el-select v-model="useForm.manager" filterable clearable placeholder="选择管理人" style="width:100%">
            <el-option v-for="u in userOptions" :key="u.id" :label="u.username" :value="u.username" />
          </el-select>
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="useDialog.visible = false">取消</el-button>
        <el-button type="primary" :loading="useDialog.saving" @click="onUseSubmit">确认领用</el-button>
      </template>
    </el-dialog>

    <!-- 资产导入弹窗 -->
    <el-dialog v-model="importDialog.visible" title="导入资产" width="480px" :close-on-click-modal="false" destroy-on-close>
      <div class="import-hint">请先 <a class="qt-link" @click="downloadTemplate">下载导入模板</a>，按模板列顺序填写后再上传。</div>
      <el-upload :auto-upload="false" :limit="1" accept=".xlsx,.xls" :on-change="onImportFileChange" :on-remove="onImportFileRemove">
        <el-button><QtIcon name="upload" :size="13" />&nbsp;选择文件</el-button>
        <template #tip>
          <div class="el-upload__tip">列顺序：资产编号、资产名称、规格型号、单价、购置年限、备注；资产名称必填。导入后统一进入「库存资产」。</div>
        </template>
      </el-upload>
      <div v-if="importResult" style="margin-top:12px;">
        <el-alert :title="importResult.message || '导入完成'" :type="importResult.errors?.length ? 'warning' : 'success'" :closable="false" show-icon />
        <div v-for="(e, i) in (importResult.errors || []).slice(0, 10)" :key="i" class="import-error">{{ e }}</div>
      </div>
      <template #footer>
        <el-button @click="importDialog.visible = false">取消</el-button>
        <el-button type="primary" :loading="importDialog.saving" :disabled="!importFile" @click="onImportSubmit">开始导入</el-button>
      </template>
    </el-dialog>

    <!-- 报废审批单 新增/编辑 弹窗（两段式） -->
    <el-dialog v-model="scrapDialog.visible" :title="scrapDialog.isEdit ? '编辑报废审批单' : '新增报废审批单'"
      width="1120px" top="4vh" :close-on-click-modal="false" destroy-on-close>
      <el-form ref="scrapFormRef" class="ec-form" :model="scrapForm" label-width="90px" label-position="left">
        <div class="scrap-head">
          <el-form-item label="填表单位"><el-input v-model.trim="scrapForm.form_unit" placeholder="如 国际学院" /></el-form-item>
          <el-form-item label="申请人"><el-input v-model.trim="scrapForm.applicant" placeholder="申请人" /></el-form-item>
          <el-form-item label="电话"><el-input v-model.trim="scrapForm.phone" placeholder="联系电话" /></el-form-item>
          <el-form-item label="日期"><el-date-picker v-model="scrapForm.apply_date" type="date" value-format="YYYY-MM-DD" placeholder="选择日期" /></el-form-item>
        </div>
        <div class="scrap-items-head">
          <span>报废明细</span>
          <el-button size="small" type="primary" plain @click="addScrapItem"><QtIcon name="plus" :size="12" /> 添加一行</el-button>
        </div>
        <el-table :data="scrapForm.items" class="scrap-items-table" border style="width:100%">
          <el-table-column label="资产编号" min-width="180">
            <template #default="{ row }">
              <el-autocomplete v-model="row.asset_no" :fetch-suggestions="fetchAssetSuggestions"
                trigger-on-focus :debounce="250" clearable placeholder="输入编号联想" style="width:100%"
                @input="row.asset_id = null" @select="(item) => onAssetSuggestionSelect(row, item)">
                <template #default="{ item }">
                  <div class="asset-suggestion">
                    <span class="asset-suggestion-no">{{ item.asset_no || '（无编号）' }}</span>
                    <span class="asset-suggestion-name">{{ item.asset_name }}</span>
                    <span class="asset-suggestion-status">{{ item.status_label }}</span>
                  </div>
                </template>
              </el-autocomplete>
            </template>
          </el-table-column>
          <el-table-column label="设备名称" min-width="130">
            <template #default="{ row }"><el-input v-model.trim="row.device_name" /></template>
          </el-table-column>
          <el-table-column label="规格型号" min-width="120">
            <template #default="{ row }"><el-input v-model.trim="row.spec_model" /></template>
          </el-table-column>
          <el-table-column label="单价" width="110">
            <template #default="{ row }"><el-input-number v-model="row.unit_price" :min="0" :precision="2" :controls="false" align="left" style="width:100%" /></template>
          </el-table-column>
          <el-table-column label="购置年月" min-width="110">
            <template #default="{ row }"><el-input v-model.trim="row.purchase_date" /></template>
          </el-table-column>
          <el-table-column label="报废原因" min-width="180">
            <template #default="{ row }">
              <el-select v-model="row.scrap_reason" placeholder="选择" style="width:100%">
                <el-option v-for="o in scrapReasons" :key="o.value" :label="o.label" :value="o.value" />
              </el-select>
            </template>
          </el-table-column>
          <el-table-column label="存放地点" min-width="110">
            <template #default="{ row }"><el-input v-model.trim="row.location" /></template>
          </el-table-column>
          <el-table-column label="操作" width="90" fixed="right">
            <template #default="{ $index }">
              <div class="row-actions">
                <a class="qt-link danger" @click="removeScrapItem($index)">删除</a>
              </div>
            </template>
          </el-table-column>
        </el-table>
        <div class="scrap-total">总件数：{{ scrapForm.items.length }} 件　|　价格合计：¥{{ scrapTotalPrice }}</div>
        <div class="scrap-sign-head">签字区（登记后供打印，可线下手签）</div>
        <div class="scrap-sign-grid">
          <div v-for="s in signFields" :key="s.key" class="scrap-sign-cell">
            <span class="scrap-sign-label">{{ s.label }}</span>
            <el-input v-model.trim="scrapForm[s.key]" placeholder="签字" size="small" />
            <el-input v-model.trim="scrapForm[s.dateKey]" placeholder="年 月 日" size="small" />
          </div>
        </div>
      </el-form>
      <template #footer>
        <el-button @click="scrapDialog.visible = false">取消</el-button>
        <el-button type="primary" :loading="scrapDialog.saving" @click="onScrapSubmit">保存</el-button>
      </template>
    </el-dialog>

    <!-- 审批单详情（只读） -->
    <el-dialog v-model="scrapDetail.visible" title="报废审批单详情" width="960px" top="4vh">
      <template v-if="scrapDetail.row">
        <el-descriptions :column="4" border size="small">
          <el-descriptions-item label="填表单位">{{ scrapDetail.row.form_unit || '—' }}</el-descriptions-item>
          <el-descriptions-item label="申请人">{{ scrapDetail.row.applicant || '—' }}</el-descriptions-item>
          <el-descriptions-item label="电话">{{ scrapDetail.row.phone || '—' }}</el-descriptions-item>
          <el-descriptions-item label="日期">{{ scrapDetail.row.apply_date || '—' }}</el-descriptions-item>
        </el-descriptions>
        <el-table :data="scrapDetail.row.items || []" size="small" border style="width:100%;margin-top:12px">
          <el-table-column type="index" label="序号" width="55" />
          <el-table-column prop="asset_no" label="资产编号" min-width="120" />
          <el-table-column prop="device_name" label="设备名称" min-width="120" />
          <el-table-column prop="spec_model" label="规格型号" min-width="110" />
          <el-table-column prop="unit_price" label="单价" width="90" />
          <el-table-column prop="purchase_date" label="购置年月" min-width="110" />
          <el-table-column label="报废原因" min-width="180">
            <template #default="{ row }">{{ reasonLabel(row.scrap_reason) }}</template>
          </el-table-column>
          <el-table-column prop="location" label="存放地点" min-width="110" />
        </el-table>
        <div class="scrap-total">总件数：{{ scrapDetail.row.total_count }} 件　|　价格合计：¥{{ scrapDetail.row.total_price }}</div>
      </template>
    </el-dialog>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import QtIcon from '../components/QtIcon.vue';
import { materialApi } from '../api/material';
import { roomApi } from '../api/room';
import http from '../api';

const ACTIVE = { ALL: 'all', STOCK: 'stock', IN_USE: 'in_use', SCRAPPED: 'scrapped' };
const activeTab = ref(ACTIVE.ALL);
const statuses = ref([]);
const furnitureTypes = ref([]);
const useStatuses = ref([]);
const scrapReasons = ref([]);
const roomOptions = ref([]);
const userOptions = ref([]);

// 资产列表状态
const rows = ref([]);
const total = ref(0);
const loading = ref(false);
const exporting = ref(false);
const query = reactive({
    status: '', location: '', asset_name: '', asset_no: '', use_status: '', manager: '',
    page: 1, pageSize: 10,
});

function emptyQuery() {
    return { status: '', location: '', asset_name: '', asset_no: '', use_status: '', manager: '', page: 1, pageSize: 10 };
}

async function load(page = 1) {
    // 全部资产视图：status 为空即不过滤，下拉可用于按状态筛选；其余 Tab 固定各自状态
    if (activeTab.value !== ACTIVE.ALL) query.status = activeTab.value;
    query.page = page;
    loading.value = true;
    try {
        const res = await materialApi.list(query);
        rows.value = res.data.list || [];
        total.value = res.data.total || 0;
    } finally {
        loading.value = false;
    }
}
function onTabChange(name) {
    if (name === 'scrap') {
        loadScrap(1);
        return;
    }
    Object.assign(query, emptyQuery());
    reload();
}
function search() { load(1); }
function reset() { Object.assign(query, emptyQuery()); load(1); }
function reload() {
    load(1);
}
function reasonLabel(code) { return scrapReasons.value.find((o) => o.value === code)?.label || code || '—'; }

async function onExport() {
    exporting.value = true;
    try {
        const params = { status: activeTab.value === ACTIVE.ALL ? (query.status || '') : activeTab.value };
        if (activeTab.value === ACTIVE.IN_USE) {
            if (query.location) params.location = query.location;
            if (query.asset_name) params.asset_name = query.asset_name;
            if (query.use_status) params.use_status = query.use_status;
            if (query.manager) params.manager = query.manager;
        } else {
            if (query.asset_name) params.asset_name = query.asset_name;
            if (query.asset_no) params.asset_no = query.asset_no;
        }
        const res = await materialApi.export(params);
        downloadBlob(res, '资产台账.xlsx');
        ElMessage.success('导出成功');
    } catch {
        ElMessage.error('导出失败，请重试');
    } finally {
        exporting.value = false;
    }
}
function downloadBlob(res, fallback) {
    // http 响应拦截器已返回 res.data（blob 请求下即 Blob 本身），不是 axios response 对象；
    // 若按 res.data 取值会得到 undefined，下载出内容为 "undefined" 的坏文件。
    const blob = res instanceof Blob ? res : new Blob([res?.data ?? res]);
    const disposition = res?.headers?.['content-disposition'] || '';
    const m = disposition.match(/filename\*=UTF-8''([^;]+)/);
    let name = fallback;
    if (m) { try { name = decodeURIComponent(m[1]); } catch { /* fallback */ } }
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url; link.download = name;
    document.body.appendChild(link); link.click(); document.body.removeChild(link);
    URL.revokeObjectURL(url);
}

// 资产 入库/编辑
const assetFormRef = ref();
const assetDialog = reactive({ visible: false, isEdit: false, saving: false, id: null, status: null });
const emptyAssetForm = () => ({
    asset_name: '', asset_no: '', spec_model: '', unit_price: null, purchase_date: '',
    use_status: '在用', manager: '', remark: '',
});
const assetForm = reactive(emptyAssetForm());
const assetRules = { asset_name: [{ required: true, message: '请选择或输入资产名称', trigger: 'change' }] };
const assetDialogTitle = computed(() => (assetDialog.isEdit ? '编辑资产' : '入库登记'));

function openCreate() {
    Object.assign(assetForm, emptyAssetForm());
    assetDialog.isEdit = false; assetDialog.id = null; assetDialog.status = null; assetDialog.visible = true;
}
function openEdit(row) {
    Object.assign(assetForm, emptyAssetForm(), {
        asset_name: row.asset_name || '', asset_no: row.asset_no || '', spec_model: row.spec_model || '',
        unit_price: row.unit_price != null ? Number(row.unit_price) : null, purchase_date: row.purchase_date || '',
        use_status: row.use_status || '在用', manager: row.manager || '', remark: row.remark || '',
    });
    assetDialog.isEdit = true; assetDialog.id = row.id; assetDialog.status = row.status; assetDialog.visible = true;
}
async function onAssetSubmit() {
    await assetFormRef.value.validate();
    assetDialog.saving = true;
    try {
        const payload = {
            asset_name: assetForm.asset_name, asset_no: assetForm.asset_no || null,
            spec_model: assetForm.spec_model || null, unit_price: assetForm.unit_price,
            purchase_date: assetForm.purchase_date || null, use_status: assetForm.use_status,
            manager: assetForm.manager || null, remark: assetForm.remark || null,
        };
        if (assetDialog.isEdit) {
            await materialApi.update(assetDialog.id, payload);
            ElMessage.success('已保存');
        } else {
            await materialApi.store(payload);
            ElMessage.success('已入库');
        }
        assetDialog.visible = false;
        reload();
    } finally {
        assetDialog.saving = false;
    }
}

// 导入
const importDialog = reactive({ visible: false, saving: false });
const importFile = ref(null);
const importResult = ref(null);
function openImport() {
    importFile.value = null;
    importResult.value = null;
    importDialog.visible = true;
}
function onImportFileChange(file) { importFile.value = file.raw || null; }
function onImportFileRemove() { importFile.value = null; }
async function downloadTemplate() {
    try {
        const res = await materialApi.template();
        const blob = new Blob([res], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' });
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = '资产导入模板.xlsx';
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        URL.revokeObjectURL(url);
    } catch { ElMessage.error('模板下载失败，请重试'); }
}
async function onImportSubmit() {
    if (!importFile.value) { ElMessage.warning('请先选择 Excel 文件'); return; }
    const fd = new FormData();
    fd.append('file', importFile.value);
    importDialog.saving = true;
    try {
        const res = await materialApi.import(fd);
        importResult.value = { ...(res.data || {}), message: res.message };
        ElMessage.success(res.message || '导入完成');
        reload();
    } catch (e) {
        importResult.value = e?.data ? { ...e.data, message: e?.data?.message || e?.message } : { errors: [], message: e?.message || '导入失败' };
        ElMessage.error(e?.data?.message || e?.message || '导入失败');
    } finally {
        importDialog.saving = false;
    }
}

// 领用
const useFormRef = ref();
const useDialog = reactive({ visible: false, saving: false, id: null });
const useForm = reactive({ asset_name: '', location: '', use_status: '在用', manager: '' });
const useRules = {
    location: [{ required: true, message: '请选择或输入使用地点', trigger: 'change' }],
};
function openUse(row) {
    Object.assign(useForm, { asset_name: row.asset_name, location: '', use_status: '在用', manager: '' });
    useDialog.id = row.id; useDialog.visible = true;
}
async function onUseSubmit() {
    await useFormRef.value.validate();
    useDialog.saving = true;
    try {
        await materialApi.use(useDialog.id, {
            location: useForm.location, use_status: useForm.use_status, manager: useForm.manager || null,
        });
        ElMessage.success('已领用');
        useDialog.visible = false;
        reload();
    } finally {
        useDialog.saving = false;
    }
}
async function onReturn(row) {
    try {
        await ElMessageBox.confirm(`确认将「${row.asset_name}」退库？`, '提示', { type: 'warning' });
    } catch { return; }
    try {
        await materialApi.returnToStock(row.id);
        ElMessage.success('已退库');
        reload();
    } catch (e) {
        ElMessage.error(e?.response?.data?.message || '退库失败');
    }
}
async function onDelete(row) {
    try {
        await ElMessageBox.confirm(`确认删除「${row.asset_name}」？`, '提示', { type: 'warning' });
    } catch { return; }
    try {
        await materialApi.destroy(row.id);
        ElMessage.success('已删除');
        reload();
    } catch {
        ElMessage.error('删除失败');
    }
}

// 报废审批单
const scrapRows = ref([]);
const scrapTotal = ref(0);
const scrapLoading = ref(false);
const sqQuery = reactive({ applicant: '', apply_date: '', page: 1, pageSize: 10 });
const signFields = [
    { key: 'signer_applicant', dateKey: 'date_applicant', label: '申请人' },
    { key: 'signer_unit_head', dateKey: 'date_unit_head', label: '申请单位负责人' },
    { key: 'signer_second_unit', dateKey: 'date_second_unit', label: '二级资产管理单位' },
    { key: 'signer_logistics', dateKey: 'date_logistics', label: '技术物资保障中心' },
    { key: 'signer_asset_office', dateKey: 'date_asset_office', label: '国资处负责人' },
    { key: 'signer_receiver', dateKey: 'date_receiver', label: '接收人' },
];
const emptyScrapItem = () => ({ asset_id: null, asset_no: '', device_name: '', spec_model: '', unit_price: null, purchase_date: '', scrap_reason: 'useless', location: '' });
const emptyScrapForm = () => {
    const f = { form_unit: '', applicant: '', phone: '', apply_date: '', items: [emptyScrapItem()] };
    signFields.forEach((s) => { f[s.key] = ''; f[s.dateKey] = ''; });
    return f;
};
const scrapForm = reactive(emptyScrapForm());
const scrapDialog = reactive({ visible: false, isEdit: false, saving: false, id: null });
const scrapTotalPrice = computed(() => scrapForm.items.reduce((sum, it) => sum + (Number(it.unit_price) || 0), 0));

async function loadScrap(page = 1) {
    sqQuery.page = page;
    scrapLoading.value = true;
    try {
        const res = await materialApi.scrapList(sqQuery);
        scrapRows.value = res.data.list || [];
        scrapTotal.value = res.data.total || 0;
    } finally {
        scrapLoading.value = false;
    }
}
// 资产编号联想：远程取 assets 表候选，选中后带出整行信息并关联 asset_id（报废联动靠它）
let assetSuggestSeq = 0;
async function fetchAssetSuggestions(qs, cb) {
    const seq = ++assetSuggestSeq;
    try {
        const res = await materialApi.list({ keyword: (qs || '').trim(), status: '', pageSize: 20 });
        if (seq !== assetSuggestSeq) return;
        cb((res.data.list || []).map((a) => ({
            ...a,
            value: [a.asset_no, a.asset_name].filter(Boolean).join(' · ') || '（无编号）',
        })));
    } catch {
        if (seq === assetSuggestSeq) cb([]);
    }
}
function onAssetSuggestionSelect(row, item) {
    row.asset_id = item.id;
    row.asset_no = item.asset_no || '';
    row.device_name = item.asset_name || '';
    row.spec_model = item.spec_model || '';
    row.unit_price = item.unit_price != null ? Number(item.unit_price) : null;
    row.purchase_date = item.purchase_date || '';
    row.location = item.location || '';
}
function addScrapItem() { scrapForm.items.push(emptyScrapItem()); }
function removeScrapItem(i) { scrapForm.items.splice(i, 1); }
function openScrapCreate() {
    Object.assign(scrapForm, emptyScrapForm());
    scrapDialog.isEdit = false; scrapDialog.id = null; scrapDialog.visible = true;
}
async function openScrapEdit(row) {
    const res = await materialApi.scrapShow(row.id);
    const d = res.data;
    Object.assign(scrapForm, emptyScrapForm(), d, { items: (d.items || []).length ? d.items : [emptyScrapItem()] });
    scrapDialog.isEdit = true; scrapDialog.id = row.id; scrapDialog.visible = true;
}
function openScrapFor(assetRow) {
    Object.assign(scrapForm, emptyScrapForm(), {
        items: [{
            asset_id: assetRow.id, asset_no: assetRow.asset_no || '', device_name: assetRow.asset_name || '',
            spec_model: assetRow.spec_model || '', unit_price: assetRow.unit_price != null ? Number(assetRow.unit_price) : null,
            purchase_date: assetRow.purchase_date || '', scrap_reason: 'useless', location: assetRow.location || '',
        }],
    });
    scrapDialog.isEdit = false; scrapDialog.id = null;
    // 不再强制跳到「报废审批单」Tab：全量/库存视图里就地发起，提交后当前列表直接刷新
    scrapDialog.visible = true;
}
async function onScrapSubmit() {
    scrapDialog.saving = true;
    try {
        const payload = { ...scrapForm };
        if (scrapDialog.isEdit) {
            await materialApi.scrapUpdate(scrapDialog.id, payload);
            ElMessage.success('已保存');
        } else {
            await materialApi.scrapStore(payload);
            ElMessage.success('已提交，相关资产已转入报废');
        }
        scrapDialog.visible = false;
        loadScrap(1);
        reload();
    } finally {
        scrapDialog.saving = false;
    }
}
async function onScrapDelete(row) {
    try {
        await ElMessageBox.confirm(`确认删除 ${row.apply_date || ''} 的报废审批单？`, '提示', { type: 'warning' });
    } catch { return; }
    try {
        await materialApi.scrapDestroy(row.id);
        ElMessage.success('已删除');
        loadScrap();
    } catch {
        ElMessage.error('删除失败');
    }
}
const scrapDetail = reactive({ visible: false, row: null });
async function openScrapDetail(row) {
    const res = await materialApi.scrapShow(row.id);
    scrapDetail.row = res.data; scrapDetail.visible = true;
}
async function onScrapExport() {
    exporting.value = true;
    try {
        const params = {};
        if (sqQuery.applicant) params.applicant = sqQuery.applicant;
        if (sqQuery.apply_date) params.apply_date = sqQuery.apply_date;
        const res = await materialApi.scrapExport(params);
        downloadBlob(res, '资产报废审批明细.xlsx');
        ElMessage.success('导出成功');
    } catch {
        ElMessage.error('导出失败');
    } finally {
        exporting.value = false;
    }
}

// 打印：新开窗口写完整 HTML，按文件4版式还原
async function onPrint(row) {
    const res = await materialApi.scrapShow(row.id);
    const s = res.data;
    const items = s.items || [];
    const rowsHtml = items.map((it, i) => `
      <tr>
        <td>${i + 1}</td><td>${esc(it.asset_no)}</td><td>${esc(it.device_name)}</td>
        <td>${esc(it.spec_model)}</td><td>${esc(it.unit_price)}</td><td>${esc(it.purchase_date)}</td>
        <td>${esc(reasonLabel(it.scrap_reason))}</td><td>${esc(it.location)}</td>
      </tr>`).join('');
    const conditions = [
        '1、超过使用年限、结构陈旧、精度低劣、耗能较大又无法改装利用价值的。',
        '2、已达不到技术安全要求，存在安全隐患。',
        '3、虽能使用，但已属于国家规定淘汰产品。',
        '4、确已丧失效能且无法修复或修复费用过高。',
    ].join('<br>');
    const w = window.open('', '_blank');
    if (!w) { ElMessage.error('请允许弹出窗口后重试'); return; }
    w.document.write(`<!doctype html><html><head><meta charset="utf-8"><title>资产报废审批表</title>
      <style>
        body{font-family:"SimSun","宋体",serif;margin:24px;color:#000;}
        h2{text-align:center;font-size:20px;margin:0 0 16px;}
        table{border-collapse:collapse;width:100%;font-size:13px;}
        th,td{border:1px solid #000;padding:5px 6px;text-align:center;}
        .head td{text-align:left;border:none;padding:4px 6px;}
        .sign td{height:56px;vertical-align:bottom;}
        .note{margin-top:12px;font-size:12px;line-height:1.7;}
        @media print{.noprint{display:none}}
      </style></head><body>
      <div class="noprint" style="text-align:center;margin-bottom:12px">
        <button onclick="window.print()">打印 / 另存为 PDF</button>
      </div>
      <h2>资产报废审批表</h2>
      <table class="head"><tr>
        <td>填表单位：${esc(s.form_unit)}</td><td>申请人：${esc(s.applicant)}</td>
        <td>电话：${esc(s.phone)}</td><td>日期：${esc(s.apply_date)}</td>
      </tr></table>
      <table>
        <thead><tr><th>序号</th><th>资产编号</th><th>设备名称</th><th>规格型号</th><th>单价</th><th>购置年月</th><th>报废原因</th><th>存放地点</th></tr></thead>
        <tbody>${rowsHtml}<tr><td colspan="4">价格合计</td><td colspan="4">${esc(s.total_price)}</td></tr></tbody>
      </table>
      <table class="sign"><tr>
        <td>申请人</td><td>申请单位负责人</td><td>二级资产管理单位意见</td><td>技术物资保障中心</td><td>国资处负责人</td><td>接收人</td>
      </tr><tr>
        <td>${esc(s.signer_applicant)}<br>${esc(s.date_applicant)}</td>
        <td>${esc(s.signer_unit_head)}<br>${esc(s.date_unit_head)}</td>
        <td>${esc(s.signer_second_unit)}<br>${esc(s.date_second_unit)}</td>
        <td>${esc(s.signer_logistics)}<br>${esc(s.date_logistics)}</td>
        <td>${esc(s.signer_asset_office)}<br>${esc(s.date_asset_office)}</td>
        <td>${esc(s.signer_receiver)}<br>${esc(s.date_receiver)}</td>
      </tr></table>
      <div class="note">
        <div>符合以下条件者方可申请报废：<br>${conditions}</div>
        <div style="margin-top:8px">填表说明：本表一式贰份，一份交国有资产与实验室管理处做帐务处理，一份由原使用单位留存备查。本表所列表行数如果不够，请自行填加。</div>
      </div></body></html>`);
    w.document.close();
}
function esc(v) {
    if (v == null || v === '') return '';
    return String(v).replace(/[&<>]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;' }[c]));
}

async function loadOptions() {
    try {
        const res = await materialApi.options();
        statuses.value = res.data.statuses || [];
        furnitureTypes.value = res.data.furnitureTypes || [];
        useStatuses.value = res.data.useStatuses || [];
        scrapReasons.value = res.data.scrapReasons || [];
    } catch { /* 字典失败不影响主流程 */ }
    try {
        const res = await materialApi.scrapOptions();
        if ((res.data?.scrapReasons || []).length) scrapReasons.value = res.data.scrapReasons;
    } catch { /* fallback */ }
    try {
        const res = await roomApi.all();
        roomOptions.value = (res.data || []).filter((r) => !!r.room_no);
    } catch { /* 房源加载失败时仍可手输 */ }
    try {
        const res = await http.get('/users/options');
        userOptions.value = res.data || [];
    } catch { /* 用户字典加载失败不影响主流程 */ }
}

onMounted(() => {
    loadOptions();
    if (activeTab.value === 'scrap') loadScrap(1);
    else load(1);
});
</script>

<style scoped>
.scrap-head { display: grid; grid-template-columns: repeat(4, 1fr); gap: 8px; }
.scrap-items-head { display: flex; align-items: center; justify-content: space-between; margin: 14px 0 10px; font-weight: 500; }
.scrap-total { text-align: right; padding: 12px 0 4px; font-weight: 500; }
.scrap-items-table :deep(.el-table__cell) { padding: 10px 8px; }
.scrap-items-table :deep(.el-table__cell .cell) { padding: 0 4px; }
.asset-suggestion { display: flex; align-items: center; gap: 12px; font-size: 13px; }
.asset-suggestion-no { font-weight: 500; min-width: 88px; }
.asset-suggestion-name { flex: 1; color: var(--color-text-secondary); }
.asset-suggestion-status { font-size: 12px; color: var(--color-text-secondary); }
.scrap-sign-head { font-weight: 500; margin: 8px 0; }
.scrap-sign-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; }
.scrap-sign-cell { display: flex; flex-direction: column; gap: 4px; }
.scrap-sign-label { font-size: 12px; color: var(--color-text-secondary); }
.import-hint { font-size: 12px; color: var(--color-text-secondary); margin-bottom: 10px; }
.import-error { font-size: 12px; color: var(--el-color-danger, #f56c6c); margin-top: 4px; }
.row-actions { display: flex; flex-wrap: nowrap; align-items: center; gap: 10px; white-space: nowrap; }
.row-actions .qt-link { margin-right: 0; white-space: nowrap; }
</style>
