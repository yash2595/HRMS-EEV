<?php

namespace App\Services\Attendance;

use App\Support\RequestMemo;

use App\Models\AttendanceCorrectionRequest;
use App\Models\AttendanceDay;
use App\Models\AttendanceSession;
use App\Models\Employee;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\NotificationPublisher;
use App\Services\Employees\OrganizationAudit;
use App\Services\Desktop\DesktopSessionHandoffService;
use App\Support\Attendance\AttendanceSessionWindow;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class AttendanceCorrectionService
{
    public function __construct(
        private readonly AttendanceAuthorization $attendanceAuthorization,
        private readonly EmployeeScopedAuthorization $employeeAuthorization,
        private readonly OrganizationAudit $audit,
    ) {}

    /** @param array<string, mixed> $data */
    public function request(User $actor, array $data): AttendanceCorrectionRequest
    {
        abort_unless($this->employeeAuthorization->hasPermission($actor, 'attendance.corrections.manage-own'), 403);
        $employee = Employee::query()
            ->where('user_id', $actor->getKey())
            ->where('status', 'active')
            ->whereNull('archived_at')
            ->whereNull('employment_ended_at')
            ->firstOrFail();

        $action = (string) ($data['action'] ?? '');
        $boundary = (string) ($data['boundary'] ?? '');
        if (! in_array($action, ['add', 'change', 'remove'], true) || ! in_array($boundary, ['check_in', 'check_out'], true)) {
            throw ValidationException::withMessages(['correction' => 'A supported correction action and boundary are required.']);
        }
        $reason = trim((string) ($data['reason'] ?? ''));
        if ($reason === '' || mb_strlen($reason) > 1000) {
            throw ValidationException::withMessages(['reason' => 'A correction reason between 1 and 1000 characters is required.']);
        }

        $proposedAt = in_array($action, ['add', 'change'], true) ? $this->parseProposedUtc($data['proposed_at_utc'] ?? null) : null;
        $sessionId = isset($data['attendance_session_id']) ? (int) $data['attendance_session_id'] : null;

        return DB::transaction(function () use ($actor, $employee, $data, $action, $boundary, $proposedAt, $sessionId, $reason): AttendanceCorrectionRequest {
            $lockedEmployee = Employee::query()->whereKey($employee->getKey())->lockForUpdate()->firstOrFail();
            $day = AttendanceDay::query()
                ->whereKey((int) ($data['attendance_day_id'] ?? 0))
                ->where('employee_id', $lockedEmployee->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            if (in_array($day->status, ['void'], true)) {
                throw new ConflictHttpException('A void attendance day cannot be corrected.');
            }

            $session = null;
            if ($sessionId !== null) {
                $session = AttendanceSession::query()
                    ->whereKey($sessionId)
                    ->where('attendance_day_id', $day->getKey())
                    ->where('employee_id', $lockedEmployee->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();
            } else {
                throw ValidationException::withMessages(['attendance_session_id' => 'Corrections must identify an existing work session.']);
            }

            $column = $boundary === 'check_in' ? 'check_in_at_utc' : 'check_out_at_utc';
            $sourceColumn = $boundary === 'check_in' ? 'check_in_source' : 'check_out_source';
            $current = $session?->{$column};
            if ($action === 'add' && $current !== null) {
                throw new ConflictHttpException('The selected attendance boundary already exists.');
            }
            if (in_array($action, ['change', 'remove'], true) && $current === null) {
                throw new ConflictHttpException('The selected attendance boundary no longer exists.');
            }

            $originalAt = $current === null ? null : CarbonImmutable::parse($current)->utc()->format('Y-m-d H:i:s.u');
            $this->assertProposedWindowIsValid($session, $boundary, $action, $proposedAt);

            $duplicate = AttendanceCorrectionRequest::query()
                ->where('attendance_day_id', $day->getKey())
                ->where('employee_id', $lockedEmployee->getKey())
                ->where('attendance_session_id', $session?->getKey())
                ->where('boundary', $boundary)
                ->where('status', 'pending')
                ->lockForUpdate()
                ->exists();
            if ($duplicate) {
                throw new ConflictHttpException('A pending correction already targets this boundary.');
            }

            $correction = AttendanceCorrectionRequest::query()->create([
                'attendance_day_id' => $day->getKey(),
                'employee_id' => $lockedEmployee->getKey(),
                'attendance_session_id' => $session?->getKey(),
                'requested_by_user_id' => $actor->getKey(),
                'boundary' => $boundary,
                'action' => $action,
                'original_at_utc' => $originalAt,
                'proposed_at_utc' => $proposedAt?->format('Y-m-d H:i:s.u'),
                'reason' => $reason,
            ]);

            $this->audit->record($actor, 'attendance.correction.requested', 'attendance_correction_request', (int) $correction->getKey(), null, [
                'attendance_day_id' => (int) $day->getKey(),
                'attendance_session_id' => $session?->getKey(),
                'status' => 'pending',
                'boundary' => $boundary,
                'original_at_utc' => $originalAt,
                'proposed_at_utc' => $proposedAt?->format('Y-m-d H:i:s.u'),
            ]);
            $publisher = app(NotificationPublisher::class);
            $reviewer = $publisher->assignedCorrectionReviewer((int) $employee->getKey());
            if ($reviewer !== null && $reviewer['user_id'] !== (int) $actor->getKey()) {
                $publisher->publish($reviewer['user_id'], 'correction.requested', 'attendance_correction', 'attendance_correction_request', (int) $correction->getKey(),
                    'Attendance correction pending', 'A request in your reporting scope needs review.', requiredPermission: $reviewer['permission']);
            }

            return $correction;
        }, 3);
    }

    public function review(User $actor, int $correctionId, string $decision, ?string $resolutionNote = null): AttendanceCorrectionRequest
    {
        if (! in_array($decision, ['approved', 'rejected'], true)) {
            throw ValidationException::withMessages(['decision' => 'A valid correction decision is required.']);
        }

        $identity = AttendanceCorrectionRequest::query()->whereKey($correctionId)->firstOrFail();

        return DB::transaction(function () use ($actor, $correctionId, $decision, $resolutionNote, $identity): AttendanceCorrectionRequest {
            $employee = Employee::query()->whereKey($identity->employee_id)->lockForUpdate()->firstOrFail();
            $this->attendanceAuthorization->assertCanReviewEmployee($actor, $employee);
            abort_if((int) $identity->requested_by_user_id === (int) $actor->getKey(), 403);

            $day = AttendanceDay::query()
                ->whereKey($identity->attendance_day_id)
                ->where('employee_id', $employee->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $session = null;
            if ($identity->attendance_session_id !== null) {
                $session = AttendanceSession::query()
                    ->whereKey($identity->attendance_session_id)
                    ->where('attendance_day_id', $day->getKey())
                    ->where('employee_id', $employee->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();
            }
            $correction = AttendanceCorrectionRequest::query()->whereKey($correctionId)->lockForUpdate()->firstOrFail();
            if ($correction->status !== 'pending') {
                throw new ConflictHttpException('This correction has already been resolved.');
            }
            if (DB::table('overtime_request_sessions as evidence')
                ->join('overtime_requests as overtime', 'overtime.id', '=', 'evidence.overtime_request_id')
                ->where('evidence.attendance_session_id', $session->getKey())
                ->whereIn('overtime.status', ['submitted', 'approved'])
                ->exists()) {
                throw new ConflictHttpException('This attendance session supports an overtime decision. Review the overtime evidence before applying a correction.');
            }

            $boundaryColumn = $correction->boundary === 'check_in' ? 'check_in_at_utc' : 'check_out_at_utc';
            $sourceColumn = $correction->boundary === 'check_in' ? 'check_in_source' : 'check_out_source';
            $before = [
                'status' => 'pending',
                'boundary' => $correction->boundary,
                'at_utc' => $session?->{$boundaryColumn},
                'source' => $session?->{$sourceColumn},
                'desktop_device_id' => $session?->desktop_device_id,
                'desktop_pairing_enforced' => RequestMemo::hasColumn('attendance_sessions', 'desktop_pairing_enforced')
                    ? (bool) $session?->desktop_pairing_enforced
                    : null,
            ];
            if ($decision === 'approved') {
                if ($correction->boundary === 'check_in' && in_array($correction->action, ['add', 'change'], true)
                    && $session !== null && $session->check_out_at_utc === null) {
                    $desktopHandoffs = app(DesktopSessionHandoffService::class);
                    $pairedDevice = $desktopHandoffs->freshPairedDeviceForEmployee((int) $employee->getKey());
                    $exemption = $desktopHandoffs->activeDesktopClockInExemption((int) $employee->getKey());
                    if ($pairedDevice === null && $exemption === null) {
                        throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                            'message' => 'An open check-in requires the employee’s active paired desktop or an approved HR desktop exemption.',
                            'error_code' => 'DESKTOP_NOT_PAIRED',
                        ], 409));
                    }
                    $session->desktop_device_id = $pairedDevice['device_id'] ?? null;
                    if (RequestMemo::hasColumn('attendance_sessions', 'desktop_pairing_enforced')) {
                        $session->desktop_pairing_enforced = $pairedDevice !== null;
                    }
                }
                $session = $this->applyCorrection($session, $correction);
                $day->status = 'review_required';
                $day->save();
            }

            $correction->status = $decision;
            $correction->reviewed_by_user_id = $actor->getKey();
            $correction->reviewed_at = CarbonImmutable::now('UTC');
            $correction->resolution_note = $resolutionNote === null ? null : trim($resolutionNote);
            $correction->save();

            $this->audit->record($actor, 'attendance.correction.'.$decision, 'attendance_correction_request', (int) $correction->getKey(), $before, [
                'status' => $decision,
                'boundary' => $correction->boundary,
                'at_utc' => $session?->{$boundaryColumn},
                'source' => $session?->{$sourceColumn},
                'attendance_session_id' => $session?->getKey(),
                'desktop_device_id' => $session?->desktop_device_id,
                'desktop_pairing_enforced' => RequestMemo::hasColumn('attendance_sessions', 'desktop_pairing_enforced')
                    ? (bool) $session?->desktop_pairing_enforced
                    : null,
            ]);
            if ($decision === 'approved') {
                DB::afterCommit(fn () => app(AttendanceReconciliationService::class)->refreshFromSource(
                    $actor, (int) $employee->getKey(), $day->work_date->toDateString()));
            }
            app(NotificationPublisher::class)->publish((int) $correction->requested_by_user_id, 'correction.'.$decision,
                'attendance_correction', 'attendance_correction_request', (int) $correction->getKey(),
                'Attendance correction updated', 'Your attendance correction has a decision.');

            return $correction->fresh();
        }, 3);
    }

    public function ownRequests(User $actor, int $perPage): LengthAwarePaginator
    {
        $employee = $this->attendanceAuthorization->ownEmployee($actor, 'attendance.corrections.manage-own');

        return AttendanceCorrectionRequest::query()
            ->where('employee_id', $employee->getKey())
            ->with(['attendanceDay', 'attendanceSession', 'requestedBy', 'reviewedBy'])
            ->latest('id')
            ->paginate(min(max($perPage, 1), 100));
    }

    public function reviewQueue(User $actor, int $perPage): LengthAwarePaginator
    {
        $employeeIds = $this->attendanceAuthorization->reviewableEmployees($actor)->select('employees.id');

        return AttendanceCorrectionRequest::query()
            ->where('status', 'pending')
            ->where('requested_by_user_id', '!=', $actor->getKey())
            ->whereIn('employee_id', $employeeIds)
            ->with(['attendanceDay', 'attendanceSession', 'employee'])
            ->orderBy('id')
            ->paginate(min(max($perPage, 1), 100));
    }

    private function applyCorrection(?AttendanceSession $session, AttendanceCorrectionRequest $correction): AttendanceSession
    {
        $boundary = $correction->boundary;
        $column = $boundary === 'check_in' ? 'check_in_at_utc' : 'check_out_at_utc';
        $sourceColumn = $boundary === 'check_in' ? 'check_in_source' : 'check_out_source';
        $punchColumn = $boundary === 'check_in' ? 'check_in_punch_id' : 'check_out_punch_id';

        if ($session === null) {
            throw new ConflictHttpException('The correction work session no longer exists.');
        }

        $current = $session->{$column};
        if ($correction->action === 'add' && $current !== null) {
            throw new ConflictHttpException('The attendance boundary was filled before this correction was reviewed.');
        }
        if (in_array($correction->action, ['change', 'remove'], true)) {
            if ($current === null || CarbonImmutable::parse($current)->utc()->format('Y-m-d H:i:s.u') !== CarbonImmutable::parse($correction->original_at_utc)->utc()->format('Y-m-d H:i:s.u')) {
                throw new ConflictHttpException('The attendance boundary changed after this correction was requested.');
            }
        }

        $proposed = $correction->action === 'remove' ? null : $correction->proposed_at_utc;
        $this->assertProposedWindowIsValid($session, $boundary, $correction->action, $proposed === null ? null : CarbonImmutable::parse($proposed)->utc());
        $session->{$column} = $proposed;
        $session->{$sourceColumn} = $proposed === null ? null : 'approved_correction';
        if ($proposed === null) {
            $session->{$punchColumn} = null;
        }
        $session->save();

        return $session;
    }

    private function assertProposedWindowIsValid(?AttendanceSession $session, string $boundary, string $action, ?CarbonImmutable $proposed): void
    {
        $checkIn = $session?->check_in_at_utc;
        $checkOut = $session?->check_out_at_utc;
        if ($boundary === 'check_in') {
            $checkIn = $action === 'remove' ? null : ($proposed ?? $checkIn);
        } else {
            $checkOut = $action === 'remove' ? null : ($proposed ?? $checkOut);
        }

        try {
            AttendanceSessionWindow::fromUtc($checkIn, $checkOut);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['proposed_at_utc' => 'The proposed attendance boundaries are invalid or out of order.']);
        }
    }

    private function parseProposedUtc(mixed $value): CarbonImmutable
    {
        if (! is_string($value) || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/', $value) !== 1) {
            throw ValidationException::withMessages(['proposed_at_utc' => 'A timestamp with an explicit UTC offset is required.']);
        }

        try {
            $normalized = str_ends_with($value, 'Z') ? substr($value, 0, -1).'+00:00' : $value;
            $format = str_contains($normalized, '.') ? '!Y-m-d\TH:i:s.uP' : '!Y-m-d\TH:i:sP';
            $parsed = DateTimeImmutable::createFromFormat($format, $normalized);
            $errors = DateTimeImmutable::getLastErrors();
            if ($parsed === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
                throw new InvalidArgumentException('Invalid timestamp');
            }

            $utc = CarbonImmutable::instance($parsed)->utc();
            if ($utc->greaterThan(CarbonImmutable::now('UTC')->addSeconds(10))) {
                throw new InvalidArgumentException('Future attendance boundary');
            }

            return $utc;
        } catch (\Throwable) {
            throw ValidationException::withMessages(['proposed_at_utc' => 'The proposed timestamp is invalid.']);
        }
    }
}
