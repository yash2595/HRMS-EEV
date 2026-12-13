<?php

namespace App\Services\Attendance;

use Dompdf\Dompdf;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Real XLSX + PDF report exports (Dec 2026, spec-gaps G1, PDF §9).
 *
 * Sits alongside the existing CSV exports — same rows, same data, only the
 * file format changes. XLSX uses PhpSpreadsheet (phpoffice/phpspreadsheet),
 * PDF uses Dompdf (dompdf/dompdf); both are maintained libraries added to
 * this worktree's composer.json only. Note: PhpSpreadsheet 5.x requires the
 * php-gd extension; the VM has it installed (php8.3-gd) and the production
 * deploy needs it too, or `composer install` will refuse the lockfile.
 *
 * Safety: every string cell is written as an explicit string so a value
 * starting with =, +, - or @ can never become a formula (CSV-injection
 * equivalent in XLSX); PDF output is HTML-escaped.
 */
class ReportExportService
{
    /**
     * @param  list<string>  $headers
     * @param  list<list<int|string|null>>  $rows
     */
    public function xlsx(array $headers, array $rows, string $sheetTitle, string $title): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(mb_substr($sheetTitle, 0, 31));
        $sheet->setCellValue('A1', $title);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);

        $headerRow = 3;
        foreach ($headers as $index => $header) {
            $cell = $sheet->getCell([$index + 1, $headerRow]);
            $cell->setValueExplicit((string) $header, DataType::TYPE_STRING);
            $cell->getStyle()->getFont()->setBold(true);
        }
        $rowNumber = $headerRow + 1;
        foreach ($rows as $row) {
            foreach ($row as $index => $value) {
                $cell = $sheet->getCell([$index + 1, $rowNumber]);
                if (is_int($value) || is_float($value)) {
                    $cell->setValueExplicit($value, DataType::TYPE_NUMERIC);
                } else {
                    $cell->setValueExplicit($value === null ? '' : (string) $value, DataType::TYPE_STRING);
                }
            }
            $rowNumber++;
        }
        foreach (range(1, max(1, count($headers))) as $column) {
            $sheet->getColumnDimensionByColumn($column)->setAutoSize(true);
        }
        $sheet->freezePane('A4');

        $stream = fopen('php://temp', 'r+');
        if (! is_resource($stream)) {
            throw new \RuntimeException('Could not open a temporary stream for the XLSX export.');
        }
        (new Xlsx($spreadsheet))->save($stream);
        rewind($stream);
        $contents = stream_get_contents($stream);
        fclose($stream);
        $spreadsheet->disconnectWorksheets();
        if ($contents === false) {
            throw new \RuntimeException('Could not read the generated XLSX export.');
        }

        return $contents;
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<int|string|null>>  $rows
     */
    public function pdf(string $title, array $headers, array $rows, string $generatedNote): string
    {
        $esc = static fn ($value): string => htmlspecialchars($value === null ? '' : (string) $value, ENT_QUOTES, 'UTF-8');
        $head = implode('', array_map(static fn (string $h): string => '<th>'.$esc($h).'</th>', $headers));
        $body = '';
        foreach ($rows as $row) {
            $body .= '<tr>'.implode('', array_map(static fn ($v): string => '<td>'.$esc($v).'</td>', $row)).'</tr>';
        }
        $html = '<!doctype html><html><head><meta charset="utf-8"><style>'
            .'body{font-family:DejaVu Sans,sans-serif;font-size:10px;color:#111}'
            .'h1{font-size:16px;margin:0 0 4px} p.note{color:#555;margin:0 0 12px}'
            .'table{border-collapse:collapse;width:100%} th,td{border:1px solid #999;padding:4px 6px;text-align:left;vertical-align:top}'
            .'th{background:#eee} td{word-break:break-word}</style></head><body>'
            .'<h1>'.$esc($title).'</h1><p class="note">'.$esc($generatedNote).'</p>'
            .'<table><thead><tr>'.$head.'</tr></thead><tbody>'.$body.'</tbody></table>'
            .'</body></html>';

        $dompdf = new Dompdf();
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        return (string) $dompdf->output();
    }
}
