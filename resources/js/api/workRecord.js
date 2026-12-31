import http from './index';

export const workRecordApi = {
    list: (params) => http.get('/work-records', { params }),
    export: (params) => http.get('/work-records/export', { params, responseType: 'blob' }),
    options: () => http.get('/work-records/options'),
    create: (data) => http.post('/work-records', data),
    update: (id, data) => http.put(`/work-records/${id}`, data),
    markRead: (id) => http.post(`/work-records/${id}/read`),
    remove: (id) => http.delete(`/work-records/${id}`),
    upload: (file) => {
        const data = new FormData();
        data.append('file', file);
        return http.post('/work-records/upload', data);
    },
};
