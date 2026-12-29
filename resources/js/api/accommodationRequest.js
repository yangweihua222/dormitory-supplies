import http from './index';

/** 住宿预操作单（房源管理创建 → 住宿办理执行） */
export const accommodationRequestApi = {
    /** 待办理申请单列表 */
    list: (params) => http.get('/accommodation-requests', { params }),
    /** 创建预操作单（只建单，不占床位） */
    store: (data) => http.post('/accommodation-requests', data),
    /** 办理：执行真入住/调宿/退宿并关闭申请单 */
    process: (id, data) => http.post(`/accommodation-requests/${id}/process`, data),
    /** 搜索在住学生（弹住宿详情卡片） */
    search: (params) => http.get('/accommodation-requests/search', { params }),
    /** 导入 / 模板 / 导出（申请单口径） */
    import: (formData) => http.post('/accommodation-requests/import', formData, { headers: { 'Content-Type': 'multipart/form-data' }, timeout: 120000 }),
    template: () => http.get('/accommodation-requests/template', { responseType: 'blob' }),
    export: (params) => http.get('/accommodation-requests/export', { params, responseType: 'blob', timeout: 60000 }),
    /** 批量退宿：只填学号，先匹配预览、确认后生成预退宿申请单 */
    previewCheckout: (formData) => http.post('/accommodation-requests/import-checkout/preview', formData, { headers: { 'Content-Type': 'multipart/form-data' }, timeout: 120000 }),
    importCheckout: (formData) => http.post('/accommodation-requests/import-checkout', formData, { headers: { 'Content-Type': 'multipart/form-data' }, timeout: 120000 }),
    checkoutTemplate: () => http.get('/accommodation-requests/checkout-template', { responseType: 'blob' }),
};
