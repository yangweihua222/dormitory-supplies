import http from './index';

export const attendanceApi = {
    list: (params) => http.get('/attendance', { params }),
    stats: (params) => http.get('/attendance/stats', { params }),
    export: (params) => http.get('/attendance/export', { params, responseType: 'blob', timeout: 60000 }),
    /** 提交补卡申请 */
    makeupStore: (data) => http.post('/attendance/makeup', data),
    /** 补卡审批：decision = approve | reject */
    makeupDecide: (id, data) => http.post(`/attendance/makeup/${id}/decide`, data),
};
