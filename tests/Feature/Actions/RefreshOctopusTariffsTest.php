<?php

declare(strict_types=1);

namespace Tests\Feature\Actions;

use App\Domain\Energy\Actions\RefreshOctopusTariffs;
use App\Domain\Energy\Models\AgileExport;
use App\Domain\Energy\Models\AgileImport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class RefreshOctopusTariffsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-03-10 12:00:00 UTC');
        config([
            'octopus.api_base_url' => 'https://api.oegb-kraken.energy',
            'octopus.api_key' => 'test-api-key',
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

    public function testItRefreshesCurrentAndUpcomingAgreementsAndFollowsRatePagination(): void
    {
        AgileImport::query()->create([
            'value_exc_vat' => 99.0,
            'value_inc_vat' => 118.8,
            'valid_from' => '2026-03-08 12:00:00',
            'valid_to' => '2026-03-08 12:30:00',
        ]);
        AgileImport::query()->create([
            'value_exc_vat' => 1.0,
            'value_inc_vat' => 1.2,
            'valid_from' => '2026-03-10 12:00:00',
            'valid_to' => '2026-03-10 12:30:00',
        ]);

        Http::fake([
            'https://api.oegb-kraken.energy/v1/accounts/TEST-ACCOUNT/' => Http::response($this->accountPayload(), 200),
            '*E-1R-AGILE-24-10-01-A/standard-unit-rates/*' => Http::sequence()
                ->push([
                    'results' => [$this->rate('2026-03-10T12:00:00Z', 20.0, 24.0)],
                    'next' => 'https://api.oegb-kraken.energy/v1/products/AGILE-24-10-01/electricity-tariffs/'
                        . 'E-1R-AGILE-24-10-01-A/standard-unit-rates/?page=2',
                ])
                ->push([
                    'results' => [$this->rate('2026-03-10T12:30:00Z', 21.0, 25.2)],
                    'next' => null,
                ]),
            '*E-1R-AGILE-24-11-01-A/standard-unit-rates/*' => Http::response([
                'results' => [$this->rate('2026-03-11T00:00:00Z', 30.0, 36.0)],
                'next' => null,
            ], 200),
            '*E-1R-AGILE-OUTGOING-19-05-13-A/standard-unit-rates/*' => Http::response([
                'results' => [$this->rate('2026-03-10T12:00:00Z', 10.0, 10.0)],
                'next' => null,
            ], 200),
        ]);

        $result = app(RefreshOctopusTariffs::class)->execute();

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        $this->assertNotNull($result->getData());
        $this->assertGreaterThan(0, $result->getData()['missing_coverage_slots']['import']);
        $this->assertDatabaseHas('agile_imports', [
            'valid_from' => '2026-03-10 12:00:00',
            'value_exc_vat' => 20.0,
            'value_inc_vat' => 24.0,
        ]);
        $this->assertDatabaseHas('agile_imports', [
            'valid_from' => '2026-03-10 12:30:00',
            'value_exc_vat' => 21.0,
            'value_inc_vat' => 25.2,
        ]);
        $this->assertDatabaseHas('agile_imports', [
            'valid_from' => '2026-03-11 00:00:00',
            'value_exc_vat' => 30.0,
            'value_inc_vat' => 36.0,
        ]);
        $this->assertDatabaseHas('agile_exports', [
            'valid_from' => '2026-03-10 12:00:00',
            'value_exc_vat' => 10.0,
            'value_inc_vat' => 10.0,
        ]);
        $this->assertDatabaseHas('agile_imports', [
            'valid_from' => '2026-03-08 12:00:00',
            'value_exc_vat' => 99.0,
        ]);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/v1/accounts/TEST-ACCOUNT/')
            && $request->hasHeader('Authorization'));
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'AGILE-24-11-01-A'));
        Http::assertSent(fn (Request $request): bool => $request->url()
            === 'https://api.oegb-kraken.energy/v1/products/AGILE-24-10-01/electricity-tariffs/'
                . 'E-1R-AGILE-24-10-01-A/standard-unit-rates/?page=2');
    }

    public function testItExpandsMultiSlotFluxWindowsAndOpenEndedRatesIntoHalfHourRows(): void
    {
        Http::fake([
            'https://api.oegb-kraken.energy/v1/accounts/TEST-ACCOUNT/' => Http::response(
                $this->accountPayload('E-1R-FLUX-IMPORT-23-02-14-A', 'E-1R-FLUX-EXPORT-23-02-14-A'),
                200,
            ),
            '*E-1R-FLUX-IMPORT-23-02-14-A/standard-unit-rates/*' => Http::response([
                'results' => [
                    [
                        'value_exc_vat' => 25.457,
                        'value_inc_vat' => 26.73,
                        'valid_from' => '2026-03-10T05:00:00Z',
                        'valid_to' => null,
                        'payment_method' => null,
                    ],
                    [
                        'value_exc_vat' => 15.371,
                        'value_inc_vat' => 16.14,
                        'valid_from' => '2026-03-10T02:00:00Z',
                        'valid_to' => '2026-03-10T05:00:00Z',
                        'payment_method' => 'DIRECT_DEBIT',
                    ],
                    [
                        'value_exc_vat' => 99.0,
                        'value_inc_vat' => 99.0,
                        'valid_from' => '2026-03-10T02:00:00Z',
                        'valid_to' => '2026-03-10T05:00:00Z',
                        'payment_method' => 'NON_DIRECT_DEBIT',
                    ],
                ],
                'next' => null,
            ], 200),
            '*E-1R-FLUX-EXPORT-23-02-14-A/standard-unit-rates/*' => Http::response([
                'results' => [
                    [
                        'value_exc_vat' => 4.71,
                        'value_inc_vat' => 4.71,
                        'valid_from' => '2026-03-10T02:00:00Z',
                        'valid_to' => '2026-03-10T05:00:00Z',
                    ],
                ],
                'next' => null,
            ], 200),
        ]);

        $result = app(RefreshOctopusTariffs::class)->execute();

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        $this->assertSame(
            6,
            AgileImport::query()->where('value_inc_vat', 16.14)->count(),
        );
        $this->assertDatabaseMissing('agile_imports', ['value_inc_vat' => 99.0]);
        $this->assertDatabaseHas('agile_imports', [
            'valid_from' => '2026-03-10 04:30:00',
            'valid_to' => '2026-03-10 05:00:00',
            'value_inc_vat' => 16.14,
        ]);
        $this->assertDatabaseHas('agile_imports', [
            'valid_from' => '2026-03-10 05:00:00',
            'valid_to' => '2026-03-10 05:30:00',
            'value_inc_vat' => 26.73,
        ]);
        $this->assertDatabaseHas('agile_imports', [
            'valid_from' => '2026-03-12 11:30:00',
            'valid_to' => '2026-03-12 12:00:00',
            'value_inc_vat' => 26.73,
        ]);
        $this->assertDatabaseMissing('agile_imports', ['valid_from' => '2026-03-12 12:00:00']);
        $this->assertSame(6, AgileExport::query()->where('value_exc_vat', 4.71)->count());
    }

    public function testItBackfillsHistoricalRatesFromTheRequestedDate(): void
    {
        Http::fake([
            'https://api.oegb-kraken.energy/v1/accounts/TEST-ACCOUNT/' => Http::response(
                $this->accountPayload('E-1R-FLUX-IMPORT-23-02-14-A', 'E-1R-FLUX-EXPORT-23-02-14-A'),
                200,
            ),
            '*/standard-unit-rates/*' => Http::response([
                'results' => [
                    [
                        'value_exc_vat' => 10.0,
                        'value_inc_vat' => 10.5,
                        'valid_from' => '2026-03-01T00:00:00Z',
                        'valid_to' => null,
                    ],
                ],
                'next' => null,
            ], 200),
        ]);

        $result = app(RefreshOctopusTariffs::class)->refresh(
            from: CarbonImmutable::parse('2026-03-05 00:00:00', 'UTC'),
        );

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        $this->assertDatabaseHas('agile_imports', ['valid_from' => '2026-03-05 00:00:00', 'value_inc_vat' => 10.5]);
        $this->assertDatabaseMissing('agile_imports', ['valid_from' => '2026-03-04 23:30:00']);
        $this->assertSame(0, $result->getData()['missing_coverage_slots']['import']);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'standard-unit-rates')
            && str_contains(urldecode($request->url()), 'period_from=2026-03-05T00:00:00Z'));
    }

    public function testItFailsWhenTheConfiguredMpanIsNotOnTheAccount(): void
    {
        config(['octopus.import_mpan' => '9999999999999']);
        Http::fake([
            'https://api.oegb-kraken.energy/v1/accounts/TEST-ACCOUNT/' => Http::response($this->accountPayload(), 200),
        ]);

        $result = app(RefreshOctopusTariffs::class)->execute();

        $this->assertFalse($result->isSuccess());
        $this->assertStringContainsString('import MPAN was not found', (string) $result->getMessage());
        $this->assertDatabaseCount('agile_imports', 0);
    }

    public function testImportOnlyRefreshDoesNotTouchExportRates(): void
    {
        $this->fakeFluxAccount();
        Http::fake([
            '*/standard-unit-rates/*' => Http::response([
                'results' => [$this->rate('2026-03-10T12:00:00Z', 20.0, 21.0)],
                'next' => null,
            ], 200),
        ]);

        $result = app(RefreshOctopusTariffs::class)->refresh(import: true, export: false);

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        $this->assertDatabaseHas('agile_imports', ['valid_from' => '2026-03-10 12:00:00', 'value_inc_vat' => 21.0]);
        $this->assertDatabaseCount('agile_exports', 0);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'FLUX-EXPORT'));
    }

    public function testAtLeastOneDirectionMustBeSelected(): void
    {
        Http::fake();

        $result = app(RefreshOctopusTariffs::class)->refresh(import: false, export: false);

        $this->assertFalse($result->isSuccess());
        $this->assertStringContainsString('At least one', (string) $result->getMessage());
        Http::assertNothingSent();
    }

    public function testMissingCredentialsFailWithoutCallingOctopus(): void
    {
        Http::fake();
        config(['octopus.api_key' => '']);

        $result = app(RefreshOctopusTariffs::class)->execute();

        $this->assertFalse($result->isSuccess());
        $this->assertStringContainsString('must be configured', (string) $result->getMessage());
        Http::assertNothingSent();
    }

    public function testMissingExportMpanFailsWithoutStoringTheImportRatesAlreadyFetched(): void
    {
        config(['octopus.export_mpan' => ' ']);
        $this->fakeFluxAccount();
        Http::fake([
            '*/standard-unit-rates/*' => Http::response([
                'results' => [$this->rate('2026-03-10T12:00:00Z', 20.0, 21.0)],
                'next' => null,
            ], 200),
        ]);

        $result = app(RefreshOctopusTariffs::class)->execute();

        $this->assertFalse($result->isSuccess());
        $this->assertStringContainsString('export MPAN must be configured', (string) $result->getMessage());
        $this->assertDatabaseCount('agile_imports', 0);
        $this->assertDatabaseCount('agile_exports', 0);
    }

    public function testAccountFailuresDoNotWriteAnyRatesOrLeakCredentials(): void
    {
        Http::fake([
            'https://api.oegb-kraken.energy/v1/accounts/TEST-ACCOUNT/' => Http::sequence()
                ->push(['detail' => 'Invalid API key'], 401)
                ->push('"not an object"', 200, ['Content-Type' => 'application/json']),
        ]);

        $unauthorised = app(RefreshOctopusTariffs::class)->execute();
        $this->assertFalse($unauthorised->isSuccess());
        $this->assertStringNotContainsString('test-api-key', (string) $unauthorised->getMessage());

        $malformed = app(RefreshOctopusTariffs::class)->execute();
        $this->assertFalse($malformed->isSuccess());
        $this->assertStringContainsString('not a JSON object', (string) $malformed->getMessage());

        $this->assertDatabaseCount('agile_imports', 0);
        $this->assertDatabaseCount('agile_exports', 0);
    }

    public function testItFailsWhenNoAgreementCoversTheRefreshPeriod(): void
    {
        $payload = $this->accountPayload('E-1R-FLUX-IMPORT-23-02-14-A', 'E-1R-FLUX-EXPORT-23-02-14-A');
        $payload['properties'][0]['electricity_meter_points'][0]['agreements'][0]['valid_from']
            = '2025-01-01T00:00:00Z';
        $payload['properties'][0]['electricity_meter_points'][0]['agreements'][0]['valid_to']
            = '2025-06-01T00:00:00Z';
        Http::fake([
            'https://api.oegb-kraken.energy/v1/accounts/TEST-ACCOUNT/' => Http::response($payload, 200),
        ]);

        $result = app(RefreshOctopusTariffs::class)->execute();

        $this->assertFalse($result->isSuccess());
        $this->assertStringContainsString(
            'No Octopus import tariff agreement covers the refresh period',
            (string) $result->getMessage(),
        );
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'standard-unit-rates'));
    }

    public function testUnsupportedTariffCodeFormatFails(): void
    {
        Http::fake([
            'https://api.oegb-kraken.energy/v1/accounts/TEST-ACCOUNT/' => Http::response(
                $this->accountPayload('FLUX-IMPORT', 'E-1R-FLUX-EXPORT-23-02-14-A'),
                200,
            ),
        ]);

        $result = app(RefreshOctopusTariffs::class)->refresh(import: true, export: false);

        $this->assertFalse($result->isSuccess());
        $this->assertStringContainsString('unsupported format', (string) $result->getMessage());
    }

    public function testMalformedRateResponsesFailWithoutStoringPartialData(): void
    {
        $this->fakeFluxAccount();
        Http::fake([
            '*/standard-unit-rates/*' => Http::sequence()
                ->push(['next' => null], 200)
                ->push([
                    'results' => [
                        $this->rate('2026-03-10T12:00:00Z', 20.0, 21.0),
                        ['value_exc_vat' => 'n/a', 'value_inc_vat' => 21.0, 'valid_from' => '2026-03-10T12:30:00Z'],
                    ],
                    'next' => null,
                ], 200),
        ]);

        $withoutResults = app(RefreshOctopusTariffs::class)->refresh(import: true, export: false);
        $this->assertFalse($withoutResults->isSuccess());
        $this->assertStringContainsString('results list', (string) $withoutResults->getMessage());

        $invalidRow = app(RefreshOctopusTariffs::class)->refresh(import: true, export: false);
        $this->assertFalse($invalidRow->isSuccess());
        $this->assertStringContainsString('invalid rate row', (string) $invalidRow->getMessage());

        $this->assertDatabaseCount('agile_imports', 0);
    }

    public function testRelativeAndQueryOnlyNextPageLinksAreFollowedOnTheConfiguredHost(): void
    {
        $this->fakeFluxAccount();
        Http::fake([
            '*/standard-unit-rates/*' => Http::sequence()
                ->push([
                    'results' => [$this->rate('2026-03-10T12:00:00Z', 20.0, 21.0)],
                    'next' => '/v1/products/FLUX-IMPORT-23-02-14/electricity-tariffs/'
                        . 'E-1R-FLUX-IMPORT-23-02-14-A/standard-unit-rates/?page=2',
                ], 200)
                ->push([
                    'results' => [$this->rate('2026-03-10T12:30:00Z', 22.0, 23.0)],
                    'next' => '?page=3',
                ], 200)
                ->push([
                    'results' => [$this->rate('2026-03-10T13:00:00Z', 24.0, 25.0)],
                    'next' => null,
                ], 200),
        ]);

        $result = app(RefreshOctopusTariffs::class)->refresh(import: true, export: false);

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        $this->assertSame(3, $result->getData()['import_records']);
        $this->assertDatabaseHas('agile_imports', ['valid_from' => '2026-03-10 13:00:00', 'value_inc_vat' => 25.0]);
        $ratesUrl = 'https://api.oegb-kraken.energy/v1/products/FLUX-IMPORT-23-02-14/electricity-tariffs/'
            . 'E-1R-FLUX-IMPORT-23-02-14-A/standard-unit-rates/';
        $requested = Http::recorded()
            ->map(fn (array $record): string => $record[0]->url())
            ->filter(fn (string $url): bool => str_starts_with($url, $ratesUrl))
            ->values()
            ->all();

        $this->assertCount(3, $requested);
        $this->assertStringContainsString('page_size=1500', $requested[0]);
        $this->assertStringContainsString('period_from=2026-03-09T12', $requested[0]);
        $this->assertSame($ratesUrl . '?page=2', $requested[1]);
        $this->assertSame($ratesUrl . '?page=3', $requested[2]);
    }

    public function testUnsafePaginationIsRejected(): void
    {
        $this->fakeFluxAccount();
        $firstPage = fn (mixed $next): array => [
            'results' => [$this->rate('2026-03-10T12:00:00Z', 20.0, 21.0)],
            'next' => $next,
        ];
        $selfLink = 'https://api.oegb-kraken.energy/v1/products/FLUX-IMPORT-23-02-14/electricity-tariffs/'
            . 'E-1R-FLUX-IMPORT-23-02-14-A/standard-unit-rates/?page=2';

        Http::fake([
            '*/standard-unit-rates/*' => Http::sequence()
                ->push($firstPage('https://evil.example.test/v1/products/x/?page=2'), 200)
                ->push($firstPage(42), 200)
                ->push($firstPage($selfLink), 200)
                ->push($firstPage($selfLink), 200),
        ]);

        $otherHost = app(RefreshOctopusTariffs::class)->refresh(import: true, export: false);
        $this->assertFalse($otherHost->isSuccess());
        $this->assertStringContainsString('outside the configured API host', (string) $otherHost->getMessage());

        $invalidType = app(RefreshOctopusTariffs::class)->refresh(import: true, export: false);
        $this->assertFalse($invalidType->isSuccess());
        $this->assertStringContainsString('invalid next-page URL', (string) $invalidType->getMessage());

        $repeated = app(RefreshOctopusTariffs::class)->refresh(import: true, export: false);
        $this->assertFalse($repeated->isSuccess());
        $this->assertStringContainsString('repeated page', (string) $repeated->getMessage());

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'evil.example.test'));
        $this->assertDatabaseCount('agile_imports', 0);
    }

    public function testBackfillStartInTheFutureIsRejected(): void
    {
        Http::fake();

        $result = app(RefreshOctopusTariffs::class)->refresh(
            from: CarbonImmutable::parse('2026-04-01 00:00:00', 'UTC'),
        );

        $this->assertFalse($result->isSuccess());
        $this->assertStringContainsString('must not be in the future', (string) $result->getMessage());
        Http::assertNothingSent();
    }

    public function testNonDirectDebitRatesAreOnlyUsedWhenNoOtherRateExistsForTheSlot(): void
    {
        $this->fakeFluxAccount();
        Http::fake([
            '*/standard-unit-rates/*' => Http::response([
                'results' => [
                    $this->rate('2026-03-10T12:00:00Z', 90.0, 99.0) + ['payment_method' => 'NON_DIRECT_DEBIT'],
                    $this->rate('2026-03-10T12:00:00Z', 20.0, 21.0) + ['payment_method' => 'DIRECT_DEBIT'],
                    $this->rate('2026-03-10T12:30:00Z', 80.0, 88.0) + ['payment_method' => 'NON_DIRECT_DEBIT'],
                ],
                'next' => null,
            ], 200),
        ]);

        $result = app(RefreshOctopusTariffs::class)->refresh(import: true, export: false);

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        $this->assertDatabaseHas('agile_imports', ['valid_from' => '2026-03-10 12:00:00', 'value_inc_vat' => 21.0]);
        $this->assertDatabaseHas('agile_imports', ['valid_from' => '2026-03-10 12:30:00', 'value_inc_vat' => 88.0]);
    }

    public function testFailedRateFetchLeavesPreviouslyStoredRatesUnchanged(): void
    {
        AgileImport::query()->create([
            'value_exc_vat' => 99.0,
            'value_inc_vat' => 118.8,
            'valid_from' => '2026-03-10 12:00:00',
            'valid_to' => '2026-03-10 12:30:00',
        ]);

        Http::fake([
            'https://api.oegb-kraken.energy/v1/accounts/TEST-ACCOUNT/' => Http::response($this->accountPayload(), 200),
            'https://api.oegb-kraken.energy/v1/products/*' => Http::response([], 503),
        ]);

        $result = app(RefreshOctopusTariffs::class)->execute();

        $this->assertFalse($result->isSuccess());
        $this->assertDatabaseHas('agile_imports', [
            'valid_from' => '2026-03-10 12:00:00',
            'value_exc_vat' => 99.0,
            'value_inc_vat' => 118.8,
        ]);
        $this->assertDatabaseCount('agile_exports', 0);
    }

    private function fakeFluxAccount(): void
    {
        Http::fake([
            'https://api.oegb-kraken.energy/v1/accounts/TEST-ACCOUNT/' => Http::response(
                $this->accountPayload('E-1R-FLUX-IMPORT-23-02-14-A', 'E-1R-FLUX-EXPORT-23-02-14-A'),
                200,
            ),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function accountPayload(?string $importTariff = null, ?string $exportTariff = null): array
    {
        if ($importTariff !== null && $exportTariff !== null) {
            return [
                'properties' => [[
                    'electricity_meter_points' => [
                        [
                            'mpan' => '1111111111111',
                            'agreements' => [[
                                'tariff_code' => $importTariff,
                                'valid_from' => '2026-03-01T00:00:00Z',
                                'valid_to' => null,
                            ]],
                        ],
                        [
                            'mpan' => '2222222222222',
                            'agreements' => [[
                                'tariff_code' => $exportTariff,
                                'valid_from' => '2026-03-01T00:00:00Z',
                                'valid_to' => null,
                            ]],
                        ],
                    ],
                ]],
            ];
        }

        return [
            'properties' => [
                [
                    'electricity_meter_points' => [
                        [
                            'mpan' => '1111111111111',
                            'agreements' => [
                                [
                                    'tariff_code' => 'E-1R-AGILE-24-10-01-A',
                                    'valid_from' => '2026-03-01T00:00:00Z',
                                    'valid_to' => '2026-03-11T00:00:00Z',
                                ],
                                [
                                    'tariff_code' => 'E-1R-AGILE-24-11-01-A',
                                    'valid_from' => '2026-03-11T00:00:00Z',
                                    'valid_to' => null,
                                ],
                            ],
                        ],
                        [
                            'mpan' => '2222222222222',
                            'agreements' => [
                                [
                                    'tariff_code' => 'E-1R-AGILE-OUTGOING-19-05-13-A',
                                    'valid_from' => '2026-03-01T00:00:00Z',
                                    'valid_to' => null,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array{value_exc_vat: float, value_inc_vat: float, valid_from: string, valid_to: string}
     */
    private function rate(string $validFrom, float $valueExcVat, float $valueIncVat): array
    {
        return [
            'value_exc_vat' => $valueExcVat,
            'value_inc_vat' => $valueIncVat,
            'valid_from' => $validFrom,
            'valid_to' => CarbonImmutable::parse($validFrom)->addMinutes(30)->toIso8601String(),
        ];
    }
}
