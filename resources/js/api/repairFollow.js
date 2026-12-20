import http from './index';

/** 维修跟修接口（走 menu:repair-follow 权限） */
export const repairFollowApi = {
    list: (params) => http.get('/repair-follows', { params }),
    options: () => http.get('/repair-follows/options'),
    store: (data) => http.post('/repair-follows', data),
    update: (id, data) => http.put(`/repair-follows/${id}`, data),
    destroy: (id) => http.delete(`/repair-follows/${id}`),
    export: (params) => http.get('/repair-follows/export', { params, responseType: 'blob' }),
};
