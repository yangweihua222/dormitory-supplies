import http from './index';

/** 住宿流水只读查询（房源管理「调宿历史」） */
export const accommodationFlowApi = {
    transfers: (params) => http.get('/accommodation-flows/transfers', { params }),
    transfersExport: (params) => http.get('/accommodation-flows/transfers/export', { params, responseType: 'blob', timeout: 60000 }),
};
