<?php

namespace Tests\Unit;

use App\Services\Attendance\ReportExportService;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\TestCase;
use Smalot\PdfParser\Parser;

/**
 * XLSX + PDF export generation (spec-gaps G1, PDF §9). The feature tests
 * prove the HTTP endpoints; these unit tests prove the generated files
 * themselves open and parse with real content.
 */
class ReportExportServiceTest extends TestCase
{
    public function test_xlsx_opens_and_contains_headers_and_rows(): void
    {
        $service = new ReportExportService();
        $contents = $service->xlsx(
            ['work_date', 'system_active_seconds', 'system_idle_seconds'],
            [['2026-12-11', 1500, 661], ['2026-12-12', 900, 300]],
            'Activity',
            'Attendance activity 2026-12-11 to 2026-12-12',
        );

        self::assertNotSame('', $contents);
        // XLSX is a ZIP archive: PK header.
        self::assertSame('PK', substr($contents, 0, 2));

        $path = tempnam(sys_get_temp_dir(), 'g1-xlsx-').'.xlsx';
        file_put_contents($path, $contents);
        try {
            $sheet = IOFactory::load($path)->getActiveSheet();
            self::assertSame('Attendance activity 2026-12-11 to 2026-12-12', $sheet->getCell('A1')->getValue());
            self::assertSame('work_date', $sheet->getCell('A3')->getValue());
            self::assertSame('system_active_seconds', $sheet->getCell('B3')->getValue());
            self::assertSame('2026-12-11', $sheet->getCell('A4')->getValue());
            self::assertSame(1500, $sheet->getCell('B4')->getValue());
            self::assertSame(661, $sheet->getCell('C4')->getValue());
            self::assertSame('2026-12-12', $sheet->getCell('A5')->getValue());
        } finally {
            @unlink($path);
        }
    }

    public function test_xlsx_never_turns_a_leading_equals_value_into_a_formula(): void
    {
        $service = new ReportExportService();
        $contents = $service->xlsx(['note'], [['=2+2']], 'Notes', 'Notes');
        $path = tempnam(sys_get_temp_dir(), 'g1-xlsx-').'.xlsx';
        file_put_contents($path, $contents);
        try {
            $cell = IOFactory::load($path)->getActiveSheet()->getCell('A4');
            self::assertSame('=2+2', $cell->getValue());
            self::assertSame('s', $cell->getDataType());
        } finally {
            @unlink($path);
        }
    }

    public function test_pdf_has_a_valid_header_and_parseable_title_and_rows(): void
    {
        $service = new ReportExportService();
        $contents = $service->pdf(
            'Attendance activity 2026-12-11 to 2026-12-11',
            ['work_date', 'system_active_seconds'],
            [['2026-12-11', 1500]],
            'Generated for the G1 export test.',
        );

        self::assertNotSame('', $contents);
        self::assertSame('%PDF-', substr($contents, 0, 5));

        $path = tempnam(sys_get_temp_dir(), 'g1-pdf-').'.pdf';
        file_put_contents($path, $contents);
        try {
            $text = (new Parser())->parseFile($path)->getText();
            self::assertStringContainsString('Attendance activity 2026-12-11', $text);
            self::assertStringContainsString('2026-12-11', $text);
            self::assertStringContainsString('1500', $text);
        } finally {
            @unlink($path);
        }
    }
}
