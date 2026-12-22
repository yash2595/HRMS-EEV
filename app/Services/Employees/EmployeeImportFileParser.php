<?php

namespace App\Services\Employees;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use SimpleXMLElement;
use ZipArchive;

class EmployeeImportFileParser
{
    private const HEADERS = [
        'full_name', 'easy_timepro_id', 'official_email', 'mobile_number', 'department_id', 'designation_id',
        'office_id', 'reporting_manager_employee_id', 'team_id', 'joining_date',
        'pre_onboarding_date', 'employment_type',
    ];

    private const MAX_BYTES = 5_242_880;

    private const MAX_ROWS = 500;

    private const MAX_SCAN_ROWS = 10_000;

    /** @return list<array{row_number:int,data:array<string,?string>}> */
    public function parseUpload(UploadedFile $file): array
    {
        if (! $file->isValid() || $file->getSize() === false || $file->getSize() > self::MAX_BYTES) {
            throw ValidationException::withMessages(['file' => 'Use a valid CSV or XLSX file up to 5 MB.']);
        }

        return $this->parsePath($file->getRealPath(), strtolower($file->getClientOriginalExtension()));
    }

    /** @return list<array{row_number:int,data:array<string,?string>}> */
    public function parsePath(string|false $path, string $extension): array
    {
        if (! is_string($path) || ! is_file($path) || filesize($path) > self::MAX_BYTES) {
            throw ValidationException::withMessages(['file' => 'The stored import file is unavailable or exceeds 5 MB.']);
        }
        $rows = match ($extension) {
            'csv' => $this->csv($path),
            'xlsx' => $this->xlsx($path),
            default => throw ValidationException::withMessages(['file' => 'Only CSV and XLSX files are supported.']),
        };
        if ($rows === []) {
            throw ValidationException::withMessages(['file' => 'The file contains no employee rows.']);
        }

        return $rows;
    }

    /** @return list<array{row_number:int,data:array<string,?string>}> */
    private function csv(string $path): array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw ValidationException::withMessages(['file' => 'The CSV file could not be read.']);
        }
        try {
            $header = fgetcsv($handle, null, ',', '"', '');
            if (! is_array($header)) {
                throw ValidationException::withMessages(['file' => 'The CSV file must start with the approved header row.']);
            }
            if (isset($header[0])) {
                $header[0] = preg_replace('/\A\xEF\xBB\xBF/', '', (string) $header[0]) ?? $header[0];
            }
            $map = $this->headerMap($header);
            $rows = [];
            $line = 1;
            while (($cells = fgetcsv($handle, null, ',', '"', '')) !== false) {
                $line++;
                if ($line > self::MAX_SCAN_ROWS) {
                    throw ValidationException::withMessages(['file' => 'The file exceeds the supported scan limit.']);
                }
                if ($this->emptyRow($cells)) {
                    continue;
                }
                if (count($rows) >= self::MAX_ROWS) {
                    throw ValidationException::withMessages(['file' => 'The file exceeds the 500 employee row limit.']);
                }
                if (count($cells) !== count($header)) {
                    throw ValidationException::withMessages(['file' => 'A CSV row has a different number of columns than its header.']);
                }
                foreach ($cells as $cell) {
                    if (! mb_check_encoding((string) $cell, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', (string) $cell) === 1) {
                        throw ValidationException::withMessages(['file' => 'The CSV contains invalid text encoding or control characters.']);
                    }
                }
                $rows[] = ['row_number' => $line, 'data' => $this->map($map, $cells)];
            }

            return $rows;
        } finally {
            fclose($handle);
        }
    }

    /** @return list<array{row_number:int,data:array<string,?string>}> */
    private function xlsx(string $path): array
    {
        if (file_get_contents($path, false, null, 0, 4) !== "PK\x03\x04" || ! class_exists(ZipArchive::class)) {
            throw ValidationException::withMessages(['file' => 'The XLSX file is not a supported workbook.']);
        }
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw ValidationException::withMessages(['file' => 'The XLSX file is not a valid workbook.']);
        }
        try {
            if ($zip->numFiles < 3 || $zip->numFiles > 128) {
                throw ValidationException::withMessages(['file' => 'The workbook has an unsupported number of parts.']);
            }
            $expanded = 0;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $entry = $zip->statIndex($index);
                $name = is_array($entry) ? (string) ($entry['name'] ?? '') : '';
                $size = is_array($entry) ? (int) ($entry['size'] ?? 0) : 0;
                if ($name === '' || str_starts_with($name, '/') || str_contains($name, '\\')
                    || in_array('..', explode('/', $name), true)
                    || preg_match('/(?:vbaProject|externalLinks|connections\.xml)/i', $name) === 1
                    || $size > 8_388_608 || ($expanded += $size) > 33_554_432) {
                    throw ValidationException::withMessages(['file' => 'The workbook contains an unsafe or oversized part.']);
                }
                if (str_ends_with($name, '.rels')) {
                    $relationships = $zip->getFromIndex($index);
                    if (! is_string($relationships) || preg_match('/TargetMode\s*=\s*["\']External["\']/i', $relationships) === 1) {
                        throw ValidationException::withMessages(['file' => 'External workbook links are not supported.']);
                    }
                }
            }
            if ($expanded > max(1, filesize($path)) * 200) {
                throw ValidationException::withMessages(['file' => 'The workbook compression ratio exceeds the supported limit.']);
            }
            $types = $this->xmlPart($zip, '[Content_Types].xml');
            if (preg_match('/macroEnabled|vbaProject/i', $types) === 1) {
                throw ValidationException::withMessages(['file' => 'Macro-enabled workbooks are not supported.']);
            }
            $workbook = $this->xml($this->xmlPart($zip, 'xl/workbook.xml'));
            if (count($workbook->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main')->sheets->sheet) !== 1) {
                throw ValidationException::withMessages(['file' => 'The workbook must contain exactly one worksheet.']);
            }
            $sheet = $this->xml($this->xmlPart($zip, 'xl/worksheets/sheet1.xml'));
            $shared = $zip->locateName('xl/sharedStrings.xml') === false
                ? [] : $this->sharedStrings($this->xmlPart($zip, 'xl/sharedStrings.xml'));
            $sheetRows = $sheet->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main')->sheetData->row;
            if (count($sheetRows) === 0) {
                throw ValidationException::withMessages(['file' => 'The workbook must contain a header row.']);
            }
            $headerCells = $this->xlsxCells($sheetRows[0], $shared);
            $header = [];
            for ($i = 0; $i < count(self::HEADERS); $i++) {
                $header[] = (string) ($headerCells[$i] ?? '');
            }
            $map = $this->headerMap($header);
            $rows = [];
            foreach (array_slice(iterator_to_array($sheetRows), 1) as $offset => $row) {
                $rowNumber = filter_var((string) $row->attributes()['r'], FILTER_VALIDATE_INT);
                $rowNumber = $rowNumber === false ? $offset + 2 : (int) $rowNumber;
                if ($rowNumber > self::MAX_SCAN_ROWS) {
                    throw ValidationException::withMessages(['file' => 'The workbook exceeds the supported scan limit.']);
                }
                $cells = $this->xlsxCells($row, $shared);
                if ($this->emptyRow($cells)) {
                    continue;
                }
                if (count($rows) >= self::MAX_ROWS) {
                    throw ValidationException::withMessages(['file' => 'The workbook exceeds the 500 employee row limit.']);
                }
                $rows[] = ['row_number' => $rowNumber, 'data' => $this->map($map, $cells)];
            }

            return $rows;
        } finally {
            $zip->close();
        }
    }

    private function xmlPart(ZipArchive $zip, string $name): string
    {
        $contents = $zip->getFromName($name);
        if (! is_string($contents) || strlen($contents) > 8_388_608
            || preg_match('/<!DOCTYPE|<!ENTITY/i', $contents) === 1) {
            throw ValidationException::withMessages(['file' => 'The workbook contains an invalid XML part.']);
        }

        return $contents;
    }

    private function xml(string $contents): SimpleXMLElement
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($contents, SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOBLANKS);
            if ($xml === false) {
                throw ValidationException::withMessages(['file' => 'The workbook contains malformed XML.']);
            }

            return $xml;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** @return list<string> */
    private function sharedStrings(string $contents): array
    {
        $values = [];
        foreach ($this->xml($contents)->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main')->si as $item) {
            $text = '';
            foreach ($item->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main') as $part) {
                if (in_array($part->getName(), ['t', 'r'], true)) {
                    $text .= $part->getName() === 't' ? (string) $part : (string) $part->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main')->t;
                }
            }
            $values[] = $text;
        }

        return $values;
    }

    /** @return array<int,string> */
    private function xlsxCells(SimpleXMLElement $row, array $shared): array
    {
        $values = [];
        foreach ($row->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main')->c as $cell) {
            $attributes = $cell->attributes();
            if (preg_match('/\A([A-Z]{1,2})[0-9]+\z/', strtoupper((string) $attributes['r']), $match) !== 1) {
                throw ValidationException::withMessages(['file' => 'The workbook contains an invalid cell reference.']);
            }
            $column = $this->columnNumber($match[1]);
            if ($column > count(self::HEADERS)) {
                throw ValidationException::withMessages(['file' => 'The workbook contains unexpected columns.']);
            }
            $parts = $cell->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            if (count($parts->f) > 0) {
                throw ValidationException::withMessages(['file' => 'Formula cells are not supported.']);
            }
            $value = (string) ($parts->v ?? '');
            if ((string) $attributes['t'] === 's') {
                $value = $shared[(int) $value] ?? '';
            } elseif ((string) $attributes['t'] === 'inlineStr') {
                $value = (string) $parts->is->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main')->t;
            }
            $values[$column - 1] = $value;
        }

        return $values;
    }

    private function columnNumber(string $letters): int
    {
        $number = 0;
        foreach (str_split($letters) as $letter) {
            $number = ($number * 26) + ord($letter) - 64;
        }

        return $number;
    }

    private function headerMap(array $header): array
    {
        $normalized = array_map(static fn ($value): string => trim((string) $value), $header);
        if (count($normalized) !== count(self::HEADERS) || count(array_unique($normalized)) !== count(self::HEADERS)
            || array_diff(self::HEADERS, $normalized) !== [] || array_diff($normalized, self::HEADERS) !== []) {
            throw ValidationException::withMessages(['file' => 'Use the exact employee import headers from the API template.']);
        }

        return array_flip($normalized);
    }

    private function map(array $map, array $cells): array
    {
        $data = [];
        foreach (self::HEADERS as $header) {
            $value = trim((string) ($cells[$map[$header]] ?? ''));
            if ($value !== '' && $header !== 'mobile_number' && preg_match('/\A[\s]*[=+\-@]/u', $value) === 1) {
                throw ValidationException::withMessages(['file' => 'Formula-like text is not supported in employee imports.']);
            }
            $data[$header] = $value === '' ? null : $value;
        }
        foreach (['office_id', 'team_id'] as $nullableId) {
            $data[$nullableId] ??= null;
        }

        return $data;
    }

    private function emptyRow(array $cells): bool
    {
        foreach ($cells as $cell) {
            if (trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }
}
