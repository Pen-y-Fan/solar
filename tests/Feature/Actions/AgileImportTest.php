<?php

namespace Tests\Feature\Actions;

use App\Domain\Energy\Actions\AgileImport;
use App\Domain\Energy\Models\AgileImport as AgileImportModel;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class AgileImportTest extends TestCase
{
    use DatabaseMigrations;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function testAgileImportRunSuccess(): void
    {
        // Arrange
        $start = Carbon::parse('2024-06-15 00:00:00', 'UTC');
        $end = Carbon::parse('2024-06-15 00:30:00', 'UTC');
        $valueExcVat = 18.04;
        $valueIncVat = 18.94;
        Carbon::setTestNow($start);
        config([
            'octopus.api_base_url' => 'https://api.oegb-kraken.energy',
            'octopus.api_key' => 'test-api-key',
            'octopus.account' => 'TEST-ACCOUNT',
            'octopus.import_mpan' => '1111111111111',
        ]);

        Http::fake([
            '*v1/accounts/TEST-ACCOUNT/' => Http::response([
                'properties' => [[
                    'electricity_meter_points' => [[
                        'mpan' => '1111111111111',
                        'agreements' => [[
                            'tariff_code' => 'E-1R-AGILE-IMPORT-A',
                            'valid_from' => '2024-06-01T00:00:00Z',
                            'valid_to' => null,
                        ]],
                    ]],
                ]],
            ]),
            '*E-1R-AGILE-IMPORT-A/standard-unit-rates/*' => Http::response([
                'results' => [
                    [
                        'value_exc_vat' => $valueExcVat,
                        'value_inc_vat' => $valueIncVat,
                        'valid_from' => $start->toISOString(),
                        'valid_to' => $end->toISOString(),
                    ],
                ],
            ], 200),
        ]);

        Log::shouldReceive('info')->atLeast()->once();
        $agileImport = new AgileImport();

        // Act
        $agileImport->run();

        // Assertions
        $this->assertDatabaseCount(AgileImportModel::class, 1);
        $result = AgileImportModel::first();

        $this->assertSame($valueExcVat, $result->value_exc_vat);
        $this->assertSame($valueIncVat, $result->value_inc_vat);
        $this->assertSame($start->toDateTimeString(), $result->valid_from->toDateTimeString());
        $this->assertSame($end->toDateTimeString(), $result->valid_to->toDateTimeString());
    }
}
