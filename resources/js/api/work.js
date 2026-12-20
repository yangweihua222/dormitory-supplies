import http from './index';

/** 工作管理 Dashboard（需求 §9，只读） */
export const workApi = {
    stats: (year) => http.get('/work/stats', { params: { year } }),
    assessStats: (params) => http.get('/work/assess-stats', { params }),
};
