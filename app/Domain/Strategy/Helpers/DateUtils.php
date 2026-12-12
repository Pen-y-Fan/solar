<?php

namespace App\Domain\Strategy\Helpers;

use Illuminate\Support\Carbon;

class DateUtils
{
    /**
     * Strategy cycle for the given Europe/London date as a half-open UTC range [start, end).
     *
     * The cycle runs from 16:00 the previous day to 16:00 on the given day in London time, so it holds
     * 48 half-hour slots on a normal day and 46 or 50 when the clocks change.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function calculateDateRange1600to1600(?string $date): array
    {
        $dateStr = $date ?: Carbon::now('Europe/London')->format('Y-m-d');
        $day = Carbon::parse($dateStr, 'Europe/London');
        $start = $day->copy()->subDay()->setTime(16, 0)->timezone('UTC');
        $end = $day->copy()->setTime(16, 0)->timezone('UTC');

        return [$start, $end];
    }
}
