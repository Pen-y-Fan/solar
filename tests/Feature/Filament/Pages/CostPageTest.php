<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\Pages;

use App\Domain\Energy\Models\AgileExport;
use App\Domain\Energy\Models\AgileImport;
use App\Domain\Energy\Models\OctopusExport;
use App\Domain\Energy\Models\OctopusImport;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\User\Models\User;
use App\Filament\Pages\Cost;
use App\Filament\Widgets\CostByDayChart;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Reactive;
use Livewire\Livewire;
use ReflectionMethod;
use ReflectionProperty;
use Tests\TestCase;

final class CostPageTest extends TestCase
{
    use DatabaseMigrations;

    private const string IMPORT_RED = 'rgb(239, 68, 68)';

    private const string EXPORT_GREEN = 'rgb(34, 197, 94)';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-12 10:36:00', 'Europe/London'));
        $this->actingAs(User::factory()->create(['email' => 'test@example.com']));
    }

    public function testCostPageDefaultsToTheCurrentMonthAndOffersTwelveMonthsNewestFirst(): void
    {
        $page = Livewire::test(Cost::class)
            ->assertSuccessful()
            ->assertSet('month', '12-2026');

        $html = $page->html();
        $this->assertStringContainsString('wire:name="' . CostByDayChart::class . '"', $html);
        $expectedOrder = [
            '<option value="12-2026">',
            '<option value="11-2026">',
            '<option value="10-2026">',
            '<option value="01-2026">',
        ];
        $positions = array_map(static fn (string $option): int|false => strpos($html, $option), $expectedOrder);

        $this->assertNotContains(false, $positions, 'Every expected month option is rendered');
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'Months are listed in descending order');
        $this->assertSame(12, substr_count($html, '<option value="'));
        $this->assertStringContainsString('November 2026', $html);
        $this->assertStringNotContainsString('<option value="12-2025">', $html);
    }

    public function testSelectingAPreviousMonthUpdatesThePageAndUnknownMonthsFallBackToTheCurrentMonth(): void
    {
        $page = Livewire::test(Cost::class)
            ->set('month', '11-2026')
            ->assertSet('month', '11-2026');

        $this->assertSame(['month' => '11-2026'], $this->costPage($page->instance())->getWidgetData());
        $this->assertStringContainsString(
            'wire:name="' . CostByDayChart::class . '"',
            $page->html(),
            'The chart stays mounted on the page after the month changes',
        );

        $page
            ->set('month', '12-2025')
            ->assertSet('month', '12-2026')
            ->set('month', 'not-a-month')
            ->assertSet('month', '12-2026');

        $this->assertSame(['month' => '12-2026'], $this->costPage($page->instance())->getWidgetData());
    }

    public function testChartMonthIsAReactivePropertyFedByThePage(): void
    {
        $attributes = (new ReflectionProperty(CostByDayChart::class, 'month'))->getAttributes(Reactive::class);

        $this->assertCount(1, $attributes, 'The chart re-renders when the page passes a different month');
    }

    public function testCostPageIsRegisteredInThePanelAndTheChartStaysOffTheDashboard(): void
    {
        $this->assertSame('cost', Cost::getSlug());
        $this->assertStringEndsWith('/cost', Cost::getUrl());
        $this->assertFalse(CostByDayChart::isDiscovered());
    }

    public function testChartPlotsImportAboveZeroInRedAndExportBelowZeroInGreenWithFill(): void
    {
        $this->seedDecember();

        $data = $this->chartData($this->mountChart('12-2026'));

        $this->assertCount(31, $data['labels']);
        $this->assertSame('1 Dec', $data['labels'][0]);
        $this->assertSame('31 Dec', $data['labels'][30]);
        $this->assertSame(
            [
                'Import cost (actual)',
                'Export credit (actual)',
                'Import cost (estimated)',
                'Export credit (estimated)',
            ],
            array_column($data['datasets'], 'label'),
        );

        [$actualImport, $actualExport, $estimatedImport, $estimatedExport] = $data['datasets'];

        $this->assertSame(4.8, $actualImport['data'][4]);
        $this->assertSame(-1.2, $actualExport['data'][4], 'Export credit is plotted below zero');
        $this->assertSame(0.3, $estimatedImport['data'][5]);
        $this->assertSame(-0.15, $estimatedExport['data'][5]);

        $this->assertNull($actualImport['data'][5], 'A day without readings is a gap, not zero');
        $this->assertNull($actualExport['data'][20]);
        $this->assertNull($estimatedImport['data'][4]);
        $this->assertSame(1, count(array_filter($actualImport['data'], static fn (?float $v): bool => $v !== null)));

        $this->assertSame(self::IMPORT_RED, $actualImport['borderColor']);
        $this->assertSame(self::IMPORT_RED, $estimatedImport['borderColor']);
        $this->assertSame(self::EXPORT_GREEN, $actualExport['borderColor']);
        $this->assertSame(self::EXPORT_GREEN, $estimatedExport['borderColor']);

        foreach ($data['datasets'] as $dataset) {
            $this->assertSame('origin', $dataset['fill'], $dataset['label']);
            $this->assertStringStartsWith('rgba(', $dataset['backgroundColor']);
        }

        $this->assertSame([], $actualImport['borderDash']);
        $this->assertNotSame([], $estimatedImport['borderDash'], 'Estimates are drawn dashed');
    }

    public function testChartHeadingAndDescriptionReportTotalsAndFlagIncompletePastDays(): void
    {
        $this->seedDecember();

        $instance = $this->mountChart('12-2026');

        $this->assertSame('Cost per day for December 2026', $instance->getHeading());

        $description = (string) $instance->getDescription();
        $this->assertStringContainsString('Actual: import £4.80, export £1.20.', $description);
        $this->assertStringContainsString('Estimated: import £0.30, export £0.15.', $description);
        $this->assertStringContainsString(
            'Actual readings or rates missing or incomplete on: 1, 2, 3, 4, 6, 7, 8, 9, 10, 11.',
            $description,
            'The complete 5th is not flagged; today and future days are not flagged',
        );
        $this->assertStringContainsString(
            'Strategy estimate missing or incomplete on: 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11.',
            $description,
        );
        $this->assertStringContainsString('Standing charges are not included.', $description);
    }

    public function testChartRendersAMonthWithoutDataAsGapsAndSaysSo(): void
    {
        $instance = $this->mountChart('11-2026');
        $data = $this->chartData($instance);

        $this->assertSame('Cost per day for November 2026', $instance->getHeading());
        $this->assertCount(30, $data['labels']);
        foreach ($data['datasets'] as $dataset) {
            $this->assertSame(array_fill(0, 30, null), $dataset['data'], $dataset['label']);
        }
        $this->assertStringContainsString(
            'Actual: import no data, export no data.',
            (string) $instance->getDescription(),
        );
    }

    public function testChartFallsBackToTheCurrentMonthForAnUnknownMonth(): void
    {
        foreach (['13-2026', '01-2020', null] as $month) {
            $instance = $this->mountChart($month);

            $this->assertSame('Cost per day for December 2026', $instance->getHeading());
        }
    }

    private function mountChart(?string $month): CostByDayChart
    {
        $testable = Livewire::test(CostByDayChart::class, ['month' => $month]);
        $testable->assertSuccessful();

        $instance = $testable->instance();
        $this->assertInstanceOf(CostByDayChart::class, $instance);

        return $instance;
    }

    private function costPage(object $instance): Cost
    {
        $this->assertInstanceOf(Cost::class, $instance);

        return $instance;
    }

    /**
     * @return array{labels: list<string>, datasets: list<array<string, mixed>>}
     */
    private function chartData(CostByDayChart $widget): array
    {
        return (new ReflectionMethod($widget, 'getCachedData'))->invoke($widget);
    }

    /**
     * 5 December: complete actual import (£4.80) and export (£1.20). 6 December: one estimated strategy slot.
     */
    private function seedDecember(): void
    {
        $day = CarbonImmutable::parse('2026-12-05 00:00:00', 'UTC');

        for ($slot = 0; $slot < 48; $slot++) {
            $start = $day->addMinutes(30 * $slot);
            $end = $start->addMinutes(30);

            OctopusImport::query()->create([
                'consumption' => 0.5,
                'interval_start' => $start,
                'interval_end' => $end,
            ]);
            OctopusExport::query()->create([
                'consumption' => 0.25,
                'interval_start' => $start,
                'interval_end' => $end,
            ]);
            AgileImport::query()->create([
                'value_exc_vat' => 19.05,
                'value_inc_vat' => 20.0,
                'valid_from' => $start,
                'valid_to' => $end,
            ]);
            AgileExport::query()->create([
                'value_exc_vat' => 10.0,
                'value_inc_vat' => 10.0,
                'valid_from' => $start,
                'valid_to' => $end,
            ]);
        }

        Strategy::factory()->create([
            'period' => CarbonImmutable::parse('2026-12-06 09:00:00', 'UTC'),
            'import_amount' => 1.0,
            'battery_charge_amount' => 2.0,
            'import_value_inc_vat' => 10.0,
            'export_amount' => 3.0,
            'export_value_inc_vat' => 5.0,
        ]);
    }
}
