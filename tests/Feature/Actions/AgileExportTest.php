<?php

namespace Tests\Feature\Actions;

use App\Domain\Energy\Actions\AgileExport;
use App\Domain\Energy\Models\AgileExport as AgileExportModel;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class AgileExportTest extends TestCase
{
    use DatabaseMigrations;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function testAgileExportRunSuccess(): void
    {
        // Arrange
        $start = Carbon::parse('2024-06-15 00:00:00', 'UTC');
        $end = Carbon::parse('2024-06-15 00:30:00', 'UTC');
        $valueExcVat = 20.04;
        $valueIncVat = 21.50;
        Carbon::setTestNow($start);
        config([
            'octopus.api_base_url' => 'https://api.oegb-kraken.energy',
            'octopus.api_key' => 'test-api-key',
            'octopus.account' => 'TEST-ACCOUNT',
            'octopus.export_mpan' => '2222222222222',
        ]);

        Http::fake([
            '*v1/accounts/TEST-ACCOUNT/' => Http::response([
                'properties' => [[
                    'electricity_meter_points' => [[
                        'mpan' => '2222222222222',
                        'agreements' => [[
                            'tariff_code' => 'E-1R-AGILE-EXPORT-A',
                            'valid_from' => '2024-06-01T00:00:00Z',
                            'valid_to' => null,
                        ]],
                    ]],
                ]],
            ]),
            '*E-1R-AGILE-EXPORT-A/standard-unit-rates/*' => Http::response([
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

        $agileExport = new AgileExport();

        // Act
        $agileExport->run();

        // Assertions
        $this->assertDatabaseCount(AgileExportModel::class, 1);

        $result = AgileExportModel::first();
        $this->assertSame($valueExcVat, $result->value_exc_vat);
        $this->assertSame($valueIncVat, $result->value_inc_vat);
        $this->assertSame($start->toDateTimeString(), $result->valid_from->toDateTimeString());
        $this->assertSame($end->toDateTimeString(), $result->valid_to->toDateTimeString());
    }
}
