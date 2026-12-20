import http from './index';

export const roomCardApi = {
    list: (params) => http.get('/room-cards', { params }),
    // 按学号查在住人（自动带出房间/姓名/联系方式）
    lookupStudent: (studentNo) => http.get('/room-cards/lookup-student', { params: { student_no: studentNo } }),
    store: (data) => http.post('/room-cards', data),
    update: (id, data) => http.put(`/room-cards/${id}`, data),
    destroy: (id) => http.delete(`/room-cards/${id}`),
};
