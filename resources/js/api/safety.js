import http from './index';

export const safetyApi = {
    list: (params) => http.get('/safety-checks', { params }),
    export: (params) => http.get('/safety-checks/export', { params, responseType: 'blob', timeout: 60000 }),
    options: () => http.get('/safety-checks/options'),
    // 入室安全检查：按房间维度查记录 / 单条详情
    roomChecks: (params) => http.get('/room-safety/checks', { params }),
    roomChecksExport: (params) => http.get('/room-safety/checks/export', { params, responseType: 'blob', timeout: 60000 }),
    roomShow: (id) => http.get(`/room-safety/checks/${id}`),
    // 检查问题清单及整改：本人参与的未整改汇总（只读，独立权限）
    rectifyList: (params) => http.get('/inspection-rectify', { params }),
    rectifyExport: (params) => http.get('/inspection-rectify/export', { params, responseType: 'blob', timeout: 60000 }),
    rectifyShow: (id) => http.get(`/inspection-rectify/${id}`),
    store: (data) => http.post('/safety-checks', data),
    update: (id, data) => http.put(`/safety-checks/${id}`, data),
    destroy: (id) => http.delete(`/safety-checks/${id}`),
    upload: (formData) => http.post('/safety-checks/upload', formData, {
        headers: { 'Content-Type': 'multipart/form-data' },
    }),
};
