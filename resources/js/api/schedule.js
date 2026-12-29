import http from './index';

export const scheduleApi = {
    list: (params) => http.get('/schedules', { params }),
    export: (params) => http.get('/schedules/export', { params, responseType: 'blob', timeout: 60000 }),
    create: (data) => http.post('/schedules', data),
    update: (id, data) => http.put(`/schedules/${id}`, data),
    destroy: (id) => http.delete(`/schedules/${id}`),
    batch: (data) => http.post('/schedules/batch', data),
    calendar: (params) => http.get('/schedules/calendar', { params }),
    template: () => http.get('/schedules/template', { responseType: 'blob', timeout: 60000 }),
    importExcel: (formData) => http.post('/schedules/import', formData, { timeout: 60000 }),
    autoRules: () => http.get('/auto-schedule-rules'),
    createAutoRule: (data) => http.post('/auto-schedule-rules', data),
    updateAutoRule: (id, data) => http.put(`/auto-schedule-rules/${id}`, data),
    deleteAutoRule: (id) => http.delete(`/auto-schedule-rules/${id}`),
    generateAutoRule: (id, data) => http.post(`/auto-schedule-rules/${id}/generate`, data, { timeout: 120000 }),
};
