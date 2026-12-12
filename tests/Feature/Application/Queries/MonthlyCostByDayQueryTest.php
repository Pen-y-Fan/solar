<?php

declare(strict_types=1);

namespace Tests\Feature\Application\Queries;

use App\Application\Queries\Energy\MonthlyCostByDayQuery;
use App\Domain\Energy\Models\AgileExport;
use App\Domain\Energy\Models\AgileImport;
use App\Domain\Energy\Models\OctopusExport;
use App\Domain\Energy\Models\OctopusImport;
use App\Domain\Strategy\Models\Strategy;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Tests\TestCase;

final class MonthlyCostByDayQueryTest extends TestCase
{
    use RefreshDatabase;

    private MonthlyCostByDayQuery $query;

    protected function setUp(): void
    {
        parent::setUp();

        $this->query = new MonthlyCostByDayQuery();
    }

    public function testMonthOptionsListTheCurrentAndPrevious11MonthsNewestFirst(): void
    {
        $this->travelTo(Carbon::parse('2026-12-12 10:36:00', 'Europe/London'));

        $options = $this->query->monthOptions();

        $this->assertCount(12, $options);
        $this->assertSame(
            [
                '12-2026', '11-2026', '10-2026', '09-2026', '08-2026', '07-2026',
                '06-2026', '05-2026', '04-2026', '03-2026', '02-2026', '01-2026',
            ],
            array_keys($options),
        );
        $this->assertSame('December 2026', $options['12-2026']);
        $this->assertSame('November 2026', $options['11-2026']);
        $this->assertSame('January 2026', $options['01-2026']);
        $this->assertSame('12-2026', $this->query->currentMonthKey());
    }

    public function testCurrentMonthFollowsLondonTimeAndMonthEndsDoNotSkipShorterMonths(): void
    {
        $this->travelTo(Carbon::parse('2026-03-31 23:30:00', 'UTC'));

        $this->assertSame('04-2026', $this->query->currentMonthKey(), 'It is already 1 April in London');

        $this->travelTo(Carbon::parse('2026-03-31 12:00:00', 'UTC'));

        $this->assertSame(
            ['03-2026', '02-2026', '01-2026', '12-2025'],
            array_slice(array_keys($this->query->monthOptions()), 0, 4),
        );
    }

    public function testItReturnsOneRowPerLondonCalendarDayWithActualAndEstimatedPounds(): void
    {
        $day = CarbonImmutable::parse('2026-12-05 00:00:00', 'UTC');

        for ($slot = 0; $slot < 48; $slot++) {
            $this->importReading($day->addMinutes(30 * $slot), 0.5);
            $this->importRate($day->addMinutes(30 * $slot), 20.0);
        }

        for ($slot = 0; $slot < 10; $slot++) {
            $this->exportReading($day->addMinutes(30 * $slot), 1.0);
            $this->exportRate($day->addMinutes(30 * $slot), excVat: 10.0, incVat: 99.0);
        }

        $this->strategy($day, importKwh: 1.0, gridChargeKwh: 2.0, importRate: 10.0, exportKwh: 3.0, exportRate: 5.0);

        $days = $this->query->run('12-2026');

        $this->assertCount(31, $days);
        $this->assertSame('2026-12-01', $days[0]['date']);
        $this->assertSame('2026-12-31', $days[30]['date']);

        $row = $days[4];
        $this->assertSame('2026-12-05', $row['date']);
        $this->assertSame(48, $row['expected_slots']);
        $this->assertEqualsWithDelta(4.80, $row['actual_import_cost'], 1e-6, '48 x 0.5 kWh x 20p inc VAT');
        $this->assertTrue($row['actual_import_complete']);
        $this->assertEqualsWithDelta(1.00, $row['actual_export_credit'], 1e-6, 'Export uses the VAT-exclusive rate');
        $this->assertFalse($row['actual_export_complete'], 'Only 10 of 48 slots have export readings');
        $this->assertEqualsWithDelta(0.30, $row['estimated_import_cost'], 1e-6, '(1 + 2 grid charge) kWh x 10p');
        $this->assertEqualsWithDelta(0.15, $row['estimated_export_credit'], 1e-6);
        $this->assertFalse($row['estimated_import_complete']);
        $this->assertFalse($row['estimated_export_complete']);
    }

    public function testMissingReadingsOrRatesAreNullAndFlaggedInsteadOfZero(): void
    {
        $withoutRate = CarbonImmutable::parse('2026-12-06 08:00:00', 'UTC');
        $this->importReading($withoutRate, 1.5);
        $this->exportReading($withoutRate, 1.5);

        $withoutReading = CarbonImmutable::parse('2026-12-07 08:00:00', 'UTC');
        $this->importRate($withoutReading, 20.0);
        $this->exportRate($withoutReading, excVat: 10.0, incVat: 10.0);

        $nullReading = CarbonImmutable::parse('2026-12-08 08:00:00', 'UTC');
        $this->importReading($nullReading, null);
        $this->importRate($nullReading, 20.0);

        $uncalculatedStrategy = CarbonImmutable::parse('2026-12-09 08:00:00', 'UTC');
        Strategy::factory()->create([
            'period' => $uncalculatedStrategy,
            'import_amount' => null,
            'export_amount' => null,
            'battery_charge_amount' => 1.0,
            'import_value_inc_vat' => 20.0,
            'export_value_inc_vat' => 10.0,
        ]);

        $days = $this->query->run('12-2026');

        foreach ([5, 6, 7, 8, 20] as $index) {
            $this->assertNull($days[$index]['actual_import_cost'], $days[$index]['date']);
            $this->assertNull($days[$index]['actual_export_credit'], $days[$index]['date']);
            $this->assertNull($days[$index]['estimated_import_cost'], $days[$index]['date']);
            $this->assertNull($days[$index]['estimated_export_credit'], $days[$index]['date']);
            $this->assertFalse($days[$index]['actual_import_complete']);
            $this->assertFalse($days[$index]['actual_export_complete']);
            $this->assertFalse($days[$index]['estimated_import_complete']);
            $this->assertFalse($days[$index]['estimated_export_complete']);
        }
    }

    public function testImportAndExportStreamsAreAggregatedIndependently(): void
    {
        $slot = CarbonImmutable::parse('2026-12-10 12:00:00', 'UTC');
        $this->exportReading($slot, 2.0);
        $this->exportRate($slot, excVat: 11.1, incVat: 11.1);

        $otherSlot = CarbonImmutable::parse('2026-12-11 12:00:00', 'UTC');
        $this->importReading($otherSlot, 2.0);
        $this->importRate($otherSlot, 26.73);

        $days = $this->query->run('12-2026');

        $this->assertEqualsWithDelta(0.222, $days[9]['actual_export_credit'], 1e-6);
        $this->assertNull($days[9]['actual_import_cost'], 'No matching import row is required');
        $this->assertEqualsWithDelta(0.5346, $days[10]['actual_import_cost'], 1e-6);
        $this->assertNull($days[10]['actual_export_credit'], 'No matching export row is required');
    }

    public function testNegativeRatesProduceSignedCosts(): void
    {
        $slot = CarbonImmutable::parse('2026-12-10 03:00:00', 'UTC');
        $this->importReading($slot, 4.0);
        $this->importRate($slot, -2.5);
        $this->importReading($slot->addMinutes(30), 1.0);
        $this->importRate($slot->addMinutes(30), 4.0);

        $days = $this->query->run('12-2026');

        $this->assertEqualsWithDelta(-0.06, $days[9]['actual_import_cost'], 1e-6, '4 x -2.5p + 1 x 4p');
    }

    public function testExportWithoutAStoredRateUsesTheHistoricalOutgoingRateOnlyBeforeTheTariffChange(): void
    {
        $outgoing = CarbonImmutable::parse('2026-10-10 12:00:00', 'UTC');
        $this->exportReading($outgoing, 2.0);

        $flux = CarbonImmutable::parse('2026-12-10 12:00:00', 'UTC');
        $this->exportReading($flux, 2.0);

        $this->assertEqualsWithDelta(0.24, $this->query->run('10-2026')[9]['actual_export_credit'], 1e-6);
        $this->assertNull($this->query->run('12-2026')[9]['actual_export_credit']);
    }

    public function testDaysFollowLondonMidnightAcrossTheSpringClockChange(): void
    {
        $this->importReading(CarbonImmutable::parse('2026-03-29 00:00:00', 'UTC'), 1.0);
        $this->importRate(CarbonImmutable::parse('2026-03-29 00:00:00', 'UTC'), 10.0);
        $this->importReading(CarbonImmutable::parse('2026-03-29 23:00:00', 'UTC'), 1.0);
        $this->importRate(CarbonImmutable::parse('2026-03-29 23:00:00', 'UTC'), 30.0);

        $days = $this->query->run('03-2026');

        $this->assertSame('2026-03-29', $days[28]['date']);
        $this->assertSame(46, $days[28]['expected_slots']);
        $this->assertEqualsWithDelta(0.10, $days[28]['actual_import_cost'], 1e-6);
        $this->assertSame(48, $days[29]['expected_slots']);
        $this->assertEqualsWithDelta(0.30, $days[29]['actual_import_cost'], 1e-6, '23:00 UTC is 30 March in London');
    }

    public function testAutumnClockChangeDayHas50SlotsAndCanBeComplete(): void
    {
        $start = CarbonImmutable::parse('2026-10-25 00:00:00', 'Europe/London')->utc();

        for ($slot = 0; $slot < 50; $slot++) {
            $this->importReading($start->addMinutes(30 * $slot), 0.1);
            $this->importRate($start->addMinutes(30 * $slot), 10.0);
        }

        $row = $this->query->run('10-2026')[24];

        $this->assertSame('2026-10-25', $row['date']);
        $this->assertSame(50, $row['expected_slots']);
        $this->assertTrue($row['actual_import_complete']);
        $this->assertEqualsWithDelta(0.50, $row['actual_import_cost'], 1e-6);
    }

    public function testSummerReadingsBelongToTheLondonMonthNotTheUtcMonth(): void
    {
        $slot = CarbonImmutable::parse('2026-06-30 23:00:00', 'UTC');
        $this->importReading($slot, 1.0);
        $this->importRate($slot, 20.0);

        $this->assertEqualsWithDelta(0.20, $this->query->run('07-2026')[0]['actual_import_cost'], 1e-6);
        $this->assertNull($this->query->run('06-2026')[29]['actual_import_cost']);
    }

    public function testInvalidMonthKeyIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->query->run('2026-12');
    }

    private function importReading(CarbonImmutable $start, ?float $kwh): void
    {
        OctopusImport::query()->create([
            'consumption' => $kwh,
            'interval_start' => $start,
            'interval_end' => $start->addMinutes(30),
        ]);
    }

    private function exportReading(CarbonImmutable $start, ?float $kwh): void
    {
        OctopusExport::query()->create([
            'consumption' => $kwh,
            'interval_start' => $start,
            'interval_end' => $start->addMinutes(30),
        ]);
    }

    private function importRate(CarbonImmutable $start, float $incVat): void
    {
        AgileImport::query()->create([
            'value_exc_vat' => $incVat / 1.05,
            'value_inc_vat' => $incVat,
            'valid_from' => $start,
            'valid_to' => $start->addMinutes(30),
        ]);
    }

    private function exportRate(CarbonImmutable $start, float $excVat, float $incVat): void
    {
        AgileExport::query()->create([
            'value_exc_vat' => $excVat,
            'value_inc_vat' => $incVat,
            'valid_from' => $start,
            'valid_to' => $start->addMinutes(30),
        ]);
    }

    private function strategy(
        CarbonImmutable $period,
        float $importKwh,
        float $gridChargeKwh,
        float $importRate,
        float $exportKwh,
        float $exportRate,
    ): void {
        Strategy::factory()->create([
            'period' => $period,
            'import_amount' => $importKwh,
            'battery_charge_amount' => $gridChargeKwh,
            'import_value_inc_vat' => $importRate,
            'export_amount' => $exportKwh,
            'export_value_inc_vat' => $exportRate,
        ]);
    }
}
