import http from './index';

/** 物资管理接口（走 menu:material 权限）：资产台账 + 报废审批单 */
export const materialApi = {
    // 资产台账
    list: (params) => http.get('/assets', { params }),
    summary: (params) => http.get('/assets/summary', { params }),
    options: () => http.get('/assets/options'),
    store: (data) => http.post('/assets', data),
    update: (id, data) => http.put(`/assets/${id}`, data),
    use: (id, data) => http.post(`/assets/${id}/use`, data),
    returnToStock: (id) => http.post(`/assets/${id}/return`),
    destroy: (id) => http.delete(`/assets/${id}`),
    export: (params) => http.get('/assets/export', { params, responseType: 'blob' }),
    template: () => http.get('/assets/template', { responseType: 'blob', timeout: 60000 }),
    import: (formData) => http.post('/assets/import', formData, {
        headers: { 'Content-Type': 'multipart/form-data' },
    }),
    // 报废审批单
    scrapList: (params) => http.get('/scrap-applications', { params }),
    scrapOptions: () => http.get('/scrap-applications/options'),
    scrapShow: (id) => http.get(`/scrap-applications/${id}`),
    scrapStore: (data) => http.post('/scrap-applications', data),
    scrapUpdate: (id, data) => http.put(`/scrap-applications/${id}`, data),
    scrapDestroy: (id) => http.delete(`/scrap-applications/${id}`),
    scrapExport: (params) => http.get('/scrap-applications/export', { params, responseType: 'blob' }),
};
