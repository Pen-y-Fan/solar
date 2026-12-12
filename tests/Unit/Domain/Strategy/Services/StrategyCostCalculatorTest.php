<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Strategy\Services;

use App\Domain\Forecasting\Models\Forecast;
use App\Domain\Strategy\DTOs\StrategyCostCalculatorRequest;
use App\Domain\Strategy\Enums\StrategyType;
use App\Domain\Strategy\Exceptions\MissingBatteryValuationException;
use App\Domain\Strategy\Services\StrategyCostCalculator;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;
use Carbon\CarbonImmutable;
use Tests\Fixtures\StrategyTestDto;

final class StrategyCostCalculatorTest extends TestCase
{
    private StrategyCostCalculator $calculator;
    private Collection $strategies;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calculator = new StrategyCostCalculator();

        $forecast = new Forecast();
        $forecast->pv_estimate = 0.2;

        $strategy = new StrategyTestDto();
        $strategy->period = CarbonImmutable::now();
        $strategy->strategy1 = false;
        $strategy->consumption_manual = 0.5;
        $strategy->import_value_inc_vat = 0.35;
        $strategy->export_value_inc_vat = 0.15;

        $strategy->forecast = $forecast;

        $this->strategies = collect([
            $strategy
        ]);
    }

    public function testCalculateTotalCostStub(): void
    {
        $this->strategies[0]->import_value_inc_vat = 0.3;

        $result = $this->calculator->calculateTotalCost(new StrategyCostCalculatorRequest($this->strategies, 10));

        $this->assertSame(10, $result->endBattery, "Battery start is 10, with no charging");
        $this->assertCount(1, $result->batteryResults);
        $this->assertEqualsWithDelta(
            0.4,
            $result->batteryResults[0]->importAmount,
            0.01,
            "Expected import with no charging 0.2/2 = 0.1 - 0.5 = 0.4"
        );
        $this->assertEqualsWithDelta(
            0.12,
            $result->totalCost,
            0.001,
            "Expected total cost with no charging 0.4 x £0.30 = 0.12"
        );
    }

    public function testCalculateTotalCostSinglePeriodNoCharging(): void
    {
        $result = $this->calculator->calculateTotalCost(new StrategyCostCalculatorRequest($this->strategies, 100));

        // Expected: pv/2 = 0.1, cons=0.5, diff=-0.4, battery 4.0 -0.4 =3.6 =90%, import=0, export=0, cost=0
        $this->assertGreaterThanOrEqual(
            90,
            $result->endBattery,
            "Battery start is 100, with no charging"
        );
        $this->assertEqualsWithDelta(0.0, $result->totalCost, 1e-6, "The battery should be used");
        $this->assertCount(1, $result->batteryResults);
        $this->assertEqualsWithDelta(90.0, $result->batteryResults[0]->batteryPercentage, 1e-6);
    }

    public function testCashCostStaysSeparateFromTheEfficiencyAwareComparisonCost(): void
    {
        $charge = $this->slot('2026-12-12 02:00:00', charging: true, consumption: 0.0, importRate: 16.14);
        $peak = $this->slot('2026-12-12 17:00:00', charging: false, consumption: 0.5, importRate: 37.33);

        $result = $this->calculator->calculateTotalCost(
            new StrategyCostCalculatorRequest(
                $this->strategies([$charge, $peak]),
                10,
                StrategyType::ManualStrategy,
                30.0,
            )
        );

        $this->assertEqualsWithDelta(16.14, $result->totalCost, 1e-9, 'Cash: 1 kWh grid charge at 16.14p');
        $this->assertEqualsWithDelta(
            9.684,
            $result->comparisonCost,
            1e-9,
            'Comparison: 0.5 kWh discharged at 16.14p x 1.2, the charge itself is not counted twice'
        );
        $this->assertFalse($result->usedFallbackValuation);
        $this->assertEqualsWithDelta(19.368, $result->endBatteryAverageCost, 1e-9);
        $this->assertEqualsWithDelta(19.368, $result->batteryResults[0]->averageStorageCost, 1e-9);
        $this->assertEqualsWithDelta(0.5, $result->batteryResults[1]->dischargeAmount, 1e-9);
        $this->assertEqualsWithDelta(19.368, $result->batteryResults[1]->averageStorageCost, 1e-9);
    }

    public function testCarriedAverageIsUsedUntilTheTwoAmResetWithoutProfitOrLoss(): void
    {
        $evening = $this->slot('2026-12-11 19:00:00', charging: false, consumption: 0.5, importRate: 26.73);
        $reset = $this->slot('2026-12-12 02:00:00', charging: false, consumption: 0.0, importRate: 16.14);
        $morning = $this->slot('2026-12-12 07:00:00', charging: false, consumption: 0.5, importRate: 26.73);

        $result = $this->calculator->calculateTotalCost(
            new StrategyCostCalculatorRequest(
                $this->strategies([$evening, $reset, $morning]),
                100,
                StrategyType::ManualStrategy,
                25.0,
            )
        );

        $this->assertEqualsWithDelta(0.0, $result->totalCost, 1e-9);
        $this->assertEqualsWithDelta(
            0.5 * 25.0 + 0.5 * 19.368,
            $result->comparisonCost,
            1e-9,
            'Discharge before 02:00 uses the carried average, afterwards the Flux rate x 1.2'
        );
        $this->assertEqualsWithDelta(25.0, $result->batteryResults[0]->averageStorageCost, 1e-9);
        $this->assertEqualsWithDelta(19.368, $result->batteryResults[1]->averageStorageCost, 1e-9);
        $this->assertEqualsWithDelta(19.368, $result->endBatteryAverageCost, 1e-9);
    }

    public function testPvChargingLowersTheAverageAndExportCreditsBothTotals(): void
    {
        $sunny = $this->slot('2026-06-12 11:00:00', charging: false, consumption: 0.0, importRate: 26.73, pv: 3.0);
        $sunny->export_value_inc_vat = 11.1;

        $result = $this->calculator->calculateTotalCost(
            new StrategyCostCalculatorRequest($this->strategies([$sunny]), 75, StrategyType::ManualStrategy, 20.0)
        );

        $this->assertEqualsWithDelta(1.0, $result->batteryResults[0]->pvChargeAmount, 1e-9);
        $this->assertEqualsWithDelta(0.5, $result->batteryResults[0]->exportAmount, 1e-9);
        $this->assertEqualsWithDelta(3.0 * 20.0 / 4.0, $result->endBatteryAverageCost, 1e-9);
        $this->assertEqualsWithDelta(-5.55, $result->totalCost, 1e-9);
        $this->assertEqualsWithDelta(-5.55, $result->comparisonCost, 1e-9);
    }

    public function testMissingCarriedAverageFallsBackToTheFluxRateAndIsFlagged(): void
    {
        $evening = $this->slot('2026-12-11 19:00:00', charging: false, consumption: 0.5, importRate: 26.73);
        $flux = $this->slot('2026-12-12 02:00:00', charging: false, consumption: 0.0, importRate: 16.14);

        $result = $this->calculator->calculateTotalCost(
            new StrategyCostCalculatorRequest($this->strategies([$evening, $flux]), 100)
        );

        $this->assertTrue($result->usedFallbackValuation);
        $this->assertEqualsWithDelta(0.5 * 19.368, $result->comparisonCost, 1e-9);
    }

    public function testMissingCarriedAverageAndImportRatesFailsClearly(): void
    {
        $slot = (object) [
            'period' => CarbonImmutable::parse('2026-12-12 02:00:00', 'UTC'),
            'strategy_manual' => false,
            'consumption_manual' => 0.5,
            'import_value_inc_vat' => null,
            'export_value_inc_vat' => null,
            'forecast' => null,
        ];

        $this->expectException(MissingBatteryValuationException::class);

        $this->calculator->calculateTotalCost(new StrategyCostCalculatorRequest($this->strategies([$slot]), 100));
    }

    /**
     * @param  list<object>  $slots
     */
    private function strategies(array $slots): Collection
    {
        return new Collection($slots);
    }

    private function slot(
        string $period,
        bool $charging,
        float $consumption,
        float $importRate,
        float $pv = 0.0,
    ): StrategyTestDto {
        $forecast = new Forecast();
        $forecast->pv_estimate = $pv;

        $slot = new StrategyTestDto();
        $slot->period = CarbonImmutable::parse($period, 'UTC');
        $slot->strategy_manual = $charging;
        $slot->consumption_manual = $consumption;
        $slot->import_value_inc_vat = $importRate;
        $slot->export_value_inc_vat = 0.0;
        $slot->forecast = $forecast;

        return $slot;
    }
}
