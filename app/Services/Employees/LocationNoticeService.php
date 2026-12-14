<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\User;
use App\Support\RequestMemo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Location consent/notice capture (spec-compliance worker 2).
 *
 * The notice text is an Admin-editable PolicySettings value
 * (`location.notice_text`); the version is derived from the text hash,
 * so editing the text automatically re-prompts everyone. Acceptance is
 * recorded like policy acceptance (timestamp + version + evidence).
 *
 * Deliberately non-blocking: clock-in / geofence rules are unchanged —
 * an employee who has not accepted yet is reminded (banner), never
 * blocked from clocking in.
 */
class LocationNoticeService
{
    public function __construct(
        private readonly PolicySettings $policies,
        private readonly OrganizationAudit $audit,
    ) {}

    public function noticeText(): string
    {
        return $this->policies->locationNoticeText();
    }

    public function noticeVersion(?string $text = null): string
    {
        return 'loc-'.substr(hash('sha256', $text ?? $this->noticeText()), 0, 12);
    }

    /** @return array{notice_text: string, notice_version: string, accepted: bool, accepted_at_utc: ?string, reminder_required: bool, blocks_clock_in: bool} */
    public function current(User $actor): array
    {
        $text = $this->noticeText();
        $version = $this->noticeVersion($text);
        $employee = Employee::query()->where('user_id', $actor->id)->first();
        if ($employee === null || ! RequestMemo::hasTable('location_notice_acceptances')) {
            return ['notice_text' => $text, 'notice_version' => $version, 'accepted' => true,
                'accepted_at_utc' => null, 'reminder_required' => false, 'blocks_clock_in' => false];
        }
        $acceptance = DB::table('location_notice_acceptances')->where('employee_id', $employee->id)
            ->where('notice_version', $version)->first();

        return [
            'notice_text' => $text,
            'notice_version' => $version,
            'accepted' => $acceptance !== null,
            'accepted_at_utc' => $acceptance?->accepted_at_utc === null ? null
                : CarbonImmutable::parse((string) $acceptance->accepted_at_utc, 'UTC')->toIso8601String(),
            'reminder_required' => $acceptance === null,
            'blocks_clock_in' => false,
        ];
    }

    /** @return array{notice_version: string, accepted: bool, accepted_at_utc: string, already_accepted: bool} */
    public function accept(User $actor, string $source = 'portal'): array
    {
        $employee = Employee::query()->where('user_id', $actor->id)->first();
        abort_if($employee === null, 403, 'An employee record is required.');
        abort_unless(RequestMemo::hasTable('location_notice_acceptances'), 503, 'Location notice is not available yet.');
        $text = $this->noticeText();
        $version = $this->noticeVersion($text);

        return DB::transaction(function () use ($actor, $employee, $text, $version, $source): array {
            $existing = DB::table('location_notice_acceptances')->where('employee_id', $employee->id)
                ->where('notice_version', $version)->lockForUpdate()->first();
            if ($existing !== null) {
                return ['notice_version' => $version, 'accepted' => true,
                    'accepted_at_utc' => CarbonImmutable::parse((string) $existing->accepted_at_utc, 'UTC')->toIso8601String(),
                    'already_accepted' => true];
            }
            $now = CarbonImmutable::now('UTC');
            DB::table('location_notice_acceptances')->insert([
                'employee_id' => $employee->id, 'user_id' => $actor->id,
                'notice_version' => $version, 'notice_text_sha256' => hash('sha256', $text),
                'accepted_at_utc' => $now,
                'evidence' => json_encode([
                    'source' => $source,
                    'acknowledged' => true,
                    'limitation' => 'Acknowledgement records that the notice was shown and accepted in the portal; it does not change geofence or clock-in rules.',
                ], JSON_THROW_ON_ERROR),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'location.notice_accepted', 'employee', (int) $employee->id, null,
                ['notice_version' => $version, 'source' => $source]);

            return ['notice_version' => $version, 'accepted' => true,
                'accepted_at_utc' => $now->toIso8601String(), 'already_accepted' => false];
        }, 3);
    }
}
