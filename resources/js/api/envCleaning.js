import http from './index';

export const envCleaningApi = {
    list: (params) => http.get('/env-cleanings', { params }),
    options: () => http.get('/env-cleanings/options'),
    store: (data) => http.post('/env-cleanings', data),
    update: (id, data) => http.put(`/env-cleanings/${id}`, data),
    destroy: (id) => http.delete(`/env-cleanings/${id}`),
    export: (params) => http.get('/env-cleanings/export', { params, responseType: 'blob' }),
};
