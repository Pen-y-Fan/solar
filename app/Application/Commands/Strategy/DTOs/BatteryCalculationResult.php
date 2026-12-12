<?php

declare(strict_types=1);

namespace App\Application\Commands\Strategy\DTOs;

final readonly class BatteryCalculationResult
{
    /**
     * @param  float  $chargeAmount  kWh charged into the battery from the grid.
     * @param  float  $importAmount  kWh imported for household consumption.
     * @param  float  $pvChargeAmount  kWh charged into the battery from PV.
     * @param  float  $dischargeAmount  kWh taken out of the battery.
     * @param  float|null  $averageStorageCost  Closing average cost of stored energy in pence per kWh.
     */
    public function __construct(
        public int $batteryPercentage,
        public float $chargeAmount,
        public float $importAmount,
        public float $exportAmount,
        public float $pvChargeAmount = 0.0,
        public float $dischargeAmount = 0.0,
        public ?float $averageStorageCost = null,
    ) {
    }

    public function withAverageStorageCost(float $averageStorageCost): self
    {
        return new self(
            $this->batteryPercentage,
            $this->chargeAmount,
            $this->importAmount,
            $this->exportAmount,
            $this->pvChargeAmount,
            $this->dischargeAmount,
            $averageStorageCost,
        );
    }
}
