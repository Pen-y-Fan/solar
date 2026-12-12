<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Strategy\Services;

use App\Application\Commands\Strategy\DTOs\BatteryCalculationResult;
use App\Domain\Strategy\Exceptions\MissingBatteryValuationException;
use App\Domain\Strategy\Services\BatteryLedgerService;
use App\Domain\Strategy\ValueObjects\BatteryLedger;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\StrategyTestDto;

final class BatteryLedgerServiceTest extends TestCase
{
    private BatteryLedgerService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new BatteryLedgerService();
    }

    public function testResetPeriodIsTwoAmLondonTimeInWinterAndSummer(): void
    {
        $this->assertTrue($this->service->isResetPeriod(CarbonImmutable::parse('2026-12-12 02:00:00', 'UTC')));
        $this->assertFalse($this->service->isResetPeriod(CarbonImmutable::parse('2026-12-12 02:30:00', 'UTC')));
        $this->assertTrue($this->service->isResetPeriod(CarbonImmutable::parse('2026-07-01 01:00:00', 'UTC')));
        $this->assertFalse($this->service->isResetPeriod(CarbonImmutable::parse('2026-07-01 02:00:00', 'UTC')));
        $this->assertFalse($this->service->isResetPeriod(null));
    }

    public function testResetPeriodExistsOnceOnBothClockChangeDays(): void
    {
        $this->assertTrue($this->service->isResetPeriod(CarbonImmutable::parse('2026-03-29 01:00:00', 'UTC')));
        $this->assertTrue($this->service->isResetPeriod(CarbonImmutable::parse('2026-10-25 02:00:00', 'UTC')));
        $this->assertFalse($this->service->isResetPeriod(CarbonImmutable::parse('2026-10-25 01:00:00', 'UTC')));
    }

    public function testTwoAmSlotResetsTheRemainingEnergyBeforeChargingWithoutADischargeCost(): void
    {
        $entry = $this->service->applySlot(
            new BatteryLedger(0.4, 30.0),
            CarbonImmutable::parse('2026-12-12 02:00:00', 'UTC'),
            16.14,
            new BatteryCalculationResult(35, 1.0, 0.3, 0.0),
        );

        $this->assertTrue($entry->wasReset);
        $this->assertSame(0.0, $entry->dischargeCostPence);
        $this->assertEqualsWithDelta(1.4, $entry->ledger->storedKwh, 1e-9);
        $this->assertEqualsWithDelta(19.368, $entry->ledger->averageCostPence, 1e-9);
    }

    public function testDischargeIsCostedAtTheAverageAndPvChargingIsFree(): void
    {
        $discharge = $this->service->applySlot(
            new BatteryLedger(4.0, 19.368),
            CarbonImmutable::parse('2026-12-12 17:00:00', 'UTC'),
            37.33,
            new BatteryCalculationResult(88, 0.0, 0.0, 0.0, 0.0, 0.5),
        );

        $this->assertFalse($discharge->wasReset);
        $this->assertEqualsWithDelta(9.684, $discharge->dischargeCostPence, 1e-9);
        $this->assertEqualsWithDelta(3.5, $discharge->ledger->storedKwh, 1e-9);

        $pvCharge = $this->service->applySlot(
            $discharge->ledger,
            CarbonImmutable::parse('2026-12-12 17:30:00', 'UTC'),
            37.33,
            new BatteryCalculationResult(100, 0.0, 0.0, 0.0, 0.5, 0.0),
        );

        $this->assertSame(0.0, $pvCharge->dischargeCostPence);
        $this->assertEqualsWithDelta(3.5 * 19.368 / 4.0, $pvCharge->ledger->averageCostPence, 1e-9);
    }

    public function testMissingImportRateSkipsTheResetAndChargesAtTheCurrentAverage(): void
    {
        $entry = $this->service->applySlot(
            new BatteryLedger(1.0, 25.0),
            CarbonImmutable::parse('2026-12-12 02:00:00', 'UTC'),
            null,
            new BatteryCalculationResult(50, 1.0, 0.0, 0.0),
        );

        $this->assertFalse($entry->wasReset);
        $this->assertEqualsWithDelta(2.0, $entry->ledger->storedKwh, 1e-9);
        $this->assertEqualsWithDelta(25.0, $entry->ledger->averageCostPence, 1e-9);
    }

    public function testFallbackOpeningCostUsesTheTwoAmFluxRateWithOverhead(): void
    {
        $slots = [
            $this->slot('2026-12-11 16:00:00', 37.33),
            $this->slot('2026-12-12 02:00:00', 16.14),
            $this->slot('2026-12-12 03:00:00', 10.0),
        ];

        $this->assertEqualsWithDelta(19.368, $this->service->fallbackOpeningAverageCost($slots), 1e-9);
    }

    public function testFallbackOpeningCostUsesTheCheapestRateWhenTheTwoAmSlotIsAbsent(): void
    {
        $slots = [
            $this->slot('2026-12-11 16:00:00', 37.33),
            $this->slot('2026-12-11 19:00:00', 26.73),
        ];

        $this->assertEqualsWithDelta(26.73 * 1.2, $this->service->fallbackOpeningAverageCost($slots), 1e-9);
    }

    public function testFallbackOpeningCostIgnoresSlotsWithoutARateAndAcceptsSlotsWithoutAPeriod(): void
    {
        $slots = [
            (object) ['period' => CarbonImmutable::parse('2026-12-12 02:00:00', 'UTC'), 'import_value_inc_vat' => null],
            (object) ['period' => null, 'import_value_inc_vat' => 30.0],
            (object) ['import_value_inc_vat' => 20.0],
        ];

        $this->assertEqualsWithDelta(24.0, $this->service->fallbackOpeningAverageCost($slots), 1e-9);
    }

    public function testFallbackOpeningCostFailsClearlyWithoutAnyImportRate(): void
    {
        $this->expectException(MissingBatteryValuationException::class);
        $this->expectExceptionMessage('Battery storage cost is unknown');

        $this->service->fallbackOpeningAverageCost([(object) ['period' => null, 'import_value_inc_vat' => null]]);
    }

    private function slot(string $period, float $importRate): StrategyTestDto
    {
        $slot = new StrategyTestDto();
        $slot->period = CarbonImmutable::parse($period, 'UTC');
        $slot->import_value_inc_vat = $importRate;

        return $slot;
    }
}
