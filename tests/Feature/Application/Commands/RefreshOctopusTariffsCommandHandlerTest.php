<?php

declare(strict_types=1);

namespace Tests\Feature\Application\Commands;

use App\Application\Commands\Bus\CommandBus;
use App\Application\Commands\Energy\RefreshOctopusTariffsCommand;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

final class RefreshOctopusTariffsCommandHandlerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-07-12 12:00:00 UTC');
        config([
            'octopus.api_base_url' => 'https://api.oegb-kraken.energy',
            'octopus.api_key' => 'secret-api-key',
            'octopus.account' => 'TEST-ACCOUNT',
            'octopus.import_mpan' => '1111111111111',
            'octopus.export_mpan' => '2222222222222',
        ]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function testDispatchingTheCommandRefreshesBothDirectionsAndLogsItsProgress(): void
    {
        Log::spy();
        $this->fakeOctopus();

        $result = app(CommandBus::class)->dispatch(new RefreshOctopusTariffsCommand());

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        $this->assertSame(1, $result->getData()['import_records']);
        $this->assertSame(1, $result->getData()['export_records']);
        $this->assertDatabaseHas('agile_imports', ['valid_from' => '2026-07-12 12:00:00', 'value_inc_vat' => 26.73]);
        $this->assertDatabaseHas('agile_exports', ['valid_from' => '2026-07-12 12:00:00', 'value_exc_vat' => 11.1]);

        // @phpstan-ignore-next-line mock expectation
        Log::shouldHaveReceived('info')->withArgs(
            fn (string $message): bool => $message === 'RefreshOctopusTariffsCommand started'
        )->once();
        // @phpstan-ignore-next-line mock expectation
        Log::shouldHaveReceived('info')->withArgs(
            fn (string $message, array $context = []): bool => $message === 'RefreshOctopusTariffsCommand finished'
                && ($context['success'] ?? null) === true
        )->once();
    }

    public function testNoLogEntryContainsTheApiKeyOrTheAccountPayload(): void
    {
        $entries = [];
        Log::listen(static function (MessageLogged $entry) use (&$entries): void {
            $entries[] = json_encode([$entry->level, $entry->message, $entry->context], JSON_PARTIAL_OUTPUT_ON_ERROR);
        });

        $this->fakeOctopus();
        $success = app(CommandBus::class)->dispatch(new RefreshOctopusTariffsCommand());

        config(['octopus.import_mpan' => '9999999999999']);
        $failure = app(CommandBus::class)->dispatch(new RefreshOctopusTariffsCommand());

        $this->assertTrue($success->isSuccess(), (string) $success->getMessage());
        $this->assertFalse($failure->isSuccess());
        $this->assertNotEmpty($entries, 'The refresh is expected to write log entries');

        $logged = implode("\n", $entries);
        foreach (['secret-api-key', 'electricity_meter_points', '1111111111111', '2222222222222'] as $secret) {
            $this->assertStringNotContainsString($secret, $logged);
        }
    }

    public function testBackfillDateIsInterpretedAsALondonDate(): void
    {
        $this->fakeOctopus();

        $result = app(CommandBus::class)->dispatch(new RefreshOctopusTariffsCommand('2026-07-10'));

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'standard-unit-rates')
            && str_contains(urldecode($request->url()), 'period_from=2026-07-09T23:00:00Z'));
    }

    public function testInvalidBackfillDatesFailWithoutCallingOctopus(): void
    {
        Http::fake();

        foreach (['10-07-2026', '2026-02-30', 'yesterday', ''] as $from) {
            $result = app(CommandBus::class)->dispatch(new RefreshOctopusTariffsCommand($from));

            $this->assertFalse($result->isSuccess(), sprintf('"%s" must be rejected', $from));
        }

        Http::assertNothingSent();
        $this->assertDatabaseCount('agile_imports', 0);
    }

    public function testActionFailureIsReturnedAndLoggedAsAWarning(): void
    {
        Log::spy();
        Http::fake([
            'https://api.oegb-kraken.energy/v1/accounts/TEST-ACCOUNT/' => Http::response([], 500),
        ]);

        $result = app(CommandBus::class)->dispatch(new RefreshOctopusTariffsCommand());

        $this->assertFalse($result->isSuccess());
        $this->assertNotSame('', (string) $result->getMessage());
        $this->assertDatabaseCount('agile_imports', 0);

        // @phpstan-ignore-next-line mock expectation
        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message): bool => $message === 'RefreshOctopusTariffsCommand failed'
        )->once();
    }

    private function fakeOctopus(): void
    {
        $rate = static fn (float $excVat, float $incVat): array => [
            'results' => [[
                'value_exc_vat' => $excVat,
                'value_inc_vat' => $incVat,
                'valid_from' => '2026-07-12T12:00:00Z',
                'valid_to' => '2026-07-12T12:30:00Z',
            ]],
            'next' => null,
        ];

        Http::fake([
            'https://api.oegb-kraken.energy/v1/accounts/TEST-ACCOUNT/' => Http::response([
                'properties' => [[
                    'electricity_meter_points' => [
                        [
                            'mpan' => '1111111111111',
                            'agreements' => [[
                                'tariff_code' => 'E-1R-FLUX-IMPORT-23-02-14-A',
                                'valid_from' => '2026-01-01T00:00:00Z',
                                'valid_to' => null,
                            ]],
                        ],
                        [
                            'mpan' => '2222222222222',
                            'agreements' => [[
                                'tariff_code' => 'E-1R-FLUX-EXPORT-23-02-14-A',
                                'valid_from' => '2026-01-01T00:00:00Z',
                                'valid_to' => null,
                            ]],
                        ],
                    ],
                ]],
            ], 200),
            '*E-1R-FLUX-IMPORT-23-02-14-A/standard-unit-rates/*' => Http::response($rate(25.46, 26.73), 200),
            '*E-1R-FLUX-EXPORT-23-02-14-A/standard-unit-rates/*' => Http::response($rate(11.1, 11.1), 200),
        ]);
    }
}
