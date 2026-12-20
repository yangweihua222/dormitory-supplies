import http from './index';

export const lostFoundApi = {
    list: (params) => http.get('/lost-founds', { params }),
    options: () => http.get('/lost-founds/options'),
    store: (data) => http.post('/lost-founds', data),
    update: (id, data) => http.put(`/lost-founds/${id}`, data),
    destroy: (id) => http.delete(`/lost-founds/${id}`),
    export: (params) => http.get('/lost-founds/export', { params, responseType: 'blob' }),
    upload: (data) => http.post('/lost-founds/upload', data),
};
