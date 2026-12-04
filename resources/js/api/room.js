import http from './index';

/** 触发浏览器下载 blob 响应 */
function downloadBlob(res, fallbackName) {
    const disposition = res.headers?.['content-disposition'] || '';
    let name = fallbackName;
    const m = disposition.match(/filename\*=UTF-8''([^;]+)/);
    if (m) { try { name = decodeURIComponent(m[1]); } catch { /* keep fallback */ } }
    const blob = res.data instanceof Blob ? res.data : new Blob([res.data]);
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = name;
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    URL.revokeObjectURL(url);
}

export const roomApi = {
    list: (params) => http.get('/rooms', { params }),
    grid: (params) => http.get('/rooms/grid', { params }),
    beds: (id) => http.get(`/rooms/${id}/beds`),
    all: (params) => http.get('/rooms/all', { params }),
    options: () => http.get('/rooms/options'),
    store: (data) => http.post('/rooms', data),
    update: (id, data) => http.put(`/rooms/${id}`, data),
    destroy: (id) => http.delete(`/rooms/${id}`),
    /** 导入房源 xlsx（FormData: file） */
    import: (formData) => http.post('/rooms/import', formData, { headers: { 'Content-Type': 'multipart/form-data' }, timeout: 120000 }),
    /** 模板下载/导出：返回原始响应，由调用方 downloadBlob */
    template: () => http.get('/rooms/template', { responseType: 'blob' }),
    export: (params) => http.get('/rooms/export', { params, responseType: 'blob', timeout: 60000 }),
    downloadBlob,
};
