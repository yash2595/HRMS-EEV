<?php

namespace Tests\Unit;

use App\Services\Biometrics\BiometricPunchPairingService;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Yash's rule: device only shows clock-in punch; 1st punch = in,
 * 2nd = out, 3rd = in, 4th = out. Label must not matter.
 */
class BiometricPunchPairingServiceTest extends TestCase
{
    private function at(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-12-11 '.$time, 'UTC');
    }

    public function test_first_punch_opens_and_second_check_in_labelled_punch_closes(): void
    {
        $pairing = new BiometricPunchPairingService(120, 18 * 3600);

        $this->assertSame(
            BiometricPunchPairingService::OPEN_PAIR,
            $pairing->decide(null, null, $this->at('09:00:00'), 'check_in'),
        );
        // Device still says check_in; pairing order makes it the OUT.
        $this->assertSame(
            BiometricPunchPairingService::CLOSE_PAIR,
            $pairing->decide($this->at('09:00:00'), $this->at('09:00:00'), $this->at('18:00:00'), 'check_in'),
        );
        // Third punch opens the next pair, fourth closes it.
        $this->assertSame(
            BiometricPunchPairingService::OPEN_PAIR,
            $pairing->decide(null, $this->at('18:00:00'), $this->at('18:30:00'), 'check_in'),
        );
        $this->assertSame(
            BiometricPunchPairingService::CLOSE_PAIR,
            $pairing->decide($this->at('18:30:00'), $this->at('18:30:00'), $this->at('19:00:00'), '0'),
        );
    }

    public function test_rapid_duplicate_grace_boundary_is_exact(): void
    {
        $pairing = new BiometricPunchPairingService(120, 18 * 3600);
        $open = $this->at('09:00:00');

        // Exactly at the grace limit: still a duplicate.
        $this->assertSame(
            BiometricPunchPairingService::IGNORE_RAPID_DUPLICATE,
            $pairing->decide($open, $open, $this->at('09:02:00'), 'check_in'),
        );
        // One second past it: a real punch, closes the pair.
        $this->assertSame(
            BiometricPunchPairingService::CLOSE_PAIR,
            $pairing->decide($open, $open, $this->at('09:02:01'), 'check_in'),
        );
        // Duplicate right after a close must not reopen a pair.
        $this->assertSame(
            BiometricPunchPairingService::IGNORE_RAPID_DUPLICATE,
            $pairing->decide(null, $this->at('18:00:00'), $this->at('18:01:59'), 'check_in'),
        );
    }

    public function test_grace_is_configurable_including_zero(): void
    {
        $noGrace = new BiometricPunchPairingService(0, 18 * 3600);
        $this->assertSame(
            BiometricPunchPairingService::CLOSE_PAIR,
            $noGrace->decide($this->at('09:00:00'), $this->at('09:00:00'), $this->at('09:00:01'), 'check_in'),
        );
        // Identical timestamp is still a duplicate even with zero grace.
        $this->assertSame(
            BiometricPunchPairingService::IGNORE_RAPID_DUPLICATE,
            $noGrace->decide($this->at('09:00:00'), $this->at('09:00:00'), $this->at('09:00:00'), 'check_in'),
        );

        $longGrace = new BiometricPunchPairingService(600, 18 * 3600);
        $this->assertSame(
            BiometricPunchPairingService::IGNORE_RAPID_DUPLICATE,
            $longGrace->decide($this->at('09:00:00'), $this->at('09:00:00'), $this->at('09:09:59'), 'check_in'),
        );
    }

    public function test_stale_open_pair_boundary_and_disabled_cap(): void
    {
        $pairing = new BiometricPunchPairingService(120, 18 * 3600);
        $open = $this->at('09:00:00');

        // Exactly 18h open: still closes.
        $this->assertSame(
            BiometricPunchPairingService::CLOSE_PAIR,
            $pairing->decide($open, $open, $open->addSeconds(18 * 3600), 'check_in'),
        );
        // 18h + 1s: forgotten punch-out; stale pair is left open, never
        // auto-closed, and no second session opens beside it (A2).
        $this->assertSame(
            BiometricPunchPairingService::OPEN_PAIR_LEAVING_STALE_OPEN,
            $pairing->decide($open, $open, $open->addSeconds(18 * 3600 + 1), 'check_in'),
        );

        $noCap = new BiometricPunchPairingService(120, 0);
        $this->assertSame(
            BiometricPunchPairingService::CLOSE_PAIR,
            $noCap->decide($open, $open, $open->addDays(3), 'check_in'),
        );
    }

    public function test_punch_before_open_pair_and_break_codes_never_toggle(): void
    {
        $pairing = new BiometricPunchPairingService(120, 18 * 3600);

        $this->assertSame(
            BiometricPunchPairingService::BEFORE_OPEN_PAIR,
            $pairing->decide($this->at('09:00:00'), null, $this->at('08:00:00'), 'check_in'),
        );
        foreach (['break_out', 'break_in', '2', '3'] as $breakCode) {
            $this->assertSame(
                BiometricPunchPairingService::IGNORE_NON_PAIRING_EVENT,
                $pairing->decide($this->at('09:00:00'), $this->at('09:00:00'), $this->at('13:00:00'), $breakCode),
            );
        }
    }

    public function test_explicit_check_out_without_open_pair_is_missing_check_in(): void
    {
        $pairing = new BiometricPunchPairingService(120, 18 * 3600);

        foreach (['check_out', 'checkout', 'clock_out', 'out', '1', '5'] as $label) {
            $this->assertSame(
                BiometricPunchPairingService::MISSING_CHECK_IN,
                $pairing->decide(null, null, $this->at('18:00:00'), $label),
                "label {$label} must not open a session",
            );
        }
        // Ambiguous / check-in labels still open by pairing order.
        foreach (['check_in', '0', null, ''] as $label) {
            $this->assertSame(
                BiometricPunchPairingService::OPEN_PAIR,
                $pairing->decide(null, null, $this->at('09:00:00'), $label),
            );
        }
        // Explicit check-out WITH a biometric pair open closes it.
        $this->assertSame(
            BiometricPunchPairingService::CLOSE_PAIR,
            $pairing->decide($this->at('09:00:00'), $this->at('09:00:00'), $this->at('18:00:00'), 'check_out', 'biometric'),
        );
    }

    public function test_portal_open_session_is_never_closed_or_shadowed_by_biometric_punch(): void
    {
        $pairing = new BiometricPunchPairingService(120, 18 * 3600);
        $open = $this->at('09:00:00');

        foreach (['manual_entry', 'approved_correction', ''] as $source) {
            foreach (['check_in', 'check_out', null] as $label) {
                $this->assertSame(
                    BiometricPunchPairingService::PORTAL_SESSION_CONFLICT,
                    $pairing->decide($open, null, $this->at('18:00:00'), $label, $source),
                );
            }
        }
        // Even past the stale cap a portal session stays conflict-only.
        $this->assertSame(
            BiometricPunchPairingService::PORTAL_SESSION_CONFLICT,
            $pairing->decide($open, null, $open->addHours(30), 'check_in', 'manual_entry'),
        );
    }

    public function test_worked_seconds_are_exact(): void
    {
        $this->assertSame(30645, BiometricPunchPairingService::workedSeconds(
            $this->at('09:00:00'),
            $this->at('17:30:45'),
        ));
        $this->assertSame(121, BiometricPunchPairingService::workedSeconds(
            CarbonImmutable::parse('2026-12-11 09:00:00.500000', 'UTC'),
            CarbonImmutable::parse('2026-12-11 09:02:01.500000', 'UTC'),
        ));
    }
}
