<?php

declare(strict_types=1);

namespace App\Domain\Strategy\DTOs;

use App\Domain\Strategy\ValueObjects\BatteryLedger;

final readonly class BatteryLedgerEntry
{
    /**
     * @param  BatteryLedger  $ledger  Closing ledger of the half-hour slot.
     * @param  float  $dischargeCostPence  Storage cost in pence of the energy discharged during the slot.
     * @param  bool  $wasReset  Whether the average cost was reset to the Flux rate before the slot.
     */
    public function __construct(
        public BatteryLedger $ledger,
        public float $dischargeCostPence,
        public bool $wasReset,
    ) {
    }
}
