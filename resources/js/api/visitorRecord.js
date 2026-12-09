import http from './index';

export const visitorRecordApi = {
    list: (params) => http.get('/visitor-records', { params }),
    export: (params) => http.get('/visitor-records/export', { params, responseType: 'blob' }),
    create: (data) => http.post('/visitor-records', data),
    update: (id, data) => http.put(`/visitor-records/${id}`, data),
    remove: (id) => http.delete(`/visitor-records/${id}`),
};
