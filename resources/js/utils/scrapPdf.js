import html2canvas from 'html2canvas';
import { jsPDF } from 'jspdf';

/**
 * 资产报废审批表 PDF 导出（纯前端，服务器零依赖）。
 *
 * 版式与文件4 打印版一致：表头信息 + 8 列明细 + 签字区 + 说明文字。
 * 与 utils/repairPdf.js 同套写法：中文用 html2canvas 截图渲染（走浏览器系统字体），
 * 不依赖 jsPDF 中文字体嵌入；A4 横向、超长自动分页、pdf.save 直接下载。
 * 全部样式走 inline style，避免离屏 DOM 里的 <style> 污染主页面。
 */

const CONDITIONS = [
    '1、超过使用年限、结构陈旧、精度低劣、耗能较大又无法改装利用价值的。',
    '2、已达不到技术安全要求，存在安全隐患。',
    '3、虽能使用，但已属于国家规定淘汰产品。',
    '4、确已丧失效能且无法修复或修复费用过高。',
];

const CELL = 'border:1px solid #000;padding:5px 6px;text-align:center;vertical-align:middle;word-break:break-all;line-height:1.5;';

function esc(v) {
    if (v == null || v === '') return '';
    return String(v).replace(/[&<>]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;' }[c]));
}

/** 构造审批表 HTML 片段（不含 html/head/body，样式全部 inline） */
function buildHtml(s, reasonLabel) {
    const items = s.items || [];
    const rowsHtml = items.map((it, i) => `
      <tr>
        <td style="${CELL}">${i + 1}</td><td style="${CELL}">${esc(it.asset_no)}</td>
        <td style="${CELL}">${esc(it.device_name)}</td><td style="${CELL}">${esc(it.spec_model)}</td>
        <td style="${CELL}">${esc(it.unit_price)}</td><td style="${CELL}">${esc(it.purchase_date)}</td>
        <td style="${CELL}">${esc(reasonLabel(it.scrap_reason))}</td><td style="${CELL}">${esc(it.location)}</td>
      </tr>`).join('');
    const signCell = (a, b) => `<td style="${CELL}height:56px;vertical-align:bottom">${esc(a)}<br>${esc(b)}</td>`;

    return `
      <div style="text-align:center;font-size:20px;margin:0 0 16px;font-weight:400">资产报废审批表</div>
      <table style="border-collapse:collapse;width:100%;font-size:13px"><tr>
        <td style="text-align:left;border:none;padding:4px 6px">填表单位：${esc(s.form_unit)}</td>
        <td style="text-align:left;border:none;padding:4px 6px">申请人：${esc(s.applicant)}</td>
        <td style="text-align:left;border:none;padding:4px 6px">电话：${esc(s.phone)}</td>
        <td style="text-align:left;border:none;padding:4px 6px">日期：${esc(s.apply_date)}</td>
      </tr></table>
      <table style="border-collapse:collapse;width:100%;font-size:13px">
        <thead><tr>
          <th style="${CELL}">序号</th><th style="${CELL}">资产编号</th><th style="${CELL}">设备名称</th>
          <th style="${CELL}">规格型号</th><th style="${CELL}">单价</th><th style="${CELL}">购置年月</th>
          <th style="${CELL}">报废原因</th><th style="${CELL}">存放地点</th>
        </tr></thead>
        <tbody>${rowsHtml}<tr><td colspan="4" style="${CELL}">价格合计</td><td colspan="4" style="${CELL}">${esc(s.total_price)}</td></tr></tbody>
      </table>
      <table style="border-collapse:collapse;width:100%;font-size:13px"><tr>
        <td style="${CELL}">申请人</td><td style="${CELL}">申请单位负责人</td><td style="${CELL}">二级资产管理单位意见</td>
        <td style="${CELL}">技术物资保障中心</td><td style="${CELL}">国资处负责人</td><td style="${CELL}">接收人</td>
      </tr><tr>
        ${signCell(s.signer_applicant, s.date_applicant)}
        ${signCell(s.signer_unit_head, s.date_unit_head)}
        ${signCell(s.signer_second_unit, s.date_second_unit)}
        ${signCell(s.signer_logistics, s.date_logistics)}
        ${signCell(s.signer_asset_office, s.date_asset_office)}
        ${signCell(s.signer_receiver, s.date_receiver)}
      </tr></table>
      <div style="margin-top:12px;font-size:12px;line-height:1.7">
        <div>符合以下条件者方可申请报废：<br>${CONDITIONS.join('<br>')}</div>
        <div style="margin-top:8px">填表说明：本表一式贰份，一份交国有资产与实验室管理处做帐务处理，一份由原使用单位留存备查。本表所列表行数如果不够，请自行填加。</div>
      </div>`;
}

/**
 * 生成并下载 PDF（点一次即触发下载，不再弹打印预览与另存为对话框）。
 * @param {object} s 审批单详情（GET /api/scrap-applications/{id} 的 data）
 * @param {(code:string)=>string} reasonLabel 报废原因 code → 中文标签
 * @param {string} filename 文件名（不含扩展名）
 */
export async function exportScrapFormPdf(s, reasonLabel = (c) => c || '', filename = '资产报废审批表') {
    const wrap = document.createElement('div');
    wrap.style.cssText = 'position:fixed;left:-10000px;top:0;background:#fff;padding:24px;box-sizing:border-box;width:1000px;font-family:"SimSun","宋体",serif;color:#000;';
    wrap.innerHTML = buildHtml(s, reasonLabel);
    document.body.appendChild(wrap);
    try {
        const canvas = await html2canvas(wrap, { scale: 2, backgroundColor: '#ffffff', useCORS: true });
        const imgData = canvas.toDataURL('image/png');

        const pdf = new jsPDF({ orientation: 'landscape', unit: 'mm', format: 'a4' });
        const pageW = pdf.internal.pageSize.getWidth();   // 297
        const pageH = pdf.internal.pageSize.getHeight();  // 210
        const margin = 10;
        const drawW = pageW - margin * 2;                 // 277
        const imgH = canvas.height * drawW / canvas.width;
        const pageContentH = pageH - margin * 2;          // 190

        let remaining = imgH;
        let y = margin;
        while (remaining > 0) {
            pdf.addImage(imgData, 'PNG', margin, y, drawW, imgH);
            remaining -= pageContentH;
            if (remaining > 0) {
                pdf.addPage();
                y -= pageContentH; // 后续页把整图上移，露出下一段
            }
        }

        pdf.save(`${filename}.pdf`);
    } finally {
        document.body.removeChild(wrap);
    }
}
