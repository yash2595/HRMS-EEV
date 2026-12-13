<?php

namespace App\Services\Employees;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Smalot\PdfParser\Parser as PdfParser;

class CalendarAndPolicyImportService
{
    public function __construct(
        private readonly EmployeeScopedAuthorization $scope,
        private readonly OrganizationAudit $audit,
    ) {}

    public function importHolidays(User $actor, UploadedFile $file, ?int $officeId = null, string $holidayType = 'public'): array
    {
        abort_unless($this->scope->hasCapability($actor, 'hr.manage') || $this->scope->hasCapability($actor, 'holidays.manage'), 403);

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
                $exists = DB::table('holidays')
                    ->where('holiday_date', $item['holiday_date'])
                    ->where(fn ($q) => $officeId === null ? $q->whereNull('office_id') : $q->where('office_id', $officeId))
                    ->exists();

                if ($exists) {
                    $skipped[] = $item;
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
