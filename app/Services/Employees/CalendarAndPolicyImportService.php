<?php

namespace App\Services\Employees;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Smalot\PdfParser\Parser as PdfParser;

class CalendarAndPolicyImportService
{
    public function __construct(
        private readonly EmployeeScopedAuthorization $scope,
        private readonly OrganizationAudit $audit,
    ) {}

    /**
     * Holiday import/preview must accept the same Admin who can manage
     * holidays (HolidayManagementService authorizes on
     * hr.configuration.manage). The import previously only accepted
     * hr.manage / holidays.manage, so that Admin got a 403 on upload
     * while list/create/cancel worked — found by rehearsal verification
     * 2026-12-13. hr.manage / holidays.manage still work as before.
     */
    private function canManageHolidays(User $actor): bool
    {
        return $this->scope->hasCapability($actor, 'hr.manage')
            || $this->scope->hasCapability($actor, 'holidays.manage')
            || $this->scope->hasCapability($actor, 'hr.configuration.manage');
    }

    public function importHolidays(User $actor, UploadedFile $file, ?int $officeId = null, string $holidayType = 'public'): array
    {
        abort_unless($this->canManageHolidays($actor), 403);

        // Structured CSV/XLSX calendars go through the strict column parser
        // below; PDF/TXT keep the legacy fuzzy text extraction unchanged.
        $ext = strtolower($file->getClientOriginalExtension());
        if ($ext === 'csv' || $ext === 'xlsx') {
            return $this->importStructuredHolidays($actor, $file, $officeId, $holidayType);
        }

        $text = $this->extractText($file);
        $parsed = $this->parseHolidaysFromText($text);
        if ($parsed === []) {
            throw ValidationException::withMessages([
                'file' => 'No valid holiday dates and names could be detected in the uploaded file. Use formats like "2026-01-26 Republic Day" or "26/01/2026, Republic Day".',
            ]);
        }

        return DB::transaction(function () use ($actor, $officeId, $holidayType, $parsed): array {
            if ($officeId !== null && ! DB::table('offices')->where('id', $officeId)->where('status', 'active')->whereNull('deleted_at')->exists()) {
                throw ValidationException::withMessages(['office_id' => 'Choose an active office.']);
            }

            $imported = [];
            $skipped = [];
            $now = now('UTC');

            foreach ($parsed as $item) {
                // A cancelled holiday for this date+scope is reactivated
                // (the unique index spans cancelled rows, so inserting a
                // fresh row would fail and skipping would silently leave
                // the day a working day). Only an ACTIVE row is a skip.
                $existing = DB::table('holidays')
                    ->where('holiday_date', $item['holiday_date'])
                    ->where(fn ($q) => $officeId === null ? $q->whereNull('office_id') : $q->where('office_id', $officeId))
                    ->first();

                if ($existing !== null && $existing->status === 'active') {
                    $skipped[] = $item;
                    continue;
                }
                if ($existing !== null) {
                    DB::table('holidays')->where('id', $existing->id)->update([
                        'name' => $item['name'], 'holiday_type' => $holidayType, 'status' => 'active',
                        'created_by_user_id' => $actor->id, 'updated_at' => $now,
                    ]);
                    $row = (array) DB::table('holidays')->where('id', $existing->id)->first();
                    $imported[] = $row;
                    $this->audit->record($actor, 'hr.holiday.imported', 'holiday', (int) $existing->id, (array) $existing, $row);
                    continue;
                }

                $id = DB::table('holidays')->insertGetId([
                    'office_id' => $officeId,
                    'name' => $item['name'],
                    'holiday_date' => $item['holiday_date'],
                    'holiday_type' => $holidayType,
                    'status' => 'active',
                    'created_by_user_id' => $actor->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $row = (array) DB::table('holidays')->where('id', $id)->first();
                $imported[] = $row;
                $this->audit->record($actor, 'hr.holiday.imported', 'holiday', $id, null, $row);
            }

            return [
                'parsed_count' => count($parsed),
                'imported_count' => count($imported),
                'skipped_count' => count($skipped),
                'holidays' => $imported,
                'skipped' => $skipped,
            ];
        }, 3);
    }

    /**
     * Preview a structured CSV/XLSX holiday calendar. Parse-only: no rows
     * are written, so no audit event is recorded. Office lookups and the
     * existing-holiday checks are read-only queries.
     *
     * @return array{rows: list<array{row: int, holiday_date: ?string, name: ?string, holiday_type: string, office: ?string, office_id: ?int, office_name: ?string, status: string, errors: list<string>}>, valid_count: int, invalid_count: int, duplicate_count: int, total_count: int}
     */
    public function previewHolidays(User $actor, UploadedFile $file, ?int $officeId = null, string $holidayType = 'public'): array
    {
        abort_unless($this->canManageHolidays($actor), 403);

        $this->assertActiveDefaultOffice($officeId);

        return $this->parseStructuredCalendar($file, $officeId, $holidayType);
    }

    /**
     * Structured CSV/XLSX import.
     *
     * ALL-OR-NOTHING: if ANY row is invalid (bad date, missing name, unknown
     * type/office, or a duplicate date+scope inside the file) the whole file
     * is rejected with 422 + per-row errors and NOTHING is written. A
     * half-imported calendar would leave the year's holidays silently
     * incomplete, and the uploader could not tell which rows landed; the
     * preview endpoint exists precisely so HR can fix the file and re-upload
     * it whole. Rows that already exist in the DB are the only exception —
     * they are skipped, not errors, so re-uploading a corrected file is safe.
     */
    private function importStructuredHolidays(User $actor, UploadedFile $file, ?int $officeId, string $holidayType): array
    {
        $this->assertActiveDefaultOffice($officeId);
        $preview = $this->parseStructuredCalendar($file, $officeId, $holidayType);

        if ($preview['invalid_count'] > 0) {
            $messages = [];
            foreach ($preview['rows'] as $row) {
                if ($row['status'] === 'invalid') {
                    $messages['rows.'.$row['row']] = $row['errors'];
                }
            }

            throw ValidationException::withMessages($messages);
        }

        return DB::transaction(function () use ($actor, $preview): array {
            $imported = [];
            $skipped = [];
            $now = now('UTC');

            foreach ($preview['rows'] as $row) {
                // Cancelled row for this date+scope: reactivate it with the
                // file's name/type (unique index covers cancelled rows;
                // skipping would leave the holiday cancelled while the
                // import reports success). Only ACTIVE rows skip.
                $existing = DB::table('holidays')
                    ->where('holiday_date', $row['holiday_date'])
                    ->where(fn ($q) => $row['office_id'] === null ? $q->whereNull('office_id') : $q->where('office_id', $row['office_id']))
                    ->first();

                if ($existing !== null && $existing->status === 'active') {
                    $skipped[] = $row;
                    continue;
                }
                if ($existing !== null) {
                    DB::table('holidays')->where('id', $existing->id)->update([
                        'name' => $row['name'], 'holiday_type' => $row['holiday_type'], 'status' => 'active',
                        'created_by_user_id' => $actor->id, 'updated_at' => $now,
                    ]);
                    $inserted = (array) DB::table('holidays')->where('id', $existing->id)->first();
                    $imported[] = $inserted;
                    $this->audit->record($actor, 'hr.holiday.imported', 'holiday', (int) $existing->id, (array) $existing, $inserted);
                    continue;
                }

                $id = DB::table('holidays')->insertGetId([
                    'office_id' => $row['office_id'],
                    'name' => $row['name'],
                    'holiday_date' => $row['holiday_date'],
                    'holiday_type' => $row['holiday_type'],
                    'status' => 'active',
                    'created_by_user_id' => $actor->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $inserted = (array) DB::table('holidays')->where('id', $id)->first();
                $imported[] = $inserted;
                $this->audit->record($actor, 'hr.holiday.imported', 'holiday', $id, null, $inserted);
            }

            return [
                'parsed_count' => $preview['total_count'],
                'imported_count' => count($imported),
                'skipped_count' => count($skipped),
                'holidays' => $imported,
                'skipped' => $skipped,
            ];
        }, 3);
    }

    /**
     * Parse a structured CSV/XLSX calendar into validated preview rows.
     *
     * Columns (header row, matched case-insensitively, whitespace trimmed):
     * date (required, YYYY-MM-DD; XLSX also accepts native Excel date cells),
     * name (required), type (optional: public/company/optional), office
     * (optional: office code OR office name, matched case-insensitively
     * against active offices; blank = global, or the request's office_id
     * default when one was supplied). Extra columns are ignored.
     *
     * @return array{rows: list<array{row: int, holiday_date: ?string, name: ?string, holiday_type: string, office: ?string, office_id: ?int, office_name: ?string, status: string, errors: list<string>}>, valid_count: int, invalid_count: int, duplicate_count: int, total_count: int}
     */
    private function parseStructuredCalendar(UploadedFile $file, ?int $defaultOfficeId, string $defaultType): array
    {
        $ext = strtolower($file->getClientOriginalExtension());
        $sheet = $ext === 'xlsx' ? $this->readXlsxRows($file) : $this->readCsvRows($file);
        $columns = $this->resolveCalendarColumns($sheet['header']);

        if ($sheet['rows'] === []) {
            throw ValidationException::withMessages([
                'file' => 'No holiday rows found in the uploaded file.',
            ]);
        }

        $offices = $this->activeOfficesByCodeAndName();
        $seen = [];
        $rows = [];

        foreach ($sheet['rows'] as $rowNumber => $values) {
            $row = $this->parseCalendarRow($rowNumber, $values, $columns, $defaultOfficeId, $defaultType, $offices, $seen);
            $rows[] = $row;
        }

        // DB-duplicate check is read-only and only applies to otherwise
        // valid rows; an invalid row is reported as invalid, not duplicate.
        $valid = array_filter($rows, fn (array $row): bool => $row['status'] === 'ok');
        foreach ($valid as $index => $row) {
            // Only an ACTIVE holiday makes the row a duplicate; a cancelled
            // one will be reactivated by the import, so it previews as ok.
            $exists = DB::table('holidays')
                ->where('holiday_date', $row['holiday_date'])->where('status', 'active')
                ->where(fn ($q) => $row['office_id'] === null ? $q->whereNull('office_id') : $q->where('office_id', $row['office_id']))
                ->exists();
            if ($exists) {
                $rows[$index]['status'] = 'duplicate';
            }
        }

        $validCount = count(array_filter($rows, fn (array $row): bool => $row['status'] === 'ok'));
        $invalidCount = count(array_filter($rows, fn (array $row): bool => $row['status'] === 'invalid'));
        $duplicateCount = count(array_filter($rows, fn (array $row): bool => $row['status'] === 'duplicate'));

        return [
            'rows' => array_values($rows),
            'valid_count' => $validCount,
            'invalid_count' => $invalidCount,
            'duplicate_count' => $duplicateCount,
            'total_count' => count($rows),
        ];
    }

    /** @return array{header: list<string>, rows: array<int, list<mixed>>} */
    private function readCsvRows(UploadedFile $file): array
    {
        $handle = fopen($file->getRealPath(), 'r');
        if ($handle === false) {
            throw ValidationException::withMessages(['file' => 'The uploaded file could not be read.']);
        }

        $header = null;
        $rows = [];
        $lineNo = 0;

        try {
            while (($data = fgetcsv($handle)) !== false) {
                $lineNo++;
                $isEmpty = true;
                foreach ($data as $cell) {
                    if ($cell !== null && trim((string) $cell) !== '') {
                        $isEmpty = false;
                        break;
                    }
                }
                if ($isEmpty) {
                    continue;
                }
                if ($header === null) {
                    $header = $data;
                    continue;
                }
                $rows[$lineNo] = $data;
            }
        } finally {
            fclose($handle);
        }

        if ($header === null) {
            throw ValidationException::withMessages(['file' => 'No header row found in the uploaded file. Expected columns: date, name, type, office.']);
        }

        return ['header' => $header, 'rows' => $rows];
    }

    /** @return array{header: list<string>, rows: array<int, list<mixed>>} */
    private function readXlsxRows(UploadedFile $file): array
    {
        try {
            $spreadsheet = IOFactory::load($file->getRealPath());
        } catch (\Throwable) {
            throw ValidationException::withMessages(['file' => 'The uploaded spreadsheet could not be read.']);
        }

        // Raw values (no calculation/formatting): native Excel date cells
        // arrive as numeric serials, string dates stay strings.
        $data = $spreadsheet->getActiveSheet()->toArray(null, false, false, false);
        $spreadsheet->disconnectWorksheets();

        $header = null;
        $rows = [];

        foreach ($data as $index => $values) {
            $isEmpty = true;
            foreach ($values as $cell) {
                if ($cell !== null && trim((string) $cell) !== '') {
                    $isEmpty = false;
                    break;
                }
            }
            if ($isEmpty) {
                continue;
            }
            if ($header === null) {
                $header = $values;
                continue;
            }
            $rows[$index + 1] = $values;
        }

        if ($header === null) {
            throw ValidationException::withMessages(['file' => 'No header row found in the uploaded file. Expected columns: date, name, type, office.']);
        }

        return ['header' => $header, 'rows' => $rows];
    }

    /** @param  list<mixed>  $header */
    private function resolveCalendarColumns(array $header): array
    {
        $columns = [];
        foreach ($header as $index => $cell) {
            $name = strtolower(trim((string) $cell));
            $name = str_replace("\xEF\xBB\xBF", '', $name);
            if ($name !== '' && ! isset($columns[$name])) {
                $columns[$name] = $index;
            }
        }

        $missing = [];
        foreach (['date', 'name'] as $required) {
            if (! isset($columns[$required])) {
                $missing[] = $required;
            }
        }
        if ($missing !== []) {
            throw ValidationException::withMessages([
                'file' => 'Missing required column(s) in the header row: '.implode(', ', $missing).'. Expected columns: date, name, type, office.',
            ]);
        }

        return $columns;
    }

    /** @return array{code: array<string, array{id: int, name: string}>, name: array<string, array{id: int, name: string}>} */
    private function activeOfficesByCodeAndName(): array
    {
        $byCode = [];
        $byName = [];
        foreach (DB::table('offices')->where('status', 'active')->whereNull('deleted_at')->get(['id', 'code', 'name']) as $office) {
            $entry = ['id' => (int) $office->id, 'name' => $office->name];
            $byCode[strtolower(trim((string) $office->code))] = $entry;
            $byName[strtolower(trim((string) $office->name))] = $entry;
        }

        return ['code' => $byCode, 'name' => $byName];
    }

    private function assertActiveDefaultOffice(?int $officeId): void
    {
        if ($officeId !== null && ! DB::table('offices')->where('id', $officeId)->where('status', 'active')->whereNull('deleted_at')->exists()) {
            throw ValidationException::withMessages(['office_id' => 'Choose an active office.']);
        }
    }

    /**
     * @param  list<mixed>  $values
     * @param  array<string, int>  $columns
     * @param  array{code: array<string, array{id: int, name: string}>, name: array<string, array{id: int, name: string}>}  $offices
     * @param  array<string, true>  $seen  (date|scope) pairs already seen in this file
     * @return array{row: int, holiday_date: ?string, name: ?string, holiday_type: string, office: ?string, office_id: ?int, office_name: ?string, status: string, errors: list<string>}
     */
    private function parseCalendarRow(int $rowNumber, array $values, array $columns, ?int $defaultOfficeId, string $defaultType, array $offices, array &$seen): array
    {
        $errors = [];
        $dateRaw = $values[$columns['date']] ?? null;
        $nameRaw = $values[$columns['name']] ?? null;
        $typeRaw = isset($columns['type']) ? ($values[$columns['type']] ?? null) : null;
        $officeRaw = isset($columns['office']) ? ($values[$columns['office']] ?? null) : null;

        $holidayDate = $this->resolveCalendarDate($dateRaw, $errors);
        $name = $nameRaw === null ? null : trim((string) $nameRaw);
        if ($name === null || $name === '') {
            $errors[] = 'Name is required.';
            $name = null;
        } elseif (mb_strlen($name) < 2) {
            $errors[] = 'Name must be at least 2 characters.';
        } elseif (mb_strlen($name) > 160) {
            $errors[] = 'Name must be at most 160 characters.';
        }

        $typeRawText = $typeRaw === null ? '' : strtolower(trim((string) $typeRaw));
        if ($typeRawText === '') {
            $holidayType = $defaultType;
        } elseif (in_array($typeRawText, ['public', 'company', 'optional'], true)) {
            $holidayType = $typeRawText;
        } else {
            $errors[] = "Type '{$typeRawText}' is invalid. Use public, company or optional.";
            $holidayType = $defaultType;
        }

        $officeRawText = $officeRaw === null ? null : trim((string) $officeRaw);
        $officeId = $defaultOfficeId;
        $officeName = null;
        $officeUnknown = false;
        if ($officeRawText !== null && $officeRawText !== '') {
            $key = strtolower($officeRawText);
            $matched = $offices['code'][$key] ?? $offices['name'][$key] ?? null;
            if ($matched === null) {
                $officeUnknown = true;
                $errors[] = "Unknown office '{$officeRawText}'. Use an active office code or name, or leave blank for all offices.";
            } else {
                $officeId = $matched['id'];
                $officeName = $matched['name'];
            }
        } elseif ($officeId !== null) {
            $officeName = $this->officeNameById($officeId, $offices);
        }

        // Duplicate date+scope within the file (only checkable once the date
        // parsed and the office resolved); the first occurrence wins.
        if ($holidayDate !== null && ! $officeUnknown) {
            $scopeKey = ($officeId ?? 0).'|'.$holidayDate;
            if (isset($seen[$scopeKey])) {
                $errors[] = "Duplicate holiday for {$holidayDate} and this office in the file.";
            } else {
                $seen[$scopeKey] = true;
            }
        }

        return [
            'row' => $rowNumber,
            'holiday_date' => $holidayDate,
            'name' => $name,
            'holiday_type' => $holidayType,
            'office' => $officeRawText !== '' ? $officeRawText : null,
            'office_id' => $officeId,
            'office_name' => $officeName,
            'status' => $errors === [] ? 'ok' : 'invalid',
            'errors' => $errors,
        ];
    }

    /** @param  array{code: array<string, array{id: int, name: string}>, name: array<string, array{id: int, name: string}>}  $offices */
    private function officeNameById(int $officeId, array $offices): ?string
    {
        foreach ($offices['code'] as $entry) {
            if ($entry['id'] === $officeId) {
                return $entry['name'];
            }
        }

        return null;
    }

    /**
     * Resolve a date cell: strict YYYY-MM-DD strings, or (XLSX only) a
     * native Excel date serial. Anything else is an error, not a guess —
     * the fuzzy importer already accepts loose formats for PDF/TXT.
     *
     * @param  list<string>  $errors
     */
    private function resolveCalendarDate(mixed $raw, array &$errors): ?string
    {
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            $errors[] = 'Date is required (YYYY-MM-DD).';

            return null;
        }

        if (is_int($raw) || is_float($raw)) {
            try {
                return ExcelDate::excelToDateTimeObject((float) $raw)->format('Y-m-d');
            } catch (\Throwable) {
                $errors[] = 'Date is not a valid Excel date.';

                return null;
            }
        }

        $text = trim((string) $raw);
        $date = $this->normalizeDate($text, 'Y-m-d');
        if ($date === null) {
            $errors[] = "Date '{$text}' is invalid. Use YYYY-MM-DD.";

            return null;
        }

        return $date;
    }

    public function importLeavePolicy(User $actor, UploadedFile $file, ?int $year = null, bool $activate = true): array
    {
        abort_unless($this->scope->hasCapability($actor, 'hr.manage') || $this->scope->hasCapability($actor, 'leave_policies.manage'), 403);

        $text = $this->extractText($file);
        $rules = $this->parseLeaveRulesFromText($text);
        if ($rules === []) {
            throw ValidationException::withMessages([
                'file' => 'No leave types or annual quotas could be detected in the uploaded policy file. Include lines like "Casual Leave (CL): 12 days" or CSV "CL,Casual Leave,12".',
            ]);
        }

        $targetYear = $year ?? (int) now('Asia/Kolkata')->format('Y');

        return DB::transaction(function () use ($actor, $rules, $targetYear, $activate): array {
            $now = now('UTC');
            $createdTypes = [];

            foreach ($rules as $rule) {
                $existingType = DB::table('leave_types')->where('code', $rule['code'])->first();
                if ($existingType === null) {
                    $typeId = DB::table('leave_types')->insertGetId([
                        'code' => $rule['code'],
                        'name' => $rule['name'],
                        'paid' => $rule['paid'],
                        'half_day_allowed' => true,
                        'requires_document' => $rule['code'] === 'SL',
                        'status' => 'active',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                } else {
                    $typeId = (int) $existingType->id;
                }
                $createdTypes[] = ['id' => $typeId, 'code' => $rule['code'], 'name' => $rule['name'], 'annual_days' => $rule['days']];
            }

            $policyCode = sprintf('IMPORTED_%d_%s', $targetYear, strtoupper(Str::random(6)));
            if ($activate) {
                DB::table('leave_policies')->where('status', 'active')->update(['status' => 'inactive', 'updated_at' => $now]);
            }

            $policyId = DB::table('leave_policies')->insertGetId([
                'code' => $policyCode,
                'name' => "Leave Policy {$targetYear}",
                'effective_from' => sprintf('%04d-01-01', $targetYear),
                'effective_to' => sprintf('%04d-12-31', $targetYear),
                'status' => $activate ? 'active' : 'draft',
                'created_by_user_id' => $actor->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            foreach ($createdTypes as $item) {
                DB::table('leave_policy_rules')->insert([
                    'leave_policy_id' => $policyId,
                    'leave_type_id' => $item['id'],
                    'annual_quota_days' => $item['annual_days'],
                    'accrual_frequency' => 'annual',
                    'carry_forward_limit_days' => 0,
                    'allow_negative_balance' => false,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $policy = (array) DB::table('leave_policies')->where('id', $policyId)->first();
            $this->audit->record($actor, 'hr.leave_policy.imported', 'leave_policy', $policyId, null, $policy);

            return [
                'policy' => $policy,
                'parsed_rules_count' => count($createdTypes),
                'leave_types' => $createdTypes,
            ];
        }, 3);
    }

    private function extractText(UploadedFile $file): string
    {
        $ext = strtolower($file->getClientOriginalExtension());
        if ($ext === 'pdf') {
            $parser = new PdfParser();
            $pdf = $parser->parseFile($file->getRealPath());

            return $pdf->getText();
        }

        $content = file_get_contents($file->getRealPath());

        return $content === false ? '' : $content;
    }

    /** @return array<int, array{holiday_date: string, name: string}> */
    public function parseHolidaysFromText(string $text): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $results = [];
        $seen = [];

        foreach ($lines as $rawLine) {
            $line = trim(preg_replace('/\s+/', ' ', $rawLine) ?? '');
            if ($line === '' || stripos($line, 'holiday_date') !== false && stripos($line, 'name') !== false) {
                continue;
            }

            $date = null;
            $name = '';

            if (preg_match('/\b(\d{4}-\d{2}-\d{2})\b/', $line, $m)) {
                $date = $this->normalizeDate($m[1], 'Y-m-d');
                $name = trim(str_replace($m[0], '', $line), " \t,-–:|");
            } elseif (preg_match('/\b(\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4})\b/', $line, $m)) {
                $raw = str_replace('-', '/', $m[1]);
                $date = $this->normalizeDate($raw, 'd/m/Y') ?? $this->normalizeDate($raw, 'm/d/Y');
                $name = trim(str_replace($m[0], '', $line), " \t,-–:|");
            } elseif (preg_match('/\b(\d{1,2}\s+[A-Za-z]{3,9}\s+\d{4})\b/', $line, $m)) {
                $ts = strtotime($m[1]);
                $date = $ts !== false ? date('Y-m-d', $ts) : null;
                $name = trim(str_replace($m[0], '', $line), " \t,-–:|");
            } elseif (preg_match('/\b([A-Za-z]{3,9}\s+\d{1,2},?\s+\d{4})\b/', $line, $m)) {
                $ts = strtotime($m[1]);
                $date = $ts !== false ? date('Y-m-d', $ts) : null;
                $name = trim(str_replace($m[0], '', $line), " \t,-–:|");
            }

            if ($date !== null && $name !== '' && mb_strlen($name) >= 2 && ! isset($seen[$date])) {
                $seen[$date] = true;
                $results[] = [
                    'holiday_date' => $date,
                    'name' => mb_substr($name, 0, 160),
                ];
            }
        }

        return $results;
    }

    /** @return array<int, array{code: string, name: string, days: float, paid: bool}> */
    public function parseLeaveRulesFromText(string $text): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $results = [];
        $seen = [];

        $known = [
            'casual' => ['CL', 'Casual Leave', true],
            'sick' => ['SL', 'Sick Leave', true],
            'earned' => ['EL', 'Earned Leave', true],
            'privilege' => ['PL', 'Privilege Leave', true],
            'annual' => ['AL', 'Annual Leave', true],
            'maternity' => ['ML', 'Maternity Leave', true],
            'paternity' => ['PTL', 'Paternity Leave', true],
            'bereavement' => ['BL', 'Bereavement Leave', true],
            'comp' => ['CO', 'Compensatory Off', true],
            'unpaid' => ['LWP', 'Leave Without Pay', false],
        ];

        foreach ($lines as $rawLine) {
            $line = trim(preg_replace('/\s+/', ' ', $rawLine) ?? '');
            if ($line === '') {
                continue;
            }

            // CSV format: CODE,Name,Days
            if (preg_match('/^([A-Za-z0-9_-]{2,16})\s*,\s*([^,]{2,80})\s*,\s*(\d+(?:\.\d+)?)/', $line, $m)) {
                $code = strtoupper($m[1]);
                if (! isset($seen[$code]) && strtolower($code) !== 'code') {
                    $seen[$code] = true;
                    $results[] = [
                        'code' => $code,
                        'name' => trim($m[2]),
                        'days' => (float) $m[3],
                        'paid' => stripos($m[2], 'unpaid') === false && $code !== 'LWP',
                    ];
                }
                continue;
            }

            // Natural text: "Casual Leave (CL): 12 days" or "Sick Leave - 10"
            if (preg_match('/(\d+(?:\.\d+)?)\s*(?:days?|leaves?)?\b/i', $line, $numMatch)) {
                $days = (float) $numMatch[1];
                if ($days <= 0 || $days > 365) {
                    continue;
                }
                foreach ($known as $keyword => [$code, $label, $paid]) {
                    if (stripos($line, $keyword) !== false && ! isset($seen[$code])) {
                        $seen[$code] = true;
                        $results[] = ['code' => $code, 'name' => $label, 'days' => $days, 'paid' => $paid];
                        break;
                    }
                }
            }
        }

        return $results;
    }

    private function normalizeDate(string $value, string $format): ?string
    {
        $dt = \DateTimeImmutable::createFromFormat('!' . $format, $value);
        if ($dt === false || $dt->format($format) !== $value) {
            return null;
        }

        return $dt->format('Y-m-d');
    }
}
