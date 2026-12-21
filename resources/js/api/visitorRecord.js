import http from './index';

export const visitorRecordApi = {
    list: (params) => http.get('/visitor-records', { params }),
    export: (params) => http.get('/visitor-records/export', { params, responseType: 'blob' }),
    ocr: (file) => { const fd = new FormData(); fd.append('file', file); return http.post('/visitor-records/ocr', fd); },
    upload: (file) => { const fd = new FormData(); fd.append('file', file); return http.post('/visitor-records/upload', fd); },
    imageUrl: (name) => `/api/visitor-records/image?name=${encodeURIComponent(name)}`,
    create: (data) => http.post('/visitor-records', data),
    update: (id, data) => http.put(`/visitor-records/${id}`, data),
    remove: (id) => http.delete(`/visitor-records/${id}`),
};
