import http from './index';

/** 房间保洁接口（走 menu:room-cleaning 权限） */
export const roomCleaningApi = {
    list: (params) => http.get('/room-cleanings', { params }),
    options: () => http.get('/room-cleanings/options'),
    store: (data) => http.post('/room-cleanings', data),
    update: (id, data) => http.put(`/room-cleanings/${id}`, data),
    destroy: (id) => http.delete(`/room-cleanings/${id}`),
    export: (params) => http.get('/room-cleanings/export', { params, responseType: 'blob' }),
};
