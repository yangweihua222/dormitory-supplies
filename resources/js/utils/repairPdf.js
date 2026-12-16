import html2canvas from 'html2canvas';
import { jsPDF } from 'jspdf';

/**
 * 报修登记表单 PDF 导出（纯前端，服务器零依赖）。
 *
 * 甲方要求：导出的表格按「国际学生公寓报修登记表」表单样式呈现，
 * 表头 + 全边框 + 8 列（首列序号），A4 横向可直接打印 / 另存 PDF。
 *
 * 中文用 html2canvas 截图渲染（走浏览器系统字体），不依赖 jsPDF 字体嵌入。
 */
const HEADERS = ['序号', '报修日期', '报修地点', '报修类别', '报修项目', '报修内容', '是否同意代修', '报修人联系方式'];
const COL_WIDTHS = [50, 92, 112, 82, 132, 250, 96, 136]; // px，合计 950

/** 构造离屏表单 DOM */
function buildForm(rows) {
    const wrap = document.createElement('div');
    wrap.style.cssText = 'position:fixed;left:-10000px;top:0;background:#fff;padding:24px;box-sizing:border-box;width:1000px;font-family:"Microsoft YaHei","SimSun",sans-serif;';

    const title = document.createElement('div');
    title.textContent = '国际学生公寓报修登记表';
    title.style.cssText = 'text-align:center;font-size:22px;font-weight:700;color:#000;margin:0 0 18px;letter-spacing:2px;';
    wrap.appendChild(title);

    const table = document.createElement('table');
    table.style.cssText = 'border-collapse:collapse;width:950px;table-layout:fixed;font-size:13px;color:#000;';

    const colgroup = document.createElement('colgroup');
    COL_WIDTHS.forEach((w) => {
        const col = document.createElement('col');
        col.style.width = `${w}px`;
        colgroup.appendChild(col);
    });
    table.appendChild(colgroup);

    const cellStyle = 'border:1px solid #000;padding:8px 6px;text-align:center;vertical-align:middle;word-break:break-all;line-height:1.5;';

    const thead = document.createElement('thead');
    const htr = document.createElement('tr');
    HEADERS.forEach((h) => {
        const th = document.createElement('th');
        th.textContent = h;
        th.style.cssText = `${cellStyle}font-weight:700;background:#f2f2f2;`;
        htr.appendChild(th);
    });
    thead.appendChild(htr);
    table.appendChild(thead);

    const tbody = document.createElement('tbody');
    if (!rows.length) {
        const tr = document.createElement('tr');
        const td = document.createElement('td');
        td.textContent = '暂无报修记录';
        td.colSpan = HEADERS.length;
        td.style.cssText = `${cellStyle}height:60px;color:#666;`;
        tr.appendChild(td);
        tbody.appendChild(tr);
    } else {
        rows.forEach((r, rowIdx) => {
            const tr = document.createElement('tr');
            [rowIdx + 1, r.report_date, r.location, r.category, r.sub_category, r.description, r.agree, r.contact]
                .forEach((v, i) => {
                    const td = document.createElement('td');
                    td.textContent = v ?? '';
                    // 报修内容左对齐更好读，其余居中
                    td.style.cssText = `${cellStyle}text-align:${i === 5 ? 'left' : 'center'};`;
                    tr.appendChild(td);
                });
            tbody.appendChild(tr);
        });
    }
    table.appendChild(tbody);
    wrap.appendChild(table);

    return wrap;
}

/**
 * 生成并下载 PDF。
 * @param {Array} rows 数据行（report_date/location/category/sub_category/description/agree/contact；序号由前端按行序生成）
 * @param {string} filename 文件名（不含扩展名）
 */
export async function exportRepairFormPdf(rows, filename = '国际学生公寓报修登记表') {
    const wrap = buildForm(rows);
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
        let y = margin; // 第一页图片顶部对齐上边距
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
