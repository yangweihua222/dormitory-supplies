import http from './index';

export const accommodationApi = {
    /** 房间维度列表（房间号 / 是否满 / 业务类型） */
    list: (params) => http.get('/accommodations', { params }),
    /** 按人列表（住宿管理主视图：tab=待办/已办结 + 姓名学号搜索） */
    people: (params) => http.get('/accommodations/people', { params }),
    /** 单人详情（xlsx 全字段 + 表单字段） */
    show: (id) => http.get(`/accommodations/${id}`),
    /** 房间详情：当前在住学生 */
    detail: (roomId) => http.get(`/accommodations/rooms/${roomId}/detail`),
    /** 房间历史：住过的学生 */
    history: (roomId) => http.get(`/accommodations/rooms/${roomId}/history`),
    store: (data) => http.post('/accommodations', data),
    update: (id, data) => http.put(`/accommodations/${id}`, data),
    destroy: (id) => http.delete(`/accommodations/${id}`),
    /** 调宿：换到新房间（去掉原房间号） */
    transfer: (id, data) => http.post(`/accommodations/${id}/transfer`, data),
    /** 退宿：退宿时间 + 门禁是否取消 */
    checkout: (id, data) => http.post(`/accommodations/${id}/checkout`, data),
    handover: (id) => http.post(`/accommodations/${id}/handover`),
    /** 导入住宿人 xlsx（FormData: file） */
    import: (formData) => http.post('/accommodations/import', formData, { headers: { 'Content-Type': 'multipart/form-data' }, timeout: 120000 }),
    template: () => http.get('/accommodations/template', { responseType: 'blob' }),
    export: (params) => http.get('/accommodations/export', { params, responseType: 'blob', timeout: 60000 }),
};
