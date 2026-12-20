import http from './index';

export const roomCardApi = {
    list: (params) => http.get('/room-cards', { params }),
    // 按学号查在住人（自动带出房间/姓名/联系方式）
    lookupStudent: (studentNo) => http.get('/room-cards/lookup-student', { params: { student_no: studentNo } }),
    // 学号模糊联想（输入即下拉候选，选中带出）
    lookupStudents: (keyword) => http.get('/room-cards/lookup-students', { params: { keyword } }),
    store: (data) => http.post('/room-cards', data),
    update: (id, data) => http.put(`/room-cards/${id}`, data),
    destroy: (id) => http.delete(`/room-cards/${id}`),
};
