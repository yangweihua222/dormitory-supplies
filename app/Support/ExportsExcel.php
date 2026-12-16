<?php

namespace App\Support;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Excel 导出公共能力（P3 报表导出）。
 *
 * 用法：控制器 use ExportsExcel 后调用
 *   return $this->xlsxDownload('文件名前缀', ['列1', '列2'], [[$v1, $v2], ...]);
 *
 * 统一口径：所有导出首列自动补「序号」（与报修登记表 PDF 一致），序号列宽 8、其余 18。
 * 首列为「合计」「总计」的汇总行留空不编号，且不占用后续序号（独立计数器）。
 */
trait ExportsExcel
{
    /** 生成并返回 xlsx 下载响应（首列序号 + 表头加粗浅蓝底 + 等宽 18） */
    protected function xlsxDownload(string $prefix, array $headers, array $rows)
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(mb_substr($prefix, 0, 28));

        $headers = array_values($headers);
        array_unshift($headers, '序号');

        foreach ($headers as $i => $h) {
            $sheet->setCellValue($this->colLetter($i + 1).'1', $h);
        }
        $lastCol = $this->colLetter(count($headers));
        $headerStyle = $sheet->getStyle("A1:{$lastCol}1");
        $headerStyle->getFont()->setBold(true);
        $headerStyle->getFill()->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setARGB('FFD9E1F2');

        $seq = 0;
        foreach ($rows as $r => $values) {
            $values = array_values($values);
            $isTotal = in_array($values[0] ?? null, ['合计', '总计'], true);
            if (! $isTotal) {
                $seq++;
            }
            $sheet->setCellValue('A'.($r + 2), $isTotal ? null : $seq);
            foreach ($values as $c => $v) {
                $sheet->setCellValue($this->colLetter($c + 2).($r + 2), $v);
            }
        }

        foreach (range(1, count($headers)) as $c) {
            $sheet->getColumnDimension($this->colLetter($c))->setWidth($c === 1 ? 8 : 18);
        }

        $filename = $prefix.'_'.now()->format('Ymd_His').'.xlsx';
        ob_start();
        (new Xlsx($spreadsheet))->save('php://output');
        $content = ob_get_clean();

        return response($content, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename*=UTF-8''".rawurlencode($filename),
        ]);
    }

    /** 1 → A，27 → AA */
    protected function colLetter(int $n): string
    {
        $s = '';
        while ($n > 0) {
            $m = ($n - 1) % 26;
            $s = chr(65 + $m).$s;
            $n = intdiv($n - $m - 1, 26);
        }

        return $s;
    }
}
