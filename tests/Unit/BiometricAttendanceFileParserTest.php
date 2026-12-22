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
            'employee_identifier' => 'EMP-42',
            'timestamp' => '2026-11-30 09:15:00',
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

    public function test_xlsx_numeric_excel_date_cells_are_converted_to_timestamps(): void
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

        // Excel serial 46000 = 2025-12-09 00:00:00 (Manager Excel dates).
        $this->assertSame('2025-12-09 00:00:00', $rows[0]['timestamp']);
        $this->assertSame(2, $rows[0]['__file_row_number']);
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

    public function test_manager_excel_clock_in_out_columns_expand_to_a_punch_pair(): void
    {
        $file = $this->uploaded('attendance.csv', "Employee Code,Date,Clock In,Clock Out,Timezone,Record ID\nEEV-003,2026-12-11,09:00,18:00,Asia/Kolkata,DAY-1\n");

        try {
            $rows = (new BiometricAttendanceFileParser)->parse($file);
        } finally {
            @unlink($file->getRealPath());
        }

        $this->assertCount(2, $rows);
        $this->assertSame('EEV-003', $rows[0]['employee_identifier']);
        $this->assertSame('2026-12-11 09:00:00', $rows[0]['timestamp']);
        $this->assertSame('check_in', $rows[0]['event_type']);
        $this->assertSame('DAY-1-CHECK_IN', $rows[0]['source_record_id']);
        $this->assertSame('2026-12-11 18:00:00', $rows[1]['timestamp']);
        $this->assertSame('check_out', $rows[1]['event_type']);
        $this->assertSame('DAY-1-CHECK_OUT', $rows[1]['source_record_id']);
    }


    public function test_easy_timepro_first_last_report_format_is_supported_exactly(): void
    {
        // Synthetic easy TimePro "First & Last Report": 5 title rows,
        // header row 6, 11 columns, DD-MM-YYYY dates, HH:MM punches,
        // leading-zero text ID, and a single-punch row (First = Last).
        $path = $this->workbook([
            'xl/worksheets/sheet1.xml' => $this->worksheetXml([
                ['First & Last Report'],
                ['From November 01 2026 To November 30 2026'],
                [],
                ['Company : Example LLP', '', '', '', '', '', 'Generated On : example'],
                [],
                ['No.', 'Employee ID', 'First Name', 'Department', 'Date', 'Weekday', 'First Punch', 'Last Punch', 'Total Time', 'IN Temp', 'OUT Temp'],
                ['1', '007', 'Synthetic', 'Ops', '02-11-2026', 'Monday', '09:00', '18:00', '09:00', '', ''],
                ['2', '007', 'Synthetic', 'Ops', '03-11-2026', 'Tuesday', '09:05', '09:05', '00:00', '', ''],
                ['3', 'AB12', 'Synthetic', 'Ops', '03-11-2026', 'Tuesday', '09:10', '17:10', '08:00', '', ''],
            ]),
        ]);
        $file = new UploadedFile($path, 'First___Last_Report.xlsx', null, UPLOAD_ERR_OK, true);
        try {
            $rows = (new BiometricAttendanceFileParser)->parse($file);
        } finally {
            @unlink($path);
        }

        $this->assertCount(5, $rows); // 2 + 1 single + 2
        $this->assertSame('007', $rows[0]['employee_identifier']); // leading zeros preserved
        $this->assertSame(7, $rows[0]['__file_row_number']);
        $this->assertSame('2026-11-02 09:00:00', $rows[0]['timestamp']);
        $this->assertSame('check_in', $rows[0]['event_type']);
        $this->assertSame('2026-11-02 18:00:00', $rows[1]['timestamp']);
        $this->assertSame('check_out', $rows[1]['event_type']);
        // Single punch = clock-in only, flagged, no fake clock-out.
        $this->assertSame('2026-11-03 09:05:00', $rows[2]['timestamp']);
        $this->assertSame('check_in', $rows[2]['event_type']);
        $this->assertTrue($rows[2]['__missing_clock_out']);
        $this->assertSame('AB12', $rows[3]['employee_identifier']);
        // Deterministic source ids: re-upload dedupes exactly.
        $this->assertNotEmpty($rows[0]['source_record_id']);
        $this->assertNotSame($rows[0]['source_record_id'], $rows[1]['source_record_id']);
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
