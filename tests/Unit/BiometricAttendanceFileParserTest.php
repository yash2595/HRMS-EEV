<?php

namespace Tests\Unit;

use App\Services\Biometrics\BiometricAttendanceFileParser;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use ZipArchive;

class BiometricAttendanceFileParserTest extends TestCase
{
    public function test_csv_headers_are_mapped_and_source_row_numbers_are_preserved(): void
    {
        $file = $this->uploaded('attendance.csv', "timestamp,employee_identifier,timezone\n2026-11-30 09:15:00,EMP-42,Asia/Kolkata\n");

        try {
            $rows = (new BiometricAttendanceFileParser)->parse($file);
        } finally {
            @unlink($file->getRealPath());
        }

        $this->assertSame([
            '__file_row_number' => 2,
            'timestamp' => '2026-11-30 09:15:00',
            'employee_identifier' => 'EMP-42',
            'timezone' => 'Asia/Kolkata',
        ], $rows[0]);
    }

    public function test_csv_rejects_unknown_or_duplicate_headers(): void
    {
        $file = $this->uploaded('attendance.csv', "employee_identifier,employee_identifier,timestamp\nEMP-1,EMP-1,2026-11-30 09:15:00\n");

        try {
            $this->expectException(ValidationException::class);
            (new BiometricAttendanceFileParser)->parse($file);
        } finally {
            @unlink($file->getRealPath());
        }
    }

    public function test_xlsx_accepts_text_cells_and_rejects_numeric_timestamp_cells(): void
    {
        $path = $this->workbook([
            'xl/worksheets/sheet1.xml' => $this->worksheetXml([
                ['employee_identifier', 'timestamp'],
                ['EMP-42', 46000],
            ]),
        ]);
        $file = new UploadedFile($path, 'attendance.xlsx', null, UPLOAD_ERR_OK, true);

        try {
            $rows = (new BiometricAttendanceFileParser)->parse($file);
        } finally {
            @unlink($path);
        }

        $this->assertSame('text_only_cells_required', $rows[0]['__file_error']);
        $this->assertSame(2, $rows[0]['__file_row_number']);
        $this->assertArrayNotHasKey('timestamp', $rows[0]);
    }

    public function test_xlsx_text_only_rows_are_mapped_to_the_shared_ingestion_contract(): void
    {
        $path = $this->workbook([
            'xl/worksheets/sheet1.xml' => $this->worksheetXml([
                ['employee_identifier', 'timestamp', 'timezone', 'event_type', 'source_record_id'],
                ['EMP-42', '2026-11-30 09:15:00', 'Asia/Kolkata', '0', 'XLSX-REC-1'],
            ]),
        ]);
        $file = new UploadedFile($path, 'attendance.xlsx', null, UPLOAD_ERR_OK, true);

        try {
            $rows = (new BiometricAttendanceFileParser)->parse($file);
        } finally {
            @unlink($path);
        }

        $this->assertSame([
            '__file_row_number' => 2,
            'employee_identifier' => 'EMP-42',
            'timestamp' => '2026-11-30 09:15:00',
            'timezone' => 'Asia/Kolkata',
            'event_type' => '0',
            'source_record_id' => 'XLSX-REC-1',
        ], $rows[0]);
    }

    public function test_xlsx_formula_cells_are_rejected_without_returning_cached_values(): void
    {
        $worksheet = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            .'<row r="1"><c r="A1" t="inlineStr"><is><t>employee_identifier</t></is></c><c r="B1" t="inlineStr"><is><t>timestamp</t></is></c></row>'
            .'<row r="2"><c r="A2" t="inlineStr"><is><t>EMP-42</t></is></c><c r="B2"><f>NOW()</f><v>2026-11-30 09:15:00</v></c></row>'
            .'</sheetData></worksheet>';
        $path = $this->workbook(['xl/worksheets/sheet1.xml' => $worksheet]);
        $file = new UploadedFile($path, 'attendance.xlsx', null, UPLOAD_ERR_OK, true);

        try {
            $rows = (new BiometricAttendanceFileParser)->parse($file);
        } finally {
            @unlink($path);
        }

        $this->assertSame('formula_cell_not_supported', $rows[0]['__file_error']);
        $this->assertArrayNotHasKey('timestamp', $rows[0]);
    }

    private function uploaded(string $name, string $contents): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'bio-csv-');
        file_put_contents($path, $contents);

        return new UploadedFile($path, $name, null, UPLOAD_ERR_OK, true);
    }

    /** @param array<string, string> $extraParts */
    private function workbook(array $extraParts): string
    {
        $path = tempnam(sys_get_temp_dir(), 'bio-xlsx-');
        $zip = new ZipArchive;
        $this->assertSame(true, $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Attendance" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        foreach ($extraParts as $name => $contents) {
            $zip->addFromString($name, $contents);
        }
        $zip->close();

        return $path;
    }

    /** @param list<list<string|int>> $rows */
    private function worksheetXml(array $rows): string
    {
        $xml = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        foreach ($rows as $rowIndex => $row) {
            $excelRow = $rowIndex + 1;
            $xml .= '<row r="'.$excelRow.'">';
            foreach ($row as $columnIndex => $value) {
                $column = chr(65 + $columnIndex);
                $reference = $column.$excelRow;
                if (is_int($value)) {
                    $xml .= '<c r="'.$reference.'" t="n"><v>'.$value.'</v></c>';
                } else {
                    $xml .= '<c r="'.$reference.'" t="inlineStr"><is><t>'.htmlspecialchars($value, ENT_XML1).'</t></is></c>';
                }
            }
            $xml .= '</row>';
        }
        $xml .= '</sheetData></worksheet>';

        return $xml;
    }
}
