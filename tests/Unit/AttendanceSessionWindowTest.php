<?php

namespace Tests\Unit;

use App\Support\Attendance\AttendanceSessionWindow;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class AttendanceSessionWindowTest extends TestCase
{
    public function test_overnight_utc_window_keeps_the_local_shift_start_date(): void
    {
        $window = AttendanceSessionWindow::fromUtc('2026-11-30 16:30:00', '2026-12-01 00:30:00.000000');
        $timezone = new DateTimeZone('Asia/Kolkata');

        $this->assertSame('2026-11-30', $window->checkInAtUtc?->setTimezone($timezone)->format('Y-m-d'));
        $this->assertSame('2026-12-01', $window->checkOutAtUtc?->setTimezone($timezone)->format('Y-m-d'));
        $this->assertGreaterThan($window->checkInAtUtc, $window->checkOutAtUtc);
    }

    public function test_a_missing_boundary_is_represented_without_inventing_a_timestamp(): void
    {
        $window = AttendanceSessionWindow::fromUtc('2026-11-30 16:30:00', null);

        $this->assertNotNull($window->checkInAtUtc);
        $this->assertNull($window->checkOutAtUtc);
    }

    public function test_invalid_calendar_timestamps_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AttendanceSessionWindow::fromUtc('2026-02-30 09:00:00', null);
    }

    public function test_timestamps_with_unconverted_offsets_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AttendanceSessionWindow::fromUtc('2026-11-30T22:00:00+05:30', null);
    }

    public function test_conflicting_equal_or_reversed_boundaries_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AttendanceSessionWindow::fromUtc('2026-11-30 16:30:00', '2026-11-30 16:30:00');
    }

    public function test_complete_sessions_conflict_only_when_their_utc_ranges_overlap(): void
    {
        $first = AttendanceSessionWindow::fromUtc('2026-11-30 16:30:00', '2026-12-01 00:30:00');
        $overlapping = AttendanceSessionWindow::fromUtc('2026-12-01 00:00:00', '2026-12-01 01:00:00');
        $adjacent = AttendanceSessionWindow::fromUtc('2026-12-01 00:30:00', '2026-12-01 01:00:00');

        $this->assertTrue($first->overlaps($overlapping));
        $this->assertFalse($first->overlaps($adjacent));
    }

    public function test_open_ended_sessions_overlap_as_infinite_ranges(): void
    {
        // Null check-out = still open (+infinity): overlaps anything at
        // or after check-in, nothing that ended at/before check-in.
        $open = AttendanceSessionWindow::fromUtc('2026-12-01 09:00:00', null);
        $later = AttendanceSessionWindow::fromUtc('2026-12-01 17:00:00', '2026-12-01 18:00:00');
        $earlier = AttendanceSessionWindow::fromUtc('2026-12-01 07:00:00', '2026-12-01 08:00:00');
        $adjacentBefore = AttendanceSessionWindow::fromUtc('2026-12-01 07:00:00', '2026-12-01 09:00:00');
        $this->assertTrue($open->overlaps($later));
        $this->assertTrue($later->overlaps($open));
        $this->assertFalse($open->overlaps($earlier));
        $this->assertFalse($open->overlaps($adjacentBefore));

        // Null check-in = punch-out-only row (-infinity): overlaps
        // anything before check-out, nothing at/after it.
        $punchOutOnly = AttendanceSessionWindow::fromUtc(null, '2026-12-01 18:00:00');
        $morning = AttendanceSessionWindow::fromUtc('2026-12-01 09:00:00', '2026-12-01 10:00:00');
        $evening = AttendanceSessionWindow::fromUtc('2026-12-01 19:00:00', '2026-12-01 20:00:00');
        $adjacentAfter = AttendanceSessionWindow::fromUtc('2026-12-01 18:00:00', '2026-12-01 19:00:00');
        $this->assertTrue($punchOutOnly->overlaps($morning));
        $this->assertTrue($morning->overlaps($punchOutOnly));
        $this->assertFalse($punchOutOnly->overlaps($evening));
        $this->assertFalse($punchOutOnly->overlaps($adjacentAfter));

        // Both open-ended: overlap only when the finite bounds cross.
        $this->assertTrue($punchOutOnly->overlaps($open));
        $this->assertFalse(
            AttendanceSessionWindow::fromUtc(null, '2026-12-01 08:00:00')
                ->overlaps(AttendanceSessionWindow::fromUtc('2026-12-01 09:00:00', null)),
        );
    }

    public function test_a_session_cannot_have_both_boundaries_missing(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AttendanceSessionWindow::fromUtc(null, null);
    }
}
