<?php

namespace App\Domain\Energy\Models;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Historical Outgoing Octopus export cost, used only for intervals without a stored account rate
 */
class OutgoingOctopus
{
    // Export cost from 1-March-2026 until the tariff changed on 9-November-2026 is 12p
    public const float EXPORT_COST = 12.0;

    // The export rate between 8 July 2025 and before 1-March-2026 is 15p
    public const float EXPORT_COST_TO_MAR_2026 = 15.0;

    public static function getRate(CarbonInterface $date, ?float $modelValue = null): float
    {
        return $modelValue ?? self::historicalRate($date) ?? 0.0;
    }

    /**
     * The fixed Outgoing Octopus rate that applied on the given date, or null outside the Outgoing tariff.
     */
    public static function historicalRate(CarbonInterface $date): ?float
    {
        $ninthNovember2026 = Carbon::createFromFormat('Y-m-d', '2026-11-09', 'Europe/London')->startOfDay();
        $firstMarch2026 = Carbon::createFromFormat('Y-m-d', '2026-03-01', 'UTC')->startOfDay();
        $eighthJuly2025 = Carbon::createFromFormat('Y-m-d', '2025-07-08', 'UTC')->startOfDay();

        if ($date->isAfter($ninthNovember2026) || $date->equalTo($ninthNovember2026)) {
            return null;
        }

        if ($date->isAfter($firstMarch2026) || $date->equalTo($firstMarch2026)) {
            return self::EXPORT_COST;
        }

        if ($date->isAfter($eighthJuly2025) || $date->equalTo($eighthJuly2025)) {
            return self::EXPORT_COST_TO_MAR_2026;
        }

        return null;
    }
}
