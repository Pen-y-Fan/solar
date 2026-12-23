<?php

declare(strict_types=1);

namespace Tests\Feature\Domain\Strategy;

use App\Domain\Energy\Models\AgileExport;
use App\Domain\Energy\Models\AgileImport;
use App\Domain\Energy\Repositories\InverterRepositoryInterface;
use App\Domain\Energy\ValueObjects\InverterConsumptionData;
use App\Domain\Forecasting\Models\Forecast;
use App\Domain\Strategy\Actions\GenerateStrategyAction;
use App\Domain\Strategy\Models\Strategy;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Carbon\CarbonPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Mockery;
use Tests\TestCase;

final class GenerateStrategyActionExecuteTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function bindInverterRepoReturning(Collection $avg, Collection $week): void
    {
        $stub = new class ($avg, $week) implements InverterRepositoryInterface {
            public function __construct(private Collection $avg, private Collection $week)
            {
            }

            public function getAverageConsumptionByTime(CarbonInterface $startDate): Collection
            {
                return $this->avg;
            }

            public function getConsumptionForDateRange(CarbonInterface $startDate, CarbonInterface $endDate): Collection
            {
                return $this->week;
            }
        };

        $this->app->instance(InverterRepositoryInterface::class, $stub);
    }

    private function makeConsumption(string $his, float $val): InverterConsumptionData
    {
        return new InverterConsumptionData(time: $his, value: $val);
    }

    public function testExecuteCreatesStrategiesWithVoConsistentFields(): void
    {
        // Arrange
        // Set in BST to confirm UTC conversion works.
        $start = CarbonImmutable::create(2025, 7, 1, 16, 00, 0, 'Europe/London')
            ->timezone('UTC');

        $this->generateForecastData($start);
        $this->generateAgileData($start);
        $this->generateConsumptionData($start);

        $action = app(GenerateStrategyAction::class);
        // The filter for 'tomorrow' starts from 16:00 today to 16:00 the next day, add a day
        $action->filter = $start->clone()->addDay()->format('Y-m-d');

        $lowPeriods = [
            'nightCheap1' => $start->clone()->setTime(21, 00), // Remember UTC,
            'nightCheap2' => $start->clone()->setTime(22, 30),
            'nightCheap3' => $start->clone()->addDay()->setTime(03, 30),
            'dayCheap1' => $start->clone()->addDay()->setTime(11, 30),
            'dayCheap2' => $start->clone()->addDay()->setTime(13, 30),
            'dayCheap3' => $start->clone()->addDay()->setTime(14, 30),
        ];

        // Act
        $result = $action->execute();

        // Assert
        $this->assertStringStartsWith('48 strategies generated', $result->getMessage());
        $this->assertTrue($result->isSuccess(), 'ActionResult should be ok');
        $this->assertStringContainsString('battery efficiency', strtolower((string) $result->getMessage()));

        // Assert all 48 strategies persisted
        $this->assertDatabaseCount(Strategy::class, 48);

        foreach ($lowPeriods as $key => $period) {
            $lowStrategy = Strategy::where('period', $period)->firstOrFail();
            $this->assertTrue($lowStrategy->strategy_manual, sprintf('Low period %s should be charging', $key));
            $this->assertTrue($lowStrategy->strategy1, sprintf('Low period %s should be charging', $key));
        }

        // Load back and assert VO-consistent fields
        $s1 = Strategy::where('period', $start)->firstOrFail();
        $s2 = Strategy::where('period', $start->addMinutes(30))->firstOrFail();

        $this->assertEqualsWithDelta(50.00, $s1->import_value_inc_vat, 1e-6);
        $this->assertEqualsWithDelta(5.00, $s1->export_value_inc_vat, 1e-6);
        $this->assertEqualsWithDelta(50.00, $s2->import_value_inc_vat, 1e-6);
        $this->assertEqualsWithDelta(5.00, $s2->export_value_inc_vat, 1e-6);
        $this->assertFalse($s1->strategy1);
        $this->assertFalse($s1->strategy2);
        $this->assertFalse($s1->strategy_manual);
        $this->assertFalse($s2->strategy1);
        $this->assertFalse($s2->strategy2);
        $this->assertFalse($s2->strategy_manual);

        // Consumption fields saved from repository data
        $this->assertEqualsWithDelta(0.5, $s1->consumption_average, 1e-6);
        $this->assertEqualsWithDelta(0.4, $s1->consumption_last_week, 1e-6);

        // CostData VO derived costs available via accessor
        $cd1 = $s1->getCostDataValueObject();
        $this->assertEqualsWithDelta(25, $cd1->consumptionAverageCost, 1e-6);

        // No charge at expensive rates
        $expensiveStrategies = Strategy::where('import_value_inc_vat', 50.0)->get();
        $this->assertCount(6, $expensiveStrategies);
        foreach ($expensiveStrategies as $strategy) {
            $this->assertFalse(
                $strategy->strategy1,
                sprintf('Expensive period %s should not be charging', $strategy->period->format('Y-m-d H:i'))
            );
        }

        $strategyLast = Strategy::orderBy('period', 'desc')->firstOrFail();
        $this->assertGreaterThanOrEqual(
            90,
            $strategyLast->battery_percentage_manual,
            'The battery should be over 90% before 4pm'
        );
        $this->assertTrue($strategyLast->strategy_manual, 'The last strategy should charge before 4pm');
        $this->assertTrue($strategyLast->strategy1, 'The last strategy should charge before 4pm');
        $this->assertTrue($strategyLast->strategy2, 'The last strategy should charge before 4pm');
        $this->assertNotNull($strategyLast->battery_discharge_cost);
    }

    public function testGeneratedStrategiesNeverChargeDuringThePeakPeriod(): void
    {
        $start = CarbonImmutable::parse('2026-12-12 16:00:00', 'Europe/London')->utc();
        $this->seedFluxCycle($start, 48);

        AgileImport::query()
            ->where('valid_from', '>=', $start)
            ->where('valid_from', '<', $start->addHours(3))
            ->update(['value_exc_vat' => 1.0, 'value_inc_vat' => 1.0]);

        $action = app(GenerateStrategyAction::class);
        $action->filter = '2026-12-13';
        $result = $action->execute();

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());

        $peakStrategies = Strategy::query()
            ->where('period', '>=', $start)
            ->where('period', '<', $start->addHours(3))
            ->get();

        $this->assertCount(6, $peakStrategies);
        foreach ($peakStrategies as $strategy) {
            $this->assertFalse($strategy->strategy1);
            $this->assertFalse($strategy->strategy2);
            $this->assertFalse($strategy->strategy_manual);
        }
    }

    public function testGenerationPreservesAnExplicitManualDischargeChoice(): void
    {
        $start = CarbonImmutable::parse('2026-12-12 16:00:00', 'Europe/London')->utc();
        $this->seedFluxCycle($start, 48);

        $action = app(GenerateStrategyAction::class);
        $action->filter = '2026-12-13';
        $firstResult = $action->execute();
        $this->assertTrue($firstResult->isSuccess(), (string) $firstResult->getMessage());

        $manualCharge = Strategy::query()->where('strategy_manual', true)->firstOrFail();
        $manualCharge->strategy_manual = false;
        $manualCharge->save();

        $secondResult = $action->execute();

        $this->assertTrue($secondResult->isSuccess(), (string) $secondResult->getMessage());
        $this->assertFalse($manualCharge->fresh()->strategy_manual);
    }

    public function testExecuteReturnsFailureWhenNoForecasts(): void
    {
        $this->bindInverterRepoReturning(collect(), collect());

        $action = app(GenerateStrategyAction::class);
        $action->filter = 'today';
        $result = $action->execute();

        $this->assertFalse($result->isSuccess());
        $this->assertDatabaseCount(Strategy::class, 0);
    }

    public function testExecuteReturnsFailureWhenNoAverageConsumption(): void
    {
        // Seed a forecast but make repo return no averages
        $f = Forecast::factory()->create([
            'period_end' => now()->setTimezone('Europe/London')->startOfDay()->setTimezone('UTC')->addMinutes(30),
            'pv_estimate' => 0.0,
            'pv_estimate10' => 0.0,
            'pv_estimate90' => 0.0,
        ]);
        AgileImport::create([
            'valid_from' => $f->period_end,
            'valid_to' => $f->period_end->clone()->addMinutes(30),
            'value_exc_vat' => 0.00,
            'value_inc_vat' => 10.00,
        ]);

        $this->bindInverterRepoReturning(collect(), collect());

        $action = app(GenerateStrategyAction::class);
        $action->filter = 'today';
        $result = $action->execute();

        $this->assertFalse($result->isSuccess());
        $this->assertDatabaseCount(Strategy::class, 0);
    }

    public function testAutumnClockChangeCycleGeneratesFiftySlotsAndExcludesTheNextCycle(): void
    {
        $start = CarbonImmutable::parse('2026-10-24 16:00:00', 'Europe/London')->utc();
        $end = CarbonImmutable::parse('2026-10-25 16:00:00', 'Europe/London')->utc();
        $this->seedFluxCycle($start, 52);

        $action = app(GenerateStrategyAction::class);
        $action->filter = '2026-10-25';
        $result = $action->execute();

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        $this->assertStringStartsWith('50 strategies generated', (string) $result->getMessage());
        $this->assertDatabaseCount(Strategy::class, 50);
        $this->assertSame(
            $end->subMinutes(30)->format('Y-m-d H:i:s'),
            Strategy::query()->orderByDesc('period')->firstOrFail()->period->format('Y-m-d H:i:s'),
        );
        $this->assertSame(0, Strategy::query()->where('period', '>=', $end)->count());
    }

    public function testSpringClockChangeCycleGeneratesFortySixSlots(): void
    {
        $start = CarbonImmutable::parse('2026-03-28 16:00:00', 'Europe/London')->utc();
        $this->seedFluxCycle($start, 52);

        $action = app(GenerateStrategyAction::class);
        $action->filter = '2026-03-29';
        $result = $action->execute();

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        $this->assertStringStartsWith('46 strategies generated', (string) $result->getMessage());
        $this->assertDatabaseCount(Strategy::class, 46);
    }

    public function testPreviousCycleBatteryValueIsCarriedIntoTheNextCycleAndPersisted(): void
    {
        $start = CarbonImmutable::parse('2026-12-11 16:00:00', 'Europe/London')->utc();
        $this->seedFluxCycle($start, 48);
        Strategy::factory()->create([
            'period' => $start->subMinutes(30),
            'battery_percentage_manual' => 100,
            'battery_average_cost' => 25.0,
        ]);

        $action = app(GenerateStrategyAction::class);
        $action->filter = '2026-12-12';
        $result = $action->execute();

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        $this->assertStringNotContainsString('initialised from the Flux rate', (string) $result->getMessage());
        $this->assertFalse($action->usedFallbackBatteryValuation);

        $first = Strategy::query()->where('period', $start)->firstOrFail();
        $this->assertEqualsWithDelta(25.0, $first->battery_average_cost, 1e-4, 'Carried from the previous cycle');

        $reset = Strategy::query()->where('period', '2026-12-12 02:00:00')->firstOrFail();
        $this->assertEqualsWithDelta(16.14 * 1.2, $reset->battery_average_cost, 1e-4, 'Reset to the Flux rate');

        $last = Strategy::query()->orderByDesc('period')->firstOrFail();
        $this->assertNotNull($last->battery_average_cost);
        $this->assertGreaterThanOrEqual(16.14 * 1.2 - 1e-4, $last->battery_average_cost);
        $this->assertNotNull($action->baselineComparisonCost);
        $this->assertNotNull($action->optimizedComparisonCost);
        $this->assertNotEquals($action->baselineCost, $action->baselineComparisonCost);
    }

    public function testMissingPreviousBatteryValueFallsBackToTheFluxRateVisibly(): void
    {
        $start = CarbonImmutable::parse('2026-12-11 16:00:00', 'Europe/London')->utc();
        $this->seedFluxCycle($start, 48);

        $action = app(GenerateStrategyAction::class);
        $action->filter = '2026-12-12';
        $result = $action->execute();

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        $this->assertStringContainsString(
            'Battery storage cost was initialised from the Flux rate',
            (string) $result->getMessage(),
        );
        $this->assertTrue($action->usedFallbackBatteryValuation);

        $first = Strategy::query()->where('period', $start)->firstOrFail();
        $this->assertEqualsWithDelta(16.14 * 1.2, $first->battery_average_cost, 1e-4);
    }

    public function testGeneratedSlotsCarryTheStoredTariffRates(): void
    {
        $start = CarbonImmutable::parse('2026-12-12 16:00:00', 'Europe/London')->utc();
        $this->seedFluxCycle($start, 48);

        $action = app(GenerateStrategyAction::class);
        $action->filter = '2026-12-13';
        $result = $action->execute();

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        $this->assertSame(
            ['16.14' => 6, '26.73' => 36, '37.33' => 6],
            Strategy::query()
                ->orderBy('import_value_inc_vat')
                ->pluck('import_value_inc_vat')
                ->map(static fn (float $rate): string => number_format($rate, 2))
                ->countBy()
                ->all(),
        );
        $this->assertEqualsWithDelta(
            16.14,
            Strategy::query()->where('period', '2026-12-13 02:00:00')->firstOrFail()->import_value_inc_vat,
            1e-6,
        );
        $this->assertEqualsWithDelta(
            37.33,
            Strategy::query()->where('period', '2026-12-12 18:30:00')->firstOrFail()->import_value_inc_vat,
            1e-6,
        );
        $this->assertSame(48, Strategy::query()->where('export_value_inc_vat', 11.1)->count());
    }

    public function testMissingImportRatesFailClearlyInsteadOfPricingSlotsAtZero(): void
    {
        $start = CarbonImmutable::parse('2026-12-12 16:00:00', 'Europe/London')->utc();
        $this->seedFluxCycle($start, 48);
        AgileImport::query()->where('valid_from', '>=', '2026-12-12 23:00:00')->delete();

        $action = app(GenerateStrategyAction::class);
        $action->filter = '2026-12-13';
        $result = $action->execute();

        $this->assertFalse($result->isSuccess());
        $this->assertSame(GenerateStrategyAction::MISSING_RATES, $result->getCode());
        $this->assertSame(
            'No Octopus tariff rate is stored for 34 of the 48 half-hour slots, from Sat 12th Dec 23:00.',
            $result->getMessage(),
        );
        $this->assertDatabaseCount(Strategy::class, 0);
    }

    public function testMissingExportRatesFailOnceTheFixedOutgoingTariffNoLongerApplies(): void
    {
        $start = CarbonImmutable::parse('2026-12-12 16:00:00', 'Europe/London')->utc();
        $this->seedFluxCycle($start, 48);
        AgileExport::query()->where('valid_from', '2026-12-13 10:00:00')->delete();

        $action = app(GenerateStrategyAction::class);
        $action->filter = '2026-12-13';
        $result = $action->execute();

        $this->assertFalse($result->isSuccess());
        $this->assertSame(GenerateStrategyAction::MISSING_RATES, $result->getCode());
        $this->assertSame(
            'No Octopus tariff rate is stored for 1 of the 48 half-hour slots, from Sun 13th Dec 10:00.',
            $result->getMessage(),
        );
        $this->assertDatabaseCount(Strategy::class, 0);
    }

    public function testMissingExportRatesUseTheFixedOutgoingRateWhileThatTariffApplied(): void
    {
        $start = CarbonImmutable::parse('2026-10-05 16:00:00', 'Europe/London')->utc();
        $this->seedFluxCycle($start, 48);
        AgileExport::query()->delete();

        $action = app(GenerateStrategyAction::class);
        $action->filter = '2026-10-06';
        $result = $action->execute();

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        $this->assertNull($result->getCode());
        $this->assertSame(48, Strategy::query()->where('export_value_inc_vat', 12.0)->count());
    }

    public function testAFailureForAnotherReasonIsNotReportedAsMissingRates(): void
    {
        $this->bindInverterRepoReturning(collect(), collect());

        $action = app(GenerateStrategyAction::class);
        $action->filter = '2026-12-13';
        $result = $action->execute();

        $this->assertFalse($result->isSuccess());
        $this->assertNull($result->getCode());
    }

    /**
     * Seed forecasts, Flux-shaped import/export rates and flat consumption for consecutive half-hour slots.
     */
    private function seedFluxCycle(CarbonImmutable $start, int $slots): void
    {
        $forecasts = [];
        $imports = [];
        $exports = [];
        $consumption = collect();

        for ($slot = 0; $slot < $slots; $slot++) {
            $period = $start->addMinutes(30 * $slot);
            $londonTime = $period->setTimezone('Europe/London')->format('H:i');
            $importRate = match (true) {
                $londonTime >= '02:00' && $londonTime < '05:00' => 16.14,
                $londonTime >= '16:00' && $londonTime < '19:00' => 37.33,
                default => 26.73,
            };

            $forecasts[] = [
                'period_end' => $period,
                'pv_estimate' => 0.0,
                'pv_estimate10' => 0.0,
                'pv_estimate90' => 0.0,
            ];
            $imports[] = [
                'valid_from' => $period,
                'valid_to' => $period->addMinutes(30),
                'value_exc_vat' => $importRate / 1.05,
                'value_inc_vat' => $importRate,
            ];
            $exports[] = [
                'valid_from' => $period,
                'valid_to' => $period->addMinutes(30),
                'value_exc_vat' => 11.1,
                'value_inc_vat' => 11.1,
            ];
        }

        foreach (new CarbonPeriod($start->startOfDay(), '30 minutes', 48) as $time) {
            $consumption->add($this->makeConsumption($time->format('H:i:s'), 0.1));
        }

        Forecast::upsert($forecasts, 'period_end');
        AgileImport::upsert($imports, 'valid_from');
        AgileExport::upsert($exports, 'valid_from');
        $this->bindInverterRepoReturning($consumption, $consumption);
    }

    private function generateForecastData(CarbonImmutable $start): void
    {
        $forecastData = [];
        $baseForecast = [
            'period_end' => null,
            'pv_estimate' => 0.5,
            'pv_estimate10' => 0.0,
            'pv_estimate90' => 0.0,
        ];

        $pvOffset = 0;
        $nightStart = $start->clone()->addHours(5); // 21:00
        $nightEnd = $nightStart->clone()->addHours(8);
        $midday = $nightEnd->clone()->addHours(6);

        // create 48 periods using CarbonPeriod 30 min intervals starting from $start, ending one day later
        $periods = new CarbonPeriod($start, '30 minutes', 48);
        foreach ($periods as $period) {
            if ($period > $nightEnd) {
                $pvOffset += $period > $midday ? -0.1 : 0.1;
            }

            $baseForecast['pv_estimate'] = $pvOffset;
            $baseForecast['period_end'] = $period;
            $forecastData[] = $baseForecast;
        }

        $result = Forecast::upsert($forecastData, 'period_end');

        $forecasts = Forecast::count();

        $this->assertSame(48, $result);
        $this->assertSame(48, $forecasts, 'Should be 48');
    }

    private function generateAgileData(CarbonImmutable $start): void
    {
        $agileImportData = [];
        $agileExportData = [];

        $baseAgileImport = [
            'valid_from' => null,
            'valid_to' => null,
            'value_exc_vat' => 0.00,
            'value_inc_vat' => 10.00,
        ];

        $baseAgileExport = [
            'valid_from' => null,
            'valid_to' => null,
            'value_exc_vat' => 0.00,
            'value_inc_vat' => 5.00,
        ];

        $periods = new CarbonPeriod($start, '30 minutes', 48);

        $expensiveStart = $start->clone();
        $expensiveEnd = $expensiveStart->addHours(3);
        $nightCheap1 = $start->clone()->setTime(21, 00); // Remember UTC!
        $nightCheap2 = $start->clone()->setTime(22, 30);
        $nightCheap3 = $start->clone()->addDay()->setTime(03, 30);
        $dayCheap1 = $start->clone()->addDay()->setTime(11, 30);
        $dayCheap2 = $start->clone()->addDay()->setTime(13, 30);
        $dayCheap3 = $start->clone()->addDay()->setTime(14, 30);

        foreach ($periods as $period) {
            switch ($period) {
                case $period >= $expensiveStart && $period < $expensiveEnd:
                    $importCost = 50.0;
                    break;
                case $period == $nightCheap1 || $period == $nightCheap2 || $period == $nightCheap3:
                    $importCost = 10;
                    break;
                case $period == $dayCheap1 || $period == $dayCheap2 || $period == $dayCheap3:
                    $importCost = 15;
                    break;
                default:
                    $importCost = 20;
                    break;
            }

            $baseAgileImport['valid_from'] = $period;
            $baseAgileImport['value_inc_vat'] = $importCost;
            $baseAgileImport['valid_to'] = $period->clone()->addMinutes(30);
            $agileImportData[] = $baseAgileImport;

            $baseAgileExport['valid_from'] = $period;
            $baseAgileExport['valid_to'] = $period->clone()->addMinutes(30);
            $agileExportData[] = $baseAgileExport;
        }

        $resultAgileImport = AgileImport::upsert($agileImportData, 'valid_from');
        $resultAgileExport = AgileExport::upsert($agileExportData, 'valid_from');

        $resultAgileImportCount = AgileImport::count();
        $this->assertSame(48, $resultAgileImport);
        $this->assertSame(48, $resultAgileImportCount, 'Should be 48');

        $resultAgileExportCount = AgileExport::count();
        $this->assertSame(48, $resultAgileExport);
        $this->assertSame(48, $resultAgileExportCount, 'Should be 48');
    }

    private function generateConsumptionData(CarbonImmutable $start): void
    {
        $avg = collect();
        $week = collect();
        $periods = new CarbonPeriod($start, '30 minutes', 48);
        foreach ($periods as $period) {
            $avg->add($this->makeConsumption($period->format('H:i:s'), 0.5));
            $week->add($this->makeConsumption($period->format('H:i:s'), 0.4));
        }
        $this->bindInverterRepoReturning($avg, $week);
    }
}
