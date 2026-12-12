<?php

declare(strict_types=1);

namespace App\Domain\Strategy\ValueObjects;

use InvalidArgumentException;

/**
 * Tracks the energy stored in the battery and its weighted-average storage cost.
 *
 * Grid charging is valued at the import rate multiplied by the efficiency factor, PV charging is free
 * and discharging removes energy at the current average cost.
 */
final readonly class BatteryLedger
{
    public const float EFFICIENCY_FACTOR = 1.2;

    public function __construct(
        public float $storedKwh,
        public float $averageCostPence,
    ) {
        if (! is_finite($storedKwh) || $storedKwh < 0.0) {
            throw new InvalidArgumentException('Stored battery energy must be a non-negative number of kWh.');
        }

        if (! is_finite($averageCostPence)) {
            throw new InvalidArgumentException('Battery average storage cost must be a finite number.');
        }
    }

    public static function storageCostForImportRate(float $importRatePence): float
    {
        return $importRatePence * self::EFFICIENCY_FACTOR;
    }

    public function storedValuePence(): float
    {
        return $this->storedKwh * $this->averageCostPence;
    }

    public function chargeFromGrid(float $kwh, float $importRatePence): self
    {
        return $this->add($kwh, self::storageCostForImportRate($importRatePence));
    }

    public function chargeFromPv(float $kwh): self
    {
        return $this->add($kwh, 0.0);
    }

    /**
     * Cost in pence of the energy that discharging the given amount removes from the battery.
     */
    public function dischargeCostPence(float $kwh): float
    {
        return $this->dischargeableKwh($kwh) * $this->averageCostPence;
    }

    public function discharge(float $kwh): self
    {
        return new self($this->storedKwh - $this->dischargeableKwh($kwh), $this->averageCostPence);
    }

    /**
     * Revalue the remaining energy at the given import rate without recording a profit or loss.
     */
    public function resetToImportRate(float $importRatePence): self
    {
        return new self($this->storedKwh, self::storageCostForImportRate($importRatePence));
    }

    private function add(float $kwh, float $costPencePerKwh): self
    {
        $this->assertAmount($kwh);

        if ($kwh === 0.0) {
            return $this;
        }

        $storedKwh = $this->storedKwh + $kwh;

        return new self($storedKwh, ($this->storedValuePence() + $kwh * $costPencePerKwh) / $storedKwh);
    }

    private function dischargeableKwh(float $kwh): float
    {
        $this->assertAmount($kwh);

        return min($kwh, $this->storedKwh);
    }

    private function assertAmount(float $kwh): void
    {
        if (! is_finite($kwh) || $kwh < 0.0) {
            throw new InvalidArgumentException('Battery energy amounts must be non-negative numbers of kWh.');
        }
    }
}
