<?php

namespace App\Support\Attendance;

use App\Models\AttendanceDay;
use App\Models\AttendanceSession;
use Illuminate\Validation\ValidationException;
use LogicException;

final class AttendanceSessionIntegrity
{
    public function assertCreationIsSafe(AttendanceSession $session): void
    {
        $connection = $session->getConnection();

        if ($connection->transactionLevel() < 1) {
            throw new LogicException('Attendance sessions must be recorded inside a database transaction.');
        }

        if ($connection->table('employees')->where('id', $session->employee_id)->lockForUpdate()->first(['id']) === null) {
            throw new LogicException('An attendance session requires an existing employee.');
        }
        $day = AttendanceDay::query()
            ->whereKey($session->attendance_day_id)
            ->lockForUpdate()
            ->firstOrFail();

        if ((int) $day->employee_id !== (int) $session->employee_id) {
            throw ValidationException::withMessages(['employee_id' => 'A session must belong to the attendance day employee.']);
        }

        $window = AttendanceSessionWindow::fromUtc($session->check_in_at_utc, $session->check_out_at_utc);
        $punchIds = array_values(array_unique(array_filter([
            $session->check_in_punch_id,
            $session->check_out_punch_id,
        ], static fn (mixed $id): bool => $id !== null)));

        if (count($punchIds) !== count(array_filter([$session->check_in_punch_id, $session->check_out_punch_id], static fn (mixed $id): bool => $id !== null))) {
            throw ValidationException::withMessages(['biometric_punch' => 'A biometric punch can be used only once per session.']);
        }

        if ($punchIds !== []) {
            sort($punchIds);
            $lockedPunches = $connection->table('biometric_attendance_punches')
                ->whereIn('id', $punchIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id', 'employee_id']);

            if ($lockedPunches->count() !== count($punchIds) || $lockedPunches->contains(fn (object $punch): bool => (int) $punch->employee_id !== (int) $session->employee_id)) {
                throw ValidationException::withMessages(['biometric_punch' => 'Each biometric punch must belong to the session employee.']);
            }

            $claimed = $connection->table('attendance_sessions')
                ->where(function ($query) use ($punchIds): void {
                    $query->whereIn('check_in_punch_id', $punchIds)
                        ->orWhereIn('check_out_punch_id', $punchIds);
                })
                ->orderBy('id')
                ->lockForUpdate()
                ->first(['id']);

            if ($claimed !== null) {
                throw ValidationException::withMessages(['biometric_punch' => 'A biometric punch is already linked to another active session.']);
            }
        }

        $sessions = $connection->table('attendance_sessions')
            ->where('employee_id', $session->employee_id)
            ->where('status', 'active')
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['check_in_at_utc', 'check_out_at_utc']);

        foreach ($sessions as $existing) {
            $existingWindow = AttendanceSessionWindow::fromUtc($existing->check_in_at_utc, $existing->check_out_at_utc);

            if (($window->checkInAtUtc !== null && $window->checkInAtUtc == $existingWindow->checkInAtUtc)
                || ($window->checkOutAtUtc !== null && $window->checkOutAtUtc == $existingWindow->checkOutAtUtc)) {
                throw ValidationException::withMessages(['session' => 'An active session already uses this attendance boundary.']);
            }

            if ($window->overlaps($existingWindow)) {
                throw ValidationException::withMessages(['session' => 'Attendance session time ranges cannot overlap.']);
            }
        }
    }

    public function assertUpdateIsSafe(AttendanceSession $session): void
    {
        $connection = $session->getConnection();
        if ($connection->transactionLevel() < 1) {
            throw new LogicException('Attendance session changes must be recorded inside a database transaction.');
        }

        if ($connection->table('employees')->where('id', $session->employee_id)->lockForUpdate()->first(['id']) === null) {
            throw new LogicException('An attendance session requires an existing employee.');
        }
        $day = AttendanceDay::query()
            ->whereKey($session->attendance_day_id)
            ->lockForUpdate()
            ->firstOrFail();

        if ((int) $day->employee_id !== (int) $session->employee_id) {
            throw ValidationException::withMessages(['employee_id' => 'A session must belong to the attendance day employee.']);
        }

        $window = AttendanceSessionWindow::fromUtc($session->check_in_at_utc, $session->check_out_at_utc);
        $sessions = $connection->table('attendance_sessions')
            ->where('employee_id', $session->employee_id)
            ->where('status', 'active')
            ->where('id', '<>', $session->getKey())
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['check_in_at_utc', 'check_out_at_utc']);

        foreach ($sessions as $existing) {
            $existingWindow = AttendanceSessionWindow::fromUtc($existing->check_in_at_utc, $existing->check_out_at_utc);
            if (($window->checkInAtUtc !== null && $window->checkInAtUtc == $existingWindow->checkInAtUtc)
                || ($window->checkOutAtUtc !== null && $window->checkOutAtUtc == $existingWindow->checkOutAtUtc)
                || $window->overlaps($existingWindow)) {
                throw ValidationException::withMessages(['session' => 'Attendance session time ranges cannot overlap or reuse a boundary.']);
            }
        }
    }
}
