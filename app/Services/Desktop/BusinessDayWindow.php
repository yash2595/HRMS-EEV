<?php

namespace App\Services\Desktop;

use Carbon\CarbonImmutable;

class BusinessDayWindow
{
    /** @return array{business_timezone: string, business_day_start_utc: string, business_day_end_utc: string} */
    public function for(CarbonImmutable $nowUtc, string $timezone): array
    {
        $start = $nowUtc->setTimezone($timezone)->startOfDay();

        return [
            'business_timezone' => $timezone,
            'business_day_start_utc' => $start->utc()->format('Y-m-d\\TH:i:s.u\\Z'),
            'business_day_end_utc' => $start->addDay()->utc()->format('Y-m-d\\TH:i:s.u\\Z'),
        ];
    }
}
