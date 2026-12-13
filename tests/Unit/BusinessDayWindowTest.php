<?php

namespace Tests\Unit;

use App\Services\Desktop\BusinessDayWindow;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class BusinessDayWindowTest extends TestCase
{
    public function test_window_uses_business_midnight_not_utc_midnight(): void
    {
        $window = (new BusinessDayWindow)->for(CarbonImmutable::parse('2026-12-10T00:30:00Z'), 'Asia/Kolkata');

        self::assertSame([
            'business_timezone' => 'Asia/Kolkata',
            'business_day_start_utc' => '2026-12-09T18:30:00.000000Z',
            'business_day_end_utc' => '2026-12-10T18:30:00.000000Z',
        ], $window);
    }

    public function test_window_accounts_for_daylight_saving_day_length(): void
    {
        $window = (new BusinessDayWindow)->for(CarbonImmutable::parse('2026-03-08T16:00:00Z'), 'America/New_York');

        self::assertSame('2026-03-08T05:00:00.000000Z', $window['business_day_start_utc']);
        self::assertSame('2026-03-09T04:00:00.000000Z', $window['business_day_end_utc']);
    }
}
