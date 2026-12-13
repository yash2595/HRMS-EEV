<?php

namespace App\Services\Biometrics;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use SimpleXMLElement;
use ZipArchive;

class BiometricAttendanceFileParser
{
    private const MAX_FILE_BYTES = 5_242_880;

    private const MAX_UNCOMPRESSED_BYTES = 33_554_432;

    private const MAX_ROWS = 500;

    private const MAX_SCANNED_ROWS = 10_000;

    private const MAX_COLUMNS = 5;

    private const HEADERS = ['employee_identifier', 'timestamp', 'timezone', 'event_type', 'source_record_id'];

    private const MAIN_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const DOCUMENT_REL_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const PACKAGE_REL_NS = 'http://schemas.openxmlformats.org/package/2006/relationships';

    /** @return list<array<string, mixed>> */
    public function parse(UploadedFile $file): array
    {
        if (! $file->isValid() || $file->getSize() === false || $file->getSize() > self::MAX_FILE_BYTES) {
            throw ValidationException::withMessages(['file' => 'The attendance file is invalid or exceeds the 5 MB size limit.']);
        }

        $extension = strtolower($file->getClientOriginalExtension());
        $rows = match ($extension) {
            'csv' => $this->parseCsv($file->getRealPath()),
            'xlsx' => $this->parseXlsx($file->getRealPath()),
            default => throw ValidationException::withMessages(['file' => 'Only CSV and XLSX attendance files are supported.']),
        };

        if ($rows === []) {
            throw ValidationException::withMessages(['file' => 'The attendance file contains no data rows.']);
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private function parseCsv(string|false $path): array
    {
        if (! is_string($path) || ! is_file($path)) {
            throw ValidationException::withMessages(['file' => 'The CSV file could not be read.']);
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw ValidationException::withMessages(['file' => 'The CSV file could not be read.']);
        }

        try {
            $header = fgetcsv($handle, null, ',', '"', '');
            if (! is_array($header)) {
                throw ValidationException::withMessages(['file' => 'The CSV file must contain a header row.']);
            }
            if (isset($header[0]) && is_string($header[0])) {
                $header[0] = preg_replace('/\A\xEF\xBB\xBF/', '', $header[0]) ?? $header[0];
            }
            $headerMap = $this->headerMap($header);
            $rows = [];
            $sourceRow = 1;

            while (($cells = fgetcsv($handle, null, ',', '"', '')) !== false) {
                $sourceRow++;
                if ($sourceRow > self::MAX_SCANNED_ROWS) {
                    throw ValidationException::withMessages(['file' => 'The attendance file exceeds the supported row scan limit.']);
                }
                if ($this->isEmptyRow($cells)) {
                    continue;
                }
                if (count($rows) >= self::MAX_ROWS) {
                    throw ValidationException::withMessages(['file' => 'The attendance file exceeds the 500 data row limit.']);
                }

                $fileError = count($cells) > count($header) ? 'unexpected_column_count' : null;
                foreach ($cells as $cell) {
                    if (is_string($cell) && ! mb_check_encoding($cell, 'UTF-8')) {
                        $fileError = 'invalid_text_encoding';
                        break;
                    }
                }
                $row = $this->mapCells($headerMap, $cells, $sourceRow);
                if ($fileError !== null) {
                    $row = $this->invalidRow($sourceRow, $fileError);
                }
                $rows[] = $row;
            }

            return $rows;
        } finally {
            fclose($handle);
        }
    }

    /** @return list<array<string, mixed>> */
    private function parseXlsx(string|false $path): array
    {
        if (! is_string($path) || ! class_exists(ZipArchive::class)) {
            throw ValidationException::withMessages(['file' => 'XLSX reading is unavailable in this PHP runtime.']);
        }

        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw ValidationException::withMessages(['file' => 'The XLSX file is not a valid workbook.']);
        }

        try {
            $this->validateArchive($zip, filesize($path) ?: 0);
            $contentTypes = $this->archiveXml($zip, '[Content_Types].xml');
            if (stripos($contentTypes, 'macroEnabled') !== false || stripos($contentTypes, 'vbaProject') !== false) {
                throw ValidationException::withMessages(['file' => 'Macro-enabled workbooks are not supported.']);
            }

            $rootRelationships = $this->xml($this->archiveXml($zip, '_rels/.rels'));
            $workbookTarget = null;
            foreach ($this->relationships($rootRelationships) as $relationship) {
                $attributes = $relationship->attributes();
                if ((string) $attributes['Type'] === 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument') {
                    if ((string) $attributes['TargetMode'] === 'External') {
                        throw ValidationException::withMessages(['file' => 'External workbook relationships are not supported.']);
                    }
                    $workbookTarget = (string) $attributes['Target'];
                    break;
                }
            }
            if ($workbookTarget === null) {
                throw ValidationException::withMessages(['file' => 'The XLSX workbook structure is invalid.']);
            }
            $workbookPath = $this->resolvePartPath('', $workbookTarget);
            $workbook = $this->xml($this->archiveXml($zip, $workbookPath));
            $sheets = $workbook->children(self::MAIN_NS)->sheets->children(self::MAIN_NS)->sheet;
            if (count($sheets) !== 1) {
                throw ValidationException::withMessages(['file' => 'XLSX imports must contain exactly one worksheet.']);
            }

            $relationshipId = (string) $sheets[0]->attributes(self::DOCUMENT_REL_NS)['id'];
            $workbookDirectory = dirname($workbookPath);
            $relationshipsPath = ($workbookDirectory === '.' ? '' : $workbookDirectory.'/').'_rels/'.basename($workbookPath).'.rels';
            $workbookRelationships = $this->xml($this->archiveXml($zip, $relationshipsPath));
            $worksheetTarget = null;
            foreach ($this->relationships($workbookRelationships) as $relationship) {
                $attributes = $relationship->attributes();
                if ((string) $attributes['Id'] === $relationshipId) {
                    if ((string) $attributes['TargetMode'] === 'External') {
                        throw ValidationException::withMessages(['file' => 'External worksheet relationships are not supported.']);
                    }
                    $worksheetTarget = (string) $attributes['Target'];
                    break;
                }
            }
            if ($worksheetTarget === null) {
                throw ValidationException::withMessages(['file' => 'The XLSX worksheet reference is invalid.']);
            }

            $worksheetPath = $this->resolvePartPath($workbookDirectory, $worksheetTarget);
            $worksheet = $this->xml($this->archiveXml($zip, $worksheetPath));
            $sharedStringsPath = ($workbookDirectory === '.' ? '' : $workbookDirectory.'/').'sharedStrings.xml';
            $sharedStrings = $zip->locateName($sharedStringsPath) === false ? [] : $this->parseSharedStrings($this->archiveXml($zip, $sharedStringsPath));
            $sheetRows = $worksheet->children(self::MAIN_NS)->sheetData->children(self::MAIN_NS)->row;
            if (count($sheetRows) === 0) {
                throw ValidationException::withMessages(['file' => 'The XLSX worksheet must contain a header row.']);
            }

            $headerCells = $this->readXlsxCells($sheetRows[0], $sharedStrings);
            $header = $this->cellsToHeader($headerCells);
            $headerMap = $this->headerMap($header);
            $rows = [];
            $skipHeader = true;
            foreach ($sheetRows as $sheetRow) {
                if ($skipHeader) {
                    $skipHeader = false;

                    continue;
                }
                $sourceRow = filter_var((string) $sheetRow->attributes()['r'], FILTER_VALIDATE_INT);
                $sourceRow = $sourceRow === false ? count($rows) + 2 : (int) $sourceRow;
                if ($sourceRow > self::MAX_SCANNED_ROWS) {
                    throw ValidationException::withMessages(['file' => 'The attendance file exceeds the supported row scan limit.']);
                }
                $cells = $this->readXlsxCells($sheetRow, $sharedStrings);
                if ($this->isEmptyRow($cells)) {
                    continue;
                }
                if (count($rows) >= self::MAX_ROWS) {
                    throw ValidationException::withMessages(['file' => 'The attendance file exceeds the 500 data row limit.']);
                }
                $row = $this->mapCells($headerMap, $cells, $sourceRow);
                if ($cells['__file_error'] ?? null) {
                    $row = $this->invalidRow($sourceRow, (string) $cells['__file_error']);
                }
                $rows[] = $row;
            }

            return $rows;
        } finally {
            $zip->close();
        }
    }

    private function validateArchive(ZipArchive $zip, int $compressedSize): void
    {
        if ($zip->numFiles < 3 || $zip->numFiles > 128) {
            throw ValidationException::withMessages(['file' => 'The XLSX archive has an unsupported number of parts.']);
        }

        $totalSize = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entry = $zip->statIndex($index);
            $name = is_array($entry) ? (string) ($entry['name'] ?? '') : '';
            $size = is_array($entry) ? (int) ($entry['size'] ?? 0) : 0;
            if ($name === '' || str_starts_with($name, '/') || str_contains($name, '\\') || in_array('..', explode('/', $name), true)) {
                throw ValidationException::withMessages(['file' => 'The XLSX archive contains an invalid part path.']);
            }
            if (preg_match('/(?:vbaProject|externalLinks|connections\.xml)/i', $name) === 1) {
                throw ValidationException::withMessages(['file' => 'Macro, external-link and connection parts are not supported.']);
            }
            $totalSize += $size;
            if ($size > 8_388_608 || $totalSize > self::MAX_UNCOMPRESSED_BYTES) {
                throw ValidationException::withMessages(['file' => 'The XLSX archive exceeds the supported expanded size.']);
            }
        }

        if ($totalSize > max(1, $compressedSize) * 200) {
            throw ValidationException::withMessages(['file' => 'The XLSX archive compression ratio exceeds the supported limit.']);
        }
    }

    private function xml(string $contents): SimpleXMLElement
    {
        if (strlen($contents) > 8_388_608 || preg_match('/<!DOCTYPE|<!ENTITY/i', $contents) === 1) {
            throw ValidationException::withMessages(['file' => 'The XLSX XML part is invalid or too large.']);
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($contents, SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOBLANKS);
            if ($xml === false) {
                throw ValidationException::withMessages(['file' => 'The XLSX workbook contains malformed XML.']);
            }

            return $xml;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function archiveXml(ZipArchive $zip, string $name): string
    {
        $contents = $zip->getFromName($name);
        if (! is_string($contents)) {
            throw ValidationException::withMessages(['file' => 'The XLSX workbook is missing a required part.']);
        }

        return $contents;
    }

    /** @return list<SimpleXMLElement> */
    private function relationships(SimpleXMLElement $xml): array
    {
        $xml->registerXPathNamespace('package', self::PACKAGE_REL_NS);
        $relationships = $xml->xpath('/package:Relationships/package:Relationship');

        return is_array($relationships) ? $relationships : [];
    }

    private function resolvePartPath(string $base, string $target): string
    {
        if ($target === '' || str_contains($target, '\\') || preg_match('/\A[a-z][a-z0-9+.-]*:/i', $target) === 1) {
            throw ValidationException::withMessages(['file' => 'The XLSX workbook contains an invalid part reference.']);
        }
        $path = str_starts_with($target, '/') ? ltrim($target, '/') : trim($base.'/'.$target, '/');
        $segments = explode('/', $path);
        if (in_array('..', $segments, true) || in_array('.', $segments, true) || $path === '') {
            throw ValidationException::withMessages(['file' => 'The XLSX workbook contains an invalid part reference.']);
        }

        return implode('/', $segments);
    }

    /** @return list<string> */
    private function parseSharedStrings(string $xml): array
    {
        $strings = [];
        foreach ($this->xml($xml)->children(self::MAIN_NS)->si as $item) {
            $value = '';
            foreach ($item->children(self::MAIN_NS) as $part) {
                if ($part->getName() === 't') {
                    $value .= (string) $part;
                } elseif ($part->getName() === 'r') {
                    $value .= (string) $part->children(self::MAIN_NS)->t;
                }
            }
            $strings[] = $value;
        }

        return $strings;
    }

    /** @return array<int|string, mixed> */
    private function readXlsxCells(SimpleXMLElement $row, array $sharedStrings): array
    {
        $values = [];
        foreach ($row->children(self::MAIN_NS)->c as $cell) {
            $attributes = $cell->attributes();
            $reference = strtoupper((string) $attributes['r']);
            if (preg_match('/\A([A-Z]{1,3})[0-9]+\z/', $reference, $match) !== 1) {
                $values['__file_error'] = 'invalid_cell_reference';

                continue;
            }
            $column = $this->columnNumber($match[1]);
            if ($column > self::MAX_COLUMNS) {
                $values['__file_error'] = 'unexpected_column_count';

                continue;
            }
            $cellContent = $cell->children(self::MAIN_NS);
            if (count($cellContent->f) > 0) {
                $values['__file_error'] = 'formula_cell_not_supported';

                continue;
            }

            $type = (string) $attributes['t'];
            if (! in_array($type, ['s', 'inlineStr', 'str'], true)) {
                if (isset($cellContent->v) && (string) $cellContent->v !== '') {
                    $values['__file_error'] = 'text_only_cells_required';
                }

                continue;
            }
            $value = match ($type) {
                's' => $this->sharedStringValue((string) $cellContent->v, $sharedStrings),
                'inlineStr' => $this->inlineStringValue($cellContent->is),
                'str' => (string) $cellContent->v,
            };
            $values[$column - 1] = $value;
        }

        return $values;
    }

    private function sharedStringValue(string $index, array $sharedStrings): ?string
    {
        if (filter_var($index, FILTER_VALIDATE_INT) === false) {
            return null;
        }

        return $sharedStrings[(int) $index] ?? null;
    }

    private function inlineStringValue(SimpleXMLElement $inline): string
    {
        $value = '';
        foreach ($inline->children(self::MAIN_NS) as $part) {
            if ($part->getName() === 't') {
                $value .= (string) $part;
            } elseif ($part->getName() === 'r') {
                $value .= (string) $part->children(self::MAIN_NS)->t;
            }
        }

        return $value;
    }

    private function columnNumber(string $letters): int
    {
        $number = 0;
        foreach (str_split($letters) as $letter) {
            $number = ($number * 26) + (ord($letter) - 64);
        }

        return $number;
    }

    /** @return list<string> */
    private function cellsToHeader(array $cells): array
    {
        $header = [];
        $columnIndexes = array_filter(array_keys($cells), 'is_int');
        for ($column = 0; $column <= max($columnIndexes ?: [0]); $column++) {
            $cell = $cells[$column] ?? null;
            if (! is_string($cell)) {
                throw ValidationException::withMessages(['file' => 'XLSX headers must be plain text cells.']);
            }
            $header[] = $cell;
        }

        return $header;
    }

    /** @return array<string, int> */
    private function headerMap(array $header): array
    {
        if ($header === [] || count($header) > self::MAX_COLUMNS) {
            throw ValidationException::withMessages(['file' => 'The attendance file header is invalid.']);
        }
        $map = [];
        foreach ($header as $index => $name) {
            if (! is_string($name) || ! mb_check_encoding($name, 'UTF-8')) {
                throw ValidationException::withMessages(['file' => 'The attendance file header must be UTF-8 text.']);
            }
            $normalized = strtolower(trim($name));
            if (! in_array($normalized, self::HEADERS, true) || array_key_exists($normalized, $map)) {
                throw ValidationException::withMessages(['file' => 'The header row contains an unknown or duplicate column.']);
            }
            $map[$normalized] = $index;
        }
        if (! isset($map['employee_identifier'], $map['timestamp'])) {
            throw ValidationException::withMessages(['file' => 'The file needs employee_identifier and timestamp columns.']);
        }

        return $map;
    }

    /** @return array<string, mixed> */
    private function mapCells(array $headerMap, array $cells, int $sourceRow): array
    {
        $record = ['__file_row_number' => $sourceRow];
        foreach ($headerMap as $name => $index) {
            $cell = $cells[$index] ?? null;
            $record[$name] = is_string($cell) ? trim($cell) : null;
        }

        return $record;
    }

    /** @return array<string, mixed> */
    private function invalidRow(int $sourceRow, string $errorCode): array
    {
        return ['__file_row_number' => $sourceRow, '__file_error' => $errorCode];
    }

    private function isEmptyRow(array $cells): bool
    {
        foreach ($cells as $key => $cell) {
            if ($key === '__file_error') {
                return false;
            }
            if (is_array($cell) || ($cell !== null && trim((string) $cell) !== '')) {
                return false;
            }
        }

        return true;
    }
}
