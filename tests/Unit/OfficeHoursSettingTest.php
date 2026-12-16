<?php

namespace Tests\Unit;

use App\Services\Employees\OfficeHoursSetting;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class OfficeHoursSettingTest extends TestCase
{
    public function test_parse_accepts_valid_window_and_rejects_bad_values(): void
    {
        $setting = app(OfficeHoursSetting::class);

        $this->assertSame(
            ['start' => '09:00', 'end' => '18:00', 'timezone' => 'Asia/Kolkata'],
            $setting->parse(['start' => '09:00', 'end' => '18:00', 'timezone' => 'Asia/Kolkata']),
        );
        $this->assertNull($setting->parse(['start' => '18:00', 'end' => '09:00', 'timezone' => 'Asia/Kolkata']));
        $this->assertNull($setting->parse(['start' => '9:00', 'end' => '18:00', 'timezone' => 'Asia/Kolkata']));
        $this->assertNull($setting->parse(['start' => '09:00', 'end' => '18:00', 'timezone' => 'Not/AZone']));
        $this->assertNull($setting->parse(['start' => '09:00']));
    }

    public function test_inside_office_hours_monday_to_saturday_sunday_off(): void
    {
        $setting = app(OfficeHoursSetting::class);
        $window = ['start' => '09:00', 'end' => '18:00', 'timezone' => 'Asia/Kolkata'];

        // Friday 2026-12-11 10:00 IST == 04:30 UTC.
        $this->assertTrue($setting->isInsideOfficeHours(CarbonImmutable::parse('2026-12-11T04:30:00Z'), $window));
        // Friday 2026-12-11 18:30 IST == 13:00 UTC (after hours).
        $this->assertTrue($setting->isAfterHours(CarbonImmutable::parse('2026-12-11T13:00:00Z'), $window));
        // C1: Saturday 2026-12-12 10:00 IST is a WORKING day (common
        // shift Mon-Sat): inside office hours, geofence applies.
        $this->assertTrue($setting->isInsideOfficeHours(CarbonImmutable::parse('2026-12-12T04:30:00Z'), $window));
        // Saturday after hours is overtime like any working day.
        $this->assertTrue($setting->isAfterHours(CarbonImmutable::parse('2026-12-12T13:00:00Z'), $window));
        // Sunday 2026-12-13 10:00 IST is the weekly off: outside.
        $this->assertTrue($setting->isAfterHours(CarbonImmutable::parse('2026-12-13T04:30:00Z'), $window));
    }
}
