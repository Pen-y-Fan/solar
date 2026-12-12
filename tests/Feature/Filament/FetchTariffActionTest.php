<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Application\Commands\Bus\CommandBus;
use App\Application\Commands\Energy\RefreshOctopusTariffsCommand;
use App\Domain\Energy\Models\AgileExport;
use App\Domain\Energy\Models\AgileImport;
use App\Domain\User\Models\User;
use App\Filament\Resources\StrategyResource\Pages\ListStrategies;
use App\Support\Actions\ActionResult;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery as m;
use Tests\TestCase;

final class FetchTariffActionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-12 17:00:00', 'UTC'));

        $this->actingAs(User::factory()->create());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function testFetchTariffIsAHeaderActionOfTheStrategyList(): void
    {
        Livewire::test(ListStrategies::class)
            ->assertActionVisible('fetchTariff')
            ->assertActionHasLabel('fetchTariff', 'Fetch Tariff')
            ->mountAction('fetchTariff')
            ->assertActionDataSet(['from' => null]);
    }

    public function testFetchTariffWithoutADateDispatchesTheDefaultRefresh(): void
    {
        $this->expectRefresh(null, ActionResult::success(
            null,
            'Octopus tariff rates refreshed; missing half-hour slots: import 0, export 0.',
        ));

        Livewire::test(ListStrategies::class)
            ->callAction('fetchTariff')
            ->assertHasNoActionErrors()
            ->assertNotified(
                Notification::make()
                    ->title('Tariff fetched')
                    ->body('Octopus tariff rates refreshed; missing half-hour slots: import 0, export 0.')
                    ->success()
            );
    }

    public function testFetchTariffWithADateDispatchesABackfillFromThatDate(): void
    {
        $this->expectRefresh('2026-11-09', ActionResult::success(null, 'Octopus tariff rates refreshed.'));

        Livewire::test(ListStrategies::class)
            ->callAction('fetchTariff', ['from' => '2026-11-09'])
            ->assertHasNoActionErrors()
            ->assertNotified(
                Notification::make()
                    ->title('Tariff fetched')
                    ->body('Octopus tariff rates refreshed.')
                    ->success()
            );
    }

    public function testFetchTariffRejectsAFutureBackfillDate(): void
    {
        $bus = m::mock(CommandBus::class);
        $bus->shouldNotReceive('dispatch');
        $this->app->instance(CommandBus::class, $bus);

        Livewire::test(ListStrategies::class)
            ->callAction('fetchTariff', ['from' => '2026-12-13'])
            ->assertHasActionErrors(['from'])
            ->assertNotNotified();
    }

    public function testFetchTariffShowsTheFailureMessage(): void
    {
        $this->expectRefresh(null, ActionResult::failure('Octopus API URL, account, and API key must be configured.'));

        Livewire::test(ListStrategies::class)
            ->callAction('fetchTariff')
            ->assertNotified(
                Notification::make()
                    ->title('Tariff fetch failed')
                    ->body('Octopus API URL, account, and API key must be configured.')
                    ->danger()
            );
    }

    public function testFetchTariffStoresTheAccountTariffRates(): void
    {
        config([
            'octopus.api_base_url' => 'https://api.oegb-kraken.energy',
            'octopus.api_key' => 'test-api-key',
            'octopus.account' => 'TEST-ACCOUNT',
            'octopus.import_mpan' => '1111111111111',
            'octopus.export_mpan' => '2222222222222',
        ]);
        $this->fakeOctopus();

        Livewire::test(ListStrategies::class)
            ->callAction('fetchTariff', ['from' => '2026-12-10'])
            ->assertHasNoActionErrors()
            ->assertNotified(
                Notification::make()
                    ->title('Tariff fetched')
                    ->body('Octopus tariff rates refreshed; missing half-hour slots: import 0, export 0.')
                    ->success()
            );

        // 00:00 on 10 December until 48 hours after the current 17:00 slot on 12 December.
        $slots = (4 * 48) + (17 * 2);
        $this->assertDatabaseCount(AgileImport::class, $slots);
        $this->assertDatabaseCount(AgileExport::class, $slots);
        $this->assertEqualsWithDelta(
            26.73,
            AgileImport::query()->where('valid_from', '2026-12-10 00:00:00')->firstOrFail()->value_inc_vat,
            1e-6,
        );
        $this->assertEqualsWithDelta(
            11.1,
            AgileExport::query()->where('valid_from', '2026-12-14 16:30:00')->firstOrFail()->value_inc_vat,
            1e-6,
        );
        Http::assertSent(static fn (Request $request): bool => str_contains(
            urldecode($request->url()),
            'period_from=2026-12-10T00:00:00Z',
        ));
    }

    private function expectRefresh(?string $from, ActionResult $result): void
    {
        /** @var m\MockInterface&CommandBus $bus */
        $bus = m::mock(CommandBus::class);
        $bus->shouldReceive('dispatch')
            ->once()
            ->with(m::on(
                static fn ($command): bool => $command instanceof RefreshOctopusTariffsCommand
                    && $command->from === $from
            ))
            ->andReturn($result);
        $this->app->instance(CommandBus::class, $bus);
    }

    private function fakeOctopus(): void
    {
        $rates = static fn (float $value): array => [
            'results' => [[
                'value_exc_vat' => $value,
                'value_inc_vat' => $value,
                'valid_from' => '2026-12-01T00:00:00Z',
                'valid_to' => null,
                'payment_method' => null,
            ]],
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
            ]),
            'https://api.oegb-kraken.energy/v1/products/FLUX-IMPORT-23-02-14/*' => Http::response($rates(26.73)),
            'https://api.oegb-kraken.energy/v1/products/FLUX-EXPORT-23-02-14/*' => Http::response($rates(11.1)),
        ]);
    }
}
