<?php

declare(strict_types=1);

namespace Tests\Feature\Application\Commands;

use App\Application\Commands\Strategy\GenerateStrategyCommand;
use App\Application\Commands\Strategy\GenerateStrategyCommandHandler;
use App\Domain\Energy\Models\AgileExport;
use App\Domain\Energy\Models\AgileImport;
use App\Domain\Energy\Repositories\InverterRepositoryInterface;
use App\Domain\Energy\ValueObjects\InverterConsumptionData;
use App\Domain\Forecasting\Models\Forecast;
use App\Domain\Strategy\Models\Strategy;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Carbon\CarbonPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class GenerateStrategyCommandHandlerTest extends TestCase
{
    use RefreshDatabase;

    private const string CYCLE_DATE = '2026-12-13';

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-12-12 17:00:00 UTC');
        config([
            'octopus.api_base_url' => 'https://api.oegb-kraken.energy',
            'octopus.api_key' => 'test-api-key',
            'octopus.account' => 'TEST-ACCOUNT',
            'octopus.import_mpan' => '1111111111111',
            'octopus.export_mpan' => '2222222222222',
        ]);

        $this->seedForecastsAndConsumption();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function testSlotsWithoutStoredRatesAreGeneratedFromTheRefreshedAccountTariff(): void
    {
        $this->storeAgileRatesUntilElevenPm();
        $this->fakeOctopus($this->fluxBlocks('2026-12-14T02:00:00Z'));

        $result = app(GenerateStrategyCommandHandler::class)->handle(
            new GenerateStrategyCommand(period: self::CYCLE_DATE),
        );

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        $this->assertStringStartsWith('48 strategies generated', (string) $result->getMessage());
        $this->assertSame(
            ['16.14 / 4.71' => 6, '26.73 / 11.10' => 36, '37.33 / 30.26' => 6],
            Strategy::query()
                ->orderBy('import_value_inc_vat')
                ->get(['import_value_inc_vat', 'export_value_inc_vat'])
                ->map(static fn (Strategy $strategy): string => sprintf(
                    '%.2f / %.2f',
                    $strategy->import_value_inc_vat,
                    $strategy->export_value_inc_vat,
                ))
                ->countBy()
                ->all(),
        );
        $this->assertEqualsWithDelta(
            37.33,
            Strategy::query()->where('period', '2026-12-12 16:00:00')->firstOrFail()->import_value_inc_vat,
            1e-6,
            'The previously stored Agile rate is replaced by the account tariff',
        );
        Http::assertSentCount(3);
    }

    public function testStoredRatesAreUsedWithoutCallingOctopus(): void
    {
        $this->storeFluxRatesForTheWholeCycle();
        Http::fake();

        $result = app(GenerateStrategyCommandHandler::class)->handle(
            new GenerateStrategyCommand(period: self::CYCLE_DATE),
        );

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        $this->assertDatabaseCount(Strategy::class, 48);
        Http::assertNothingSent();
    }

    public function testAFailedTariffRefreshIsReportedAndNothingIsGenerated(): void
    {
        config(['octopus.api_key' => '']);
        $this->storeAgileRatesUntilElevenPm();
        Http::fake();

        $result = app(GenerateStrategyCommandHandler::class)->handle(
            new GenerateStrategyCommand(period: self::CYCLE_DATE),
        );

        $this->assertFalse($result->isSuccess());
        $this->assertSame(
            'No Octopus tariff rate is stored for 34 of the 48 half-hour slots, from Sat 12th Dec 23:00.'
            . ' The tariff refresh failed: Octopus API URL, account, and API key must be configured.',
            $result->getMessage(),
        );
        $this->assertDatabaseCount(Strategy::class, 0);
        Http::assertNothingSent();
    }

    public function testRatesOctopusHasNotPublishedAreReportedAfterOneRefresh(): void
    {
        $this->fakeOctopus($this->fluxBlocks('2026-12-13T02:00:00Z'));

        $result = app(GenerateStrategyCommandHandler::class)->handle(
            new GenerateStrategyCommand(period: self::CYCLE_DATE),
        );

        $this->assertFalse($result->isSuccess());
        $this->assertSame(
            'No Octopus tariff rate is stored for 28 of the 48 half-hour slots, from Sun 13th Dec 02:00.'
            . ' The tariff was refreshed, but Octopus returned no rates for these slots; try again later.',
            $result->getMessage(),
        );
        $this->assertDatabaseCount(Strategy::class, 0);
        Http::assertSentCount(3);
        Http::assertSent(static fn (Request $request): bool => str_contains($request->url(), '/v1/accounts/'));
    }

    private function seedForecastsAndConsumption(): void
    {
        $forecasts = [];
        foreach ($this->cycleSlots() as $period) {
            $forecasts[] = [
                'period_end' => $period,
                'pv_estimate' => 0.0,
                'pv_estimate10' => 0.0,
                'pv_estimate90' => 0.0,
            ];
        }
        Forecast::upsert($forecasts, 'period_end');

        $consumption = collect();
        foreach (new CarbonPeriod(CarbonImmutable::parse('2026-12-12 00:00:00', 'UTC'), '30 minutes', 48) as $time) {
            $consumption->add(new InverterConsumptionData(time: $time->format('H:i:s'), value: 0.1));
        }

        $this->app->instance(
            InverterRepositoryInterface::class,
            new class ($consumption) implements InverterRepositoryInterface {
                /**
                 * @param  Collection<int, InverterConsumptionData>  $consumption
                 */
                public function __construct(private Collection $consumption)
                {
                }

                public function getAverageConsumptionByTime(CarbonInterface $startDate): Collection
                {
                    return $this->consumption;
                }

                public function getConsumptionForDateRange(
                    CarbonInterface $startDate,
                    CarbonInterface $endDate,
                ): Collection {
                    return $this->consumption;
                }
            },
        );
    }

    /**
     * The state left behind by the previous Agile download: rates up to 23:00 and nothing afterwards.
     */
    private function storeAgileRatesUntilElevenPm(): void
    {
        foreach (array_slice($this->cycleSlots(), 0, 14) as $period) {
            $this->storeRate($period, 45.0, 20.0);
        }
    }

    private function storeFluxRatesForTheWholeCycle(): void
    {
        foreach ($this->cycleSlots() as $period) {
            $this->storeRate($period, 26.73, 11.1);
        }
    }

    private function storeRate(CarbonImmutable $period, float $import, float $export): void
    {
        $validity = [
            'valid_from' => $period->format('Y-m-d H:i:s'),
            'valid_to' => $period->addMinutes(30)->format('Y-m-d H:i:s'),
        ];

        AgileImport::query()->create($validity + ['value_exc_vat' => $import, 'value_inc_vat' => $import]);
        AgileExport::query()->create($validity + ['value_exc_vat' => $export, 'value_inc_vat' => $export]);
    }

    /**
     * @return list<CarbonImmutable>
     */
    private function cycleSlots(): array
    {
        $start = CarbonImmutable::parse('2026-12-12 16:00:00', 'UTC');

        return array_map(
            static fn (int $slot): CarbonImmutable => $start->addMinutes(30 * $slot),
            range(0, 47),
        );
    }

    /**
     * Flux time-of-use blocks as the Octopus API returns them, published up to the given time.
     *
     * @return list<array{0: string, 1: string, 2: float, 3: float}>
     */
    private function fluxBlocks(string $publishedUntil): array
    {
        $blocks = [
            ['2026-12-11T16:00:00Z', '2026-12-11T19:00:00Z', 37.33, 30.26],
            ['2026-12-11T19:00:00Z', '2026-12-12T02:00:00Z', 26.73, 11.1],
            ['2026-12-12T02:00:00Z', '2026-12-12T05:00:00Z', 16.14, 4.71],
            ['2026-12-12T05:00:00Z', '2026-12-12T16:00:00Z', 26.73, 11.1],
            ['2026-12-12T16:00:00Z', '2026-12-12T19:00:00Z', 37.33, 30.26],
            ['2026-12-12T19:00:00Z', '2026-12-13T02:00:00Z', 26.73, 11.1],
            ['2026-12-13T02:00:00Z', '2026-12-13T05:00:00Z', 16.14, 4.71],
            ['2026-12-13T05:00:00Z', '2026-12-13T16:00:00Z', 26.73, 11.1],
            ['2026-12-13T16:00:00Z', '2026-12-13T19:00:00Z', 37.33, 30.26],
            ['2026-12-13T19:00:00Z', '2026-12-14T02:00:00Z', 26.73, 11.1],
        ];

        return array_values(array_filter(
            $blocks,
            static fn (array $block): bool => $block[1] <= $publishedUntil,
        ));
    }

    /**
     * @param  list<array{0: string, 1: string, 2: float, 3: float}>  $blocks
     */
    private function fakeOctopus(array $blocks): void
    {
        $rates = static fn (int $valueIndex): array => [
            'results' => array_map(
                static fn (array $block): array => [
                    'value_exc_vat' => $block[$valueIndex],
                    'value_inc_vat' => $block[$valueIndex],
                    'valid_from' => $block[0],
                    'valid_to' => $block[1],
                    'payment_method' => null,
                ],
                array_reverse($blocks),
            ),
            'next' => null,
        ];
        $agreement = static fn (string $tariffCode): array => [[
            'tariff_code' => $tariffCode,
            'valid_from' => '2026-11-09T00:00:00Z',
            'valid_to' => null,
        ]];

        Http::fake([
            'https://api.oegb-kraken.energy/v1/accounts/TEST-ACCOUNT/' => Http::response([
                'properties' => [[
                    'electricity_meter_points' => [
                        ['mpan' => '1111111111111', 'agreements' => $agreement('E-1R-FLUX-IMPORT-23-02-14-K')],
                        ['mpan' => '2222222222222', 'agreements' => $agreement('E-1R-FLUX-EXPORT-23-02-14-K')],
                    ],
                ]],
            ], 200),
            '*E-1R-FLUX-IMPORT-23-02-14-K/standard-unit-rates/*' => Http::response($rates(2), 200),
            '*E-1R-FLUX-EXPORT-23-02-14-K/standard-unit-rates/*' => Http::response($rates(3), 200),
        ]);
    }
}
