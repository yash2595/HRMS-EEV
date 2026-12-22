<?php

namespace App\Services\Biometrics;

use Carbon\CarbonImmutable;

/**
 * Punch pairing decision logic (Yash's rule, 2026-12-17).
 *
 * The biometric device only ever shows a clock-IN punch, so in/out cannot
 * come from the device label: punches pair by order. First punch = in,
 * second = out (time between = worked), third = in, fourth = out, etc.
 * Two label/source exceptions (batch A2): an EXPLICIT check-out label
 * (Excel clock_out column / device out code) with no open pair is a
 * missing check-in, never a new session; and a portal-opened session is
 * never closed (or shadowed) by a biometric punch. This service is the
 * pure decision half; BiometricAttendanceSessionSyncService supplies the
 * current state (open pair, last effective punch) and applies the
 * decision to attendance sessions.
 */
final class BiometricPunchPairingService
{
    /** Punch opens a new pair (it is an IN). */
    public const OPEN_PAIR = 'open_pair';

    /** Punch closes the currently open pair (it is the OUT). */
    public const CLOSE_PAIR = 'close_pair';

    /**
     * Open pair is older than the configured cap: leave it open untouched
     * (never auto-close) and never open a second session beside it; the
     * punch is flagged stale-open for correction (batch A2).
     */
    public const OPEN_PAIR_LEAVING_STALE_OPEN = 'open_pair_leaving_stale_open';

    /** Explicit check-out label with no open pair: missing check-in. */
    public const MISSING_CHECK_IN = 'missing_check_in';

    /**
     * Open session came from the portal (manual_entry / correction), not
     * a biometric pair: a biometric punch must not close it or open a
     * second session beside it; flag the conflict instead.
     */
    public const PORTAL_SESSION_CONFLICT = 'portal_session_conflict';

    /** Rapid duplicate of the last effective punch: store, but do not pair. */
    public const IGNORE_RAPID_DUPLICATE = 'ignore_rapid_duplicate';

    /**
     * Punch predates (or equals) the open pair's check-in, e.g. an
     * out-of-order import. It cannot close that pair.
     */
    public const BEFORE_OPEN_PAIR = 'before_open_pair';

    /** Break in/out device codes never toggle a work pair. */
    public const IGNORE_NON_PAIRING_EVENT = 'ignore_non_pairing_event';

    private const BREAK_EVENT_TYPES = ['break_in', 'break_out', 'breakin', 'breakout', '2', '3'];

    /** Labels that unambiguously mean clock-OUT (Excel column / device code). */
    private const CHECK_OUT_EVENT_TYPES = ['check_out', 'checkout', 'clock_out', 'clockout', 'out', '1', '5'];

    public static function isExplicitCheckOut(?string $eventType): bool
    {
        return in_array(strtolower(trim((string) $eventType)), self::CHECK_OUT_EVENT_TYPES, true);
    }

    public function __construct(
        private readonly int $duplicateGraceSeconds = 120,
        private readonly int $maxOpenPairSeconds = 18 * 3600,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            max(0, (int) config('biometric.punch_pairing.duplicate_grace_seconds', 120)),
            max(0, (int) config('biometric.punch_pairing.max_open_pair_seconds', 18 * 3600)),
        );
    }

    public function duplicateGraceSeconds(): int
    {
        return $this->duplicateGraceSeconds;
    }

    /**
     * @param  CarbonImmutable|null  $openPairCheckInAtUtc  check-in of the employee's open pair, if any
     * @param  CarbonImmutable|null  $lastEffectivePunchAtUtc  latest punch at/before this one that
     *                                                         actually opened or closed a pair
     * @param  string|null  $openPairCheckInSource  check_in_source of the open session;
     *                                              only 'biometric' pairs may be closed by a punch
     */
    public function decide(
        ?CarbonImmutable $openPairCheckInAtUtc,
        ?CarbonImmutable $lastEffectivePunchAtUtc,
        CarbonImmutable $occurredAtUtc,
        ?string $eventType,
        ?string $openPairCheckInSource = null,
    ): string {
        if (in_array(strtolower(trim((string) $eventType)), self::BREAK_EVENT_TYPES, true)) {
            return self::IGNORE_NON_PAIRING_EVENT;
        }

        // Rapid duplicate: measured from the last punch that took effect,
        // not from an ignored duplicate, so a burst of re-reads cannot
        // push the grace window forward and swallow a real punch.
        if ($lastEffectivePunchAtUtc !== null) {
            $sinceLastEffectiveMicros = self::micros($occurredAtUtc) - self::micros($lastEffectivePunchAtUtc);
            if ($sinceLastEffectiveMicros >= 0 && $sinceLastEffectiveMicros <= $this->duplicateGraceSeconds * 1_000_000) {
                return self::IGNORE_RAPID_DUPLICATE;
            }
        }

        if ($openPairCheckInAtUtc === null) {
            // An explicit clock-out with nothing open is a missing
            // check-in: flag it, never open a session at the out time.
            return self::isExplicitCheckOut($eventType) ? self::MISSING_CHECK_IN : self::OPEN_PAIR;
        }

        $openForMicros = self::micros($occurredAtUtc) - self::micros($openPairCheckInAtUtc);
        if ($openForMicros <= 0) {
            return self::BEFORE_OPEN_PAIR;
        }

        // Portal-opened session (manual_entry / approved_correction /
        // unknown source): only the user closes it from the portal.
        // A biometric punch neither closes it nor opens a second one.
        if ($openPairCheckInSource !== null && $openPairCheckInSource !== 'biometric') {
            return self::PORTAL_SESSION_CONFLICT;
        }

        if ($this->maxOpenPairSeconds > 0 && $openForMicros > $this->maxOpenPairSeconds * 1_000_000) {
            return self::OPEN_PAIR_LEAVING_STALE_OPEN;
        }

        // The device label is deliberately ignored here: a punch labelled
        // check_in while a pair is open IS the pair's clock-out.
        return self::CLOSE_PAIR;
    }

    private static function micros(CarbonImmutable $instant): int
    {
        return $instant->getTimestamp() * 1_000_000 + (int) $instant->format('u');
    }

    /** Exact worked seconds of a closed pair (whole seconds, microsecond-exact boundaries). */
    public static function workedSeconds(CarbonImmutable $checkInAtUtc, CarbonImmutable $checkOutAtUtc): int
    {
        return intdiv(self::micros($checkOutAtUtc) - self::micros($checkInAtUtc), 1_000_000);
    }
}
