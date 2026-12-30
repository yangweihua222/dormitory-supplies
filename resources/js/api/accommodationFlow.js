import http from './index';

/** 住宿历史只读查询（房源管理「住宿历史」） */
export const accommodationFlowApi = {
    index: (params) => http.get('/accommodation-flows', { params }),
    export: (params) => http.get('/accommodation-flows/export', { params, responseType: 'blob', timeout: 60000 }),
    transfers: (params) => http.get('/accommodation-flows/transfers', { params }),
    transfersExport: (params) => http.get('/accommodation-flows/transfers/export', { params, responseType: 'blob', timeout: 60000 }),
};
