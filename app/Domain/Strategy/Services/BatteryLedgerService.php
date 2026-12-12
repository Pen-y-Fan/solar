<?php

declare(strict_types=1);

namespace App\Domain\Strategy\Services;

use App\Application\Commands\Strategy\DTOs\BatteryCalculationResult;
use App\Domain\Strategy\DTOs\BatteryLedgerEntry;
use App\Domain\Strategy\Exceptions\MissingBatteryValuationException;
use App\Domain\Strategy\ValueObjects\BatteryLedger;
use Carbon\CarbonInterface;

class BatteryLedgerService
{
    private const string TIMEZONE = 'Europe/London';

    private const string RESET_TIME = '02:00';

    /**
     * Whether the half-hour slot starts the Flux window at 02:00 London time.
     */
    public function isResetPeriod(?CarbonInterface $period): bool
    {
        return $period !== null
            && $period->toImmutable()->setTimezone(self::TIMEZONE)->format('H:i') === self::RESET_TIME;
    }

    /**
     * Apply one simulated half-hour slot to the ledger.
     *
     * At 02:00 London time the remaining energy is first revalued at the slot's import rate including the
     * efficiency overhead. The revaluation is bookkeeping only and is never part of the discharge cost.
     */
    public function applySlot(
        BatteryLedger $ledger,
        ?CarbonInterface $period,
        ?float $importRatePence,
        BatteryCalculationResult $result,
    ): BatteryLedgerEntry {
        $wasReset = $importRatePence !== null && $this->isResetPeriod($period);
        if ($wasReset) {
            $ledger = $ledger->resetToImportRate($importRatePence);
        }

        $dischargeCostPence = $ledger->dischargeCostPence($result->dischargeAmount);
        $ledger = $ledger->discharge($result->dischargeAmount);

        $ledger = $importRatePence !== null
            ? $ledger->chargeFromGrid($result->chargeAmount, $importRatePence)
            : new BatteryLedger($ledger->storedKwh + $result->chargeAmount, $ledger->averageCostPence);

        return new BatteryLedgerEntry(
            $ledger->chargeFromPv($result->pvChargeAmount),
            $dischargeCostPence,
            $wasReset,
        );
    }

    /**
     * Opening average storage cost when no value was carried over from the previous cycle.
     *
     * Uses the import rate of the 02:00 London slot (the Flux rate) including the efficiency overhead and
     * falls back to the cheapest import rate of the cycle when that slot is not part of the given slots.
     *
     * @param  iterable<int, object>  $slots  Strategy slots exposing `period` and `import_value_inc_vat`.
     *
     * @throws MissingBatteryValuationException
     */
    public function fallbackOpeningAverageCost(iterable $slots): float
    {
        $cheapestRate = null;

        foreach ($slots as $slot) {
            $rate = $slot->import_value_inc_vat ?? null;
            if ($rate === null) {
                continue;
            }

            $rate = (float) $rate;
            $period = $slot->period ?? null;
            if ($period instanceof CarbonInterface && $this->isResetPeriod($period)) {
                return BatteryLedger::storageCostForImportRate($rate);
            }

            $cheapestRate = $cheapestRate === null ? $rate : min($cheapestRate, $rate);
        }

        if ($cheapestRate === null) {
            throw MissingBatteryValuationException::noFluxRate();
        }

        return BatteryLedger::storageCostForImportRate($cheapestRate);
    }
}
