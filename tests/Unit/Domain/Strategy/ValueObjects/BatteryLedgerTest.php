<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Strategy\ValueObjects;

use App\Domain\Strategy\ValueObjects\BatteryLedger;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BatteryLedgerTest extends TestCase
{
    private const float FLUX_RATE = 16.14;

    private const float STANDARD_RATE = 26.73;

    public function testGridChargingAddsTheEfficiencyOverheadToTheAverageCost(): void
    {
        $ledger = (new BatteryLedger(0.0, 0.0))->chargeFromGrid(5.0, self::FLUX_RATE);

        $this->assertEqualsWithDelta(5.0, $ledger->storedKwh, 1e-9);
        $this->assertEqualsWithDelta(19.368, $ledger->averageCostPence, 1e-9);
        $this->assertEqualsWithDelta(96.84, $ledger->storedValuePence(), 1e-9);
    }

    public function testDischargeRemovesEnergyAtTheCurrentAverage(): void
    {
        $ledger = new BatteryLedger(5.0, 19.368);

        $this->assertEqualsWithDelta(38.736, $ledger->dischargeCostPence(2.0), 1e-9);

        $discharged = $ledger->discharge(2.0);

        $this->assertEqualsWithDelta(3.0, $discharged->storedKwh, 1e-9);
        $this->assertEqualsWithDelta(19.368, $discharged->averageCostPence, 1e-9);
        $this->assertEqualsWithDelta(5.0, $ledger->storedKwh, 1e-9, 'The ledger is immutable');
    }

    public function testGridTopUpProducesTheWeightedAverageFromTheFeatureExample(): void
    {
        $ledger = (new BatteryLedger(5.0, 19.368))
            ->discharge(2.0)
            ->chargeFromGrid(2.0, self::STANDARD_RATE);

        $this->assertEqualsWithDelta(5.0, $ledger->storedKwh, 1e-9);
        $this->assertEqualsWithDelta((3 * 19.368 + 2 * 32.076) / 5, $ledger->averageCostPence, 1e-9);
        $this->assertLessThan(37.33, $ledger->averageCostPence, 'Using the battery still beats the peak rate');
    }

    public function testPvTopUpReducesTheAverageCost(): void
    {
        $ledger = (new BatteryLedger(5.0, 19.368))
            ->discharge(2.0)
            ->chargeFromPv(2.0);

        $this->assertEqualsWithDelta(5.0, $ledger->storedKwh, 1e-9);
        $this->assertEqualsWithDelta((3 * 19.368) / 5, $ledger->averageCostPence, 1e-9);
    }

    public function testResetRevaluesRemainingEnergyAtTheFluxRateWithOverhead(): void
    {
        $ledger = (new BatteryLedger(0.4, 31.5))->resetToImportRate(self::FLUX_RATE);

        $this->assertEqualsWithDelta(0.4, $ledger->storedKwh, 1e-9);
        $this->assertEqualsWithDelta(19.368, $ledger->averageCostPence, 1e-9);
    }

    public function testDischargeIsLimitedToTheStoredEnergy(): void
    {
        $ledger = new BatteryLedger(1.0, 20.0);

        $this->assertEqualsWithDelta(20.0, $ledger->dischargeCostPence(3.0), 1e-9);
        $this->assertSame(0.0, $ledger->discharge(3.0)->storedKwh);
    }

    public function testZeroChargeLeavesTheLedgerUnchangedEvenWhenEmpty(): void
    {
        $ledger = new BatteryLedger(0.0, 12.0);

        $this->assertSame($ledger, $ledger->chargeFromGrid(0.0, 50.0));
        $this->assertSame($ledger, $ledger->chargeFromPv(0.0));
    }

    public function testNegativeImportRatesLowerTheAverageCost(): void
    {
        $ledger = (new BatteryLedger(1.0, 10.0))->chargeFromGrid(1.0, -5.0);

        $this->assertEqualsWithDelta(2.0, $ledger->averageCostPence, 1e-9);
    }

    public function testNegativeStoredEnergyIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new BatteryLedger(-0.1, 10.0);
    }

    public function testNonFiniteStoredEnergyIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new BatteryLedger(INF, 10.0);
    }

    public function testNonFiniteChargeAmountIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new BatteryLedger(1.0, 10.0))->chargeFromPv(NAN);
    }

    public function testNonFiniteAverageCostIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new BatteryLedger(1.0, NAN);
    }

    public function testNegativeAmountsAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new BatteryLedger(1.0, 10.0))->discharge(-1.0);
    }
}
