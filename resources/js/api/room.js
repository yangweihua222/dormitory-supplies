import http from './index';

export const roomApi = {
    list: (params) => http.get('/rooms', { params }),
    all: (params) => http.get('/rooms/all', { params }),
    options: () => http.get('/rooms/options'),
    store: (data) => http.post('/rooms', data),
    update: (id, data) => http.put(`/rooms/${id}`, data),
    destroy: (id) => http.delete(`/rooms/${id}`),
};
