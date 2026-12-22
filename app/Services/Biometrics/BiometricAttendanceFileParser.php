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

    private const MAX_ROWS = 2000;

    private const MAX_SCANNED_ROWS = 10_000;

    private const MAX_COLUMNS = 16;

    private const MAX_HEADER_SCAN_ROWS = 20;

    private const HEADERS = ['employee_identifier', 'timestamp', 'clock_in', 'clock_out', 'date', 'timezone', 'event_type', 'source_record_id'];

    /** Common Manager/device Excel header spellings -> canonical column. */
    private const HEADER_ALIASES = [
        'employee_id' => 'employee_identifier', 'employee_code' => 'employee_identifier',
        'emp_code' => 'employee_identifier', 'emp_id' => 'employee_identifier',
        'biometric_id' => 'employee_identifier', 'user_id' => 'employee_identifier',
        'easy_timepro_id' => 'employee_identifier', 'timepro_id' => 'employee_identifier',
        'easy_time_pro_id' => 'employee_identifier', 'employee_number' => 'employee_identifier',
        'punch_time' => 'timestamp', 'punch_timestamp' => 'timestamp',
        'date_time' => 'timestamp', 'datetime' => 'timestamp', 'attendance_time' => 'timestamp',
        'check_in' => 'clock_in', 'checkin' => 'clock_in', 'in_time' => 'clock_in', 'clockin' => 'clock_in',
        'check_out' => 'clock_out', 'checkout' => 'clock_out', 'out_time' => 'clock_out', 'clockout' => 'clock_out',
        'work_date' => 'date', 'attendance_date' => 'date',
        'punch_type' => 'event_type', 'record_id' => 'source_record_id',
        'first_punch' => 'clock_in', 'last_punch' => 'clock_out',
    ];

    /** easy TimePro "First & Last Report" columns carried for humans only. */
    private const IGNORED_HEADERS = ['no', 'no.', 's_no', 'serial_no', 'first_name', 'last_name', 'employee_name', 'name', 'department', 'weekday', 'total_time', 'in_temp', 'out_temp', 'in_temperature', 'out_temperature'];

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
            $allRows = [];
            $sourceRow = 0;
            while (($cells = fgetcsv($handle, null, ',', '"', '')) !== false) {
                $sourceRow++;
                if ($sourceRow > self::MAX_SCANNED_ROWS) {
                    throw ValidationException::withMessages(['file' => 'The attendance file exceeds the supported row scan limit.']);
                }
                if ($sourceRow === 1 && isset($cells[0]) && is_string($cells[0])) {
                    $cells[0] = preg_replace('/\A\xEF\xBB\xBF/', '', $cells[0]) ?? $cells[0];
                }
                $allRows[] = [$sourceRow, $cells];
            }
        } finally {
            fclose($handle);
        }
        [$headerIndex, $headerMap, $headerCount] = $this->detectHeader(array_map(
            static fn (array $row): array => array_map(static fn ($cell): string => is_string($cell) ? $cell : '', $row[1]),
            $allRows,
        ));
        $rows = [];
        foreach (array_slice($allRows, $headerIndex + 1) as [$rowNumber, $cells]) {
            if ($this->isEmptyRow($cells)) {
                continue;
            }
            if (count($rows) >= self::MAX_ROWS) {
                throw ValidationException::withMessages(['file' => 'The attendance file exceeds the 2000 punch record limit.']);
            }
            $fileError = count($cells) > $headerCount ? 'unexpected_column_count' : null;
            foreach ($cells as $cell) {
                if (is_string($cell) && ! mb_check_encoding($cell, 'UTF-8')) {
                    $fileError = 'invalid_text_encoding';
                    break;
                }
            }
            if ($fileError !== null) {
                $rows[] = $this->invalidRow($rowNumber, $fileError);
            } else {
                foreach ($this->mapCells($headerMap, $cells, $rowNumber) as $row) {
                    $rows[] = $row;
                }
            }
        }

        return $rows;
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

            $sheetData = [];
            foreach ($sheetRows as $sheetRow) {
                $sourceRow = filter_var((string) $sheetRow->attributes()['r'], FILTER_VALIDATE_INT);
                $sourceRow = $sourceRow === false ? count($sheetData) + 1 : (int) $sourceRow;
                if ($sourceRow > self::MAX_SCANNED_ROWS) {
                    throw ValidationException::withMessages(['file' => 'The attendance file exceeds the supported row scan limit.']);
                }
                $sheetData[] = [$sourceRow, $this->readXlsxCells($sheetRow, $sharedStrings)];
            }
            // easy TimePro exports carry title/company/date rows above the
            // real header (header is row 6 in the sample); detect it instead
            // of assuming row 1.
            [$headerIndex, $headerMap] = $this->detectHeader(array_map(
                fn (array $row): array => $this->cellsToHeader($row[1]),
                $sheetData,
            ));
            $rows = [];
            foreach (array_slice($sheetData, $headerIndex + 1) as [$sourceRow, $cells]) {
                if ($this->isEmptyRow($cells)) {
                    continue;
                }
                if (count($rows) >= self::MAX_ROWS) {
                    throw ValidationException::withMessages(['file' => 'The attendance file exceeds the 2000 punch record limit.']);
                }
                if ($cells['__file_error'] ?? null) {
                    $rows[] = $this->invalidRow($sourceRow, (string) $cells['__file_error']);
                } else {
                    foreach ($this->mapCells($headerMap, $cells, $sourceRow) as $row) {
                        $rows[] = $row;
                    }
                }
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
            if (! in_array($type, ['s', 'inlineStr', 'str', '', 'n'], true)) {
                if (isset($cellContent->v) && (string) $cellContent->v !== '') {
                    $values['__file_error'] = 'text_only_cells_required';
                }

                continue;
            }
            // Numeric cells are normal in Manager Excel files (employee
            // codes and Excel date/time serials); keep the raw number and
            // convert it per-column in mapCells().
            $value = match ($type) {
                's' => $this->sharedStringValue((string) $cellContent->v, $sharedStrings),
                'inlineStr' => $this->inlineStringValue($cellContent->is),
                'str' => (string) $cellContent->v,
                default => isset($cellContent->v) && is_numeric((string) $cellContent->v)
                    ? ['__numeric' => (string) $cellContent->v]
                    : null,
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
            // Title rows are sparse / non-text; detection simply skips them.
            $header[] = is_string($cell) ? $cell : '';
        }

        return $header;
    }

    /**
     * Find the real header row within the first rows (title rows above it
     * are skipped). Returns [index, headerMap, headerColumnCount].
     *
     * @param  list<list<string>>  $candidateRows
     * @return array{0: int, 1: array<string, int>, 2: int}
     */
    private function detectHeader(array $candidateRows): array
    {
        foreach (array_slice($candidateRows, 0, self::MAX_HEADER_SCAN_ROWS) as $index => $header) {
            $map = $this->tryHeaderMap($header);
            if ($map !== null) {
                return [$index, $map, count($header)];
            }
        }
        throw ValidationException::withMessages(['file' => 'The file needs an employee column and timestamp or clock_in/clock_out columns (easy TimePro First Punch / Last Punch is also supported).']);
    }

    /** @return array<string, int> */

    private function headerMap(array $header): array
    {
        return $this->tryHeaderMap($header)
            ?? throw ValidationException::withMessages(['file' => 'The header row contains an unknown or duplicate column, or is missing employee/timestamp columns.']);
    }

    /** @return array<string, int>|null */
    private function tryHeaderMap(array $header): ?array
    {
        if ($header === [] || count($header) > self::MAX_COLUMNS) {
            return null;
        }
        $map = [];
        foreach ($header as $index => $name) {
            if (! is_string($name) || ! mb_check_encoding($name, 'UTF-8')) {
                return null;
            }
            $normalized = str_replace([' ', '-'], '_', strtolower(trim($name)));
            $normalized = trim($normalized, '_');
            if ($normalized === '' || in_array($normalized, self::IGNORED_HEADERS, true)) {
                continue;
            }
            $normalized = self::HEADER_ALIASES[$normalized] ?? $normalized;
            if (! in_array($normalized, self::HEADERS, true) || array_key_exists($normalized, $map)) {
                return null;
            }
            $map[$normalized] = $index;
        }
        if (! isset($map['employee_identifier']) || (! isset($map['timestamp']) && ! isset($map['clock_in']) && ! isset($map['clock_out']))) {
            return null;
        }

        return $map;
    }

    /**
     * One spreadsheet row -> one punch record, or two when the Manager
     * Excel format carries explicit clock_in + clock_out columns. The
     * pair is later applied in chronological order (first punch = in,
     * second = out, worked time = between them).
     *
     * @return list<array<string, mixed>>
     */
    private function mapCells(array $headerMap, array $cells, int $sourceRow): array
    {
        $values = [];
        foreach ($headerMap as $name => $index) {
            $values[$name] = $this->cellText($name, $cells[$index] ?? null);
        }
        // easy TimePro dates are DD-MM-YYYY text; normalize to ISO so the
        // shared timestamp normalizer never guesses month/day order.
        if (($values['date'] ?? null) !== null) {
            $values['date'] = $this->normalizeDateValue($values['date']);
        }
        $base = [
            '__file_row_number' => $sourceRow,
            // Exact string as in the file: leading zeros are significant
            // (easy TimePro ID = HRMS Employee ID) and never cast to int.
            'employee_identifier' => $values['employee_identifier'] ?? null,
            'timezone' => $values['timezone'] ?? null,
            'event_type' => $values['event_type'] ?? null,
            'source_record_id' => $values['source_record_id'] ?? null,
        ];
        $order = static fn (array $record): array => array_merge(
            ['__file_row_number' => $record['__file_row_number'], 'employee_identifier' => $record['employee_identifier'], 'timestamp' => $record['timestamp'] ?? null],
            array_filter([
                'timezone' => $record['timezone'] ?? null,
                'event_type' => $record['event_type'] ?? null,
                'source_record_id' => $record['source_record_id'] ?? null,
                '__missing_clock_out' => $record['__missing_clock_out'] ?? null,
                '__missing_clock_in' => $record['__missing_clock_in'] ?? null,
            ], static fn ($value): bool => $value !== null),
        );
        if (($values['timestamp'] ?? null) !== null && $values['timestamp'] !== '') {
            return [$order([...$base, 'timestamp' => $this->normalizeTimestampValue($values['timestamp'])])];
        }
        $punches = [];
        foreach (['clock_in' => 'check_in', 'clock_out' => 'check_out'] as $column => $eventType) {
            $value = $values[$column] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            if (preg_match('/\A\d{1,2}:\d{2}(:\d{2})?\z/', $value) === 1 && ($values['date'] ?? '') !== '') {
                $value = $values['date'].' '.(strlen($value) === 5 ? $value.':00' : $value);
            } else {
                $value = $this->normalizeTimestampValue($value);
            }
            $punches[$column] = ['timestamp' => $value, 'event_type' => $eventType];
        }
        if ($punches === []) {
            return [$order([...$base, 'timestamp' => null])];
        }
        // Single punch: easy TimePro prints First Punch = Last Punch (and
        // Total Time 00:00) when the employee punched only once. That is
        // clock-in only with a missing clock-out — never a zero-length
        // in+out pair, and never silently dropped.
        $singlePunch = count($punches) === 1
            || $punches['clock_in']['timestamp'] === $punches['clock_out']['timestamp'];
        if ($singlePunch) {
            $only = $punches['clock_in'] ?? $punches['clock_out'];
            $missingOut = isset($punches['clock_in']);

            return [$order([
                ...$base,
                'timestamp' => $only['timestamp'],
                'event_type' => $only['event_type'],
                'source_record_id' => $this->punchSourceRecordId($base, $only),
                '__missing_clock_out' => $missingOut ? true : null,
                '__missing_clock_in' => $missingOut ? null : true,
            ])];
        }
        $records = [];
        foreach ($punches as $punch) {
            $records[] = $order([
                ...$base,
                'timestamp' => $punch['timestamp'],
                'event_type' => $punch['event_type'],
                'source_record_id' => $this->punchSourceRecordId($base, $punch),
            ]);
        }

        return $records;
    }

    /**
     * Deterministic per-punch source id when the file carries none, so
     * re-uploading the same easy TimePro / Manager file dedupes exactly
     * (duplicate, not double-counted and not ambiguous).
     *
     * @param  array<string, mixed>  $base
     * @param  array{timestamp: string, event_type: string}  $punch
     */
    private function punchSourceRecordId(array $base, array $punch): string
    {
        $given = $base['source_record_id'] ?? null;
        if (is_string($given) && $given !== '') {
            return $given.'-'.strtoupper($punch['event_type']);
        }

        return 'file-'.hash('sha256', implode("\0", [
            (string) ($base['employee_identifier'] ?? ''),
            $punch['timestamp'],
            $punch['event_type'],
        ]));
    }

    private function normalizeDateValue(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }
        if (preg_match('/\A(\d{2})[-\\/](\d{2})[-\\/](\d{4})\z/', $value, $m) === 1) {
            return checkdate((int) $m[2], (int) $m[1], (int) $m[3])
                ? sprintf('%04d-%02d-%02d', (int) $m[3], (int) $m[2], (int) $m[1])
                : $value;
        }

        return $value;
    }

    private function normalizeTimestampValue(string $value): string
    {
        if (preg_match('/\A(\d{2})[-\\/](\d{2})[-\\/](\d{4})([ T]\d{1,2}:\d{2}(?::\d{2})?)?\z/', $value, $m) === 1
            && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return sprintf('%04d-%02d-%02d', (int) $m[3], (int) $m[2], (int) $m[1]).($m[4] ?? '');
        }

        return $value;
    }

    private function cellText(string $column, mixed $cell): ?string
    {
        if (is_string($cell)) {
            return trim($cell);
        }
        if (! is_array($cell) || ! isset($cell['__numeric']) || ! is_numeric($cell['__numeric'])) {
            return null;
        }
        $number = (float) $cell['__numeric'];
        if (in_array($column, ['timestamp', 'clock_in', 'clock_out'], true)) {
            return $this->excelSerialToTimestamp($number);
        }
        if ($column === 'date') {
            return $number >= 1 ? gmdate('Y-m-d', (int) round(($number - 25569) * 86400)) : null;
        }
        // Employee codes / record ids stored as numbers: 1001.0 -> "1001".
        return floor($number) === $number && abs($number) < 1e15
            ? (string) (int) $number
            : rtrim(rtrim(number_format($number, 6, '.', ''), '0'), '.');
    }

    private function excelSerialToTimestamp(float $serial): ?string
    {
        if ($serial <= 0 || $serial > 2958465) { // 9999-12-31
            return null;
        }
        if ($serial < 1) { // time-only cell; date column supplies the day
            return gmdate('H:i:s', (int) round($serial * 86400) % 86400);
        }

        return gmdate('Y-m-d H:i:s', (int) round(($serial - 25569) * 86400));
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
