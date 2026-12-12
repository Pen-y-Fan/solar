<?php

namespace App\Domain\Strategy\DTOs;

use App\Application\Commands\Strategy\DTOs\BatteryCalculationResult;
use Illuminate\Support\Collection;

class StrategyCostCalculatorResult
{
    /**
     * @param float $totalCost Cash cost in pence: grid imports and grid charging less export credit.
     * @param int $endBattery
     * @param Collection<BatteryCalculationResult> $batteryResults
     * @param float $comparisonCost Efficiency-aware cost in pence used to compare strategies: household imports
     *                              plus the storage cost of discharged battery energy less export credit.
     * @param float $endBatteryAverageCost Average cost (pence per kWh) of the energy stored at the end.
     * @param bool $usedFallbackValuation Whether the opening battery value was initialised from the Flux rate
     *                                    because no value was carried over from the previous cycle.
     */
    public function __construct(
        public float $totalCost,
        public int $endBattery,
        public Collection $batteryResults,
        public float $comparisonCost = 0.0,
        public float $endBatteryAverageCost = 0.0,
        public bool $usedFallbackValuation = false,
    ) {
    }
}
