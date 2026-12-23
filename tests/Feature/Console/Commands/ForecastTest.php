<?php

namespace Tests\Feature\Console\Commands;

use App\Console\Commands\Forecast as ForecastCommand;
use App\Domain\Forecasting\Models\ActualForecast;
use App\Domain\Forecasting\Models\Forecast;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class ForecastTest extends TestCase
{
    use RefreshDatabase;

    public function testForecastConsoleCommand(): void
    {
        // Arrange
        // Mock Solcast configuration to provide required API credentials
        config([
            'solcast.api_key' => 'test-api-key',
            'solcast.resource_id' => 'test-resource-id',
        ]);

        Http::fake([
            'https://api.solcast.com.au/rooftop_sites/*/forecasts/*' => Http::response([
                'forecasts' => [
                    [
                        'period_end' => now()->addHour()->toISOString(),
                        'pv_estimate' => 0.7,
                        'pv_estimate10' => 0.6,
                        'pv_estimate90' => 0.8,
                    ],
                ],
            ], 200),

            'https://api.solcast.com.au/rooftop_sites/*/estimated_actuals*' => Http::response([
                'estimated_actuals' => [
                    [
                        'period_end' => now()->addHour()->toISOString(),
                        'pv_estimate' => 0.9,
                    ],
                ],
            ], 200),
        ]);

        Log::spy();

        $estimate = fake()->randomFloat(4);
        $forecast = new Forecast();
        $forecast->period_end = now()->subDay()->startOfHour();
        $forecast->pv_estimate = $estimate;
        $forecast->pv_estimate10 = $estimate * 0.1;
        $forecast->pv_estimate90 = $estimate * 1.1;
        $forecast->updated_at = now()->subDay()->startOfHour();
        $forecast->save();

        $actualForecast = new ActualForecast();
        $actualForecast->period_end = now()->subDay()->startOfHour();
        $actualForecast->pv_estimate = $estimate;
        $actualForecast->updated_at = now()->subDay()->startOfHour();
        $actualForecast->save();

        // Act & Assert
        $this->artisan((new ForecastCommand())->getName())
            ->expectsOutputToContain('Forecast has been fetched!')
            ->expectsOutputToContain('Actual forecast has been fetched!')
            ->assertSuccessful();

        $this->assertDatabaseHas('forecasts', [
            'pv_estimate' => 0.7,
            'pv_estimate10' => 0.6,
            'pv_estimate90' => 0.8,
        ]);

        $this->assertDatabaseHas('actual_forecasts', [
            'pv_estimate' => 0.9,
        ]);
    }

    public function testForecastIsScheduledEveryEightHoursInUtcWithoutOverlapping(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(static fn (Event $event): bool => str_contains((string) $event->command, 'app:forecast'))
            ->values();

        $this->assertSame(
            ['0 0 * * *', '2 8 * * *', '4 16 * * *'],
            $events->map(static fn (Event $event): string => $event->expression)->all(),
        );

        foreach ($events as $event) {
            $this->assertSame('UTC', $event->timezone);
            $this->assertTrue($event->withoutOverlapping);
            $this->assertStringNotContainsString('--force', (string) $event->command);
        }
    }

    public function testInverterAndStrategyJobsAreScheduledAfterTheirInputs(): void
    {
        $events = collect(app(Schedule::class)->events());
        $inverterEvents = $events->filter(
            static fn (Event $event): bool => str_contains((string) $event->command, 'solis:inverter-data'),
        );
        $strategyEvent = $events->first(
            static fn (Event $event): bool => str_contains((string) $event->command, 'app:generate-strategy'),
        );

        $this->assertSame(
            ['0 1 * * *', '30 16 * * *'],
            $inverterEvents->map(static fn (Event $event): string => $event->expression)->values()->all(),
        );
        foreach ($inverterEvents as $event) {
            $this->assertSame('Europe/London', $event->timezone);
            $this->assertTrue($event->withoutOverlapping);
        }

        $this->assertNotNull($strategyEvent);
        $this->assertSame('35 16 * * *', $strategyEvent->expression);
        $this->assertSame('UTC', $strategyEvent->timezone);
        $this->assertTrue($strategyEvent->withoutOverlapping);
    }

    public function testScheduledRunsStayWithinTheAllowanceAndMinimumIntervals(): void
    {
        config([
            'solcast.api_key' => 'test-api-key',
            'solcast.resource_id' => 'test-resource-id',
        ]);
        $this->fakeSolcast();
        Log::spy();

        // Worst case: the first run fires at the last second of its minute, later runs at the first second.
        foreach (['2026-12-12 00:00:59', '2026-12-12 08:02:00', '2026-12-12 16:04:00'] as $runAt) {
            $this->travelTo(Carbon::parse($runAt, 'UTC'));

            $this->artisan('app:forecast')
                ->expectsOutputToContain('Forecast has been fetched!')
                ->expectsOutputToContain('Actual forecast has been fetched!')
                ->assertSuccessful();
        }

        Http::assertSentCount(6);
        $this->assertDatabaseHas('solcast_allowance_states', ['count' => 6]);

        // A further run on the same day is refused by the daily cap without calling Solcast.
        $this->travelTo(Carbon::parse('2026-12-12 23:00:00', 'UTC'));
        $this->artisan('app:forecast')
            ->expectsOutputToContain('daily cap reached')
            ->assertExitCode(2);

        Http::assertSentCount(6);
    }

    public function testRateLimitBackoffStopsTheNextScheduledRunFromCallingSolcast(): void
    {
        config([
            'solcast.api_key' => 'test-api-key',
            'solcast.resource_id' => 'test-resource-id',
        ]);
        Http::fake(['https://api.solcast.com.au/*' => Http::response(['message' => 'Too many requests'], 429)]);
        Log::spy();

        $this->travelTo(Carbon::parse('2026-12-12 08:02:00', 'UTC'));
        $this->artisan('app:forecast')->assertExitCode(3);
        $sentDuringRateLimitedRun = Http::recorded()->count();

        $this->travelTo(Carbon::parse('2026-12-12 16:01:00', 'UTC'));
        $this->artisan('app:forecast')
            ->expectsOutputToContain('backoff active')
            ->assertExitCode(2);

        Http::assertSentCount($sentDuringRateLimitedRun);
    }

    private function fakeSolcast(): void
    {
        Http::fake([
            'https://api.solcast.com.au/rooftop_sites/*/forecasts/*' => Http::response([
                'forecasts' => [
                    [
                        'period_end' => '2026-12-13T12:00:00.0000000Z',
                        'pv_estimate' => 0.7,
                        'pv_estimate10' => 0.6,
                        'pv_estimate90' => 0.8,
                    ],
                ],
            ], 200),
            'https://api.solcast.com.au/rooftop_sites/*/estimated_actuals*' => Http::response([
                'estimated_actuals' => [
                    [
                        'period_end' => '2026-12-12T12:00:00.0000000Z',
                        'pv_estimate' => 0.9,
                    ],
                ],
            ], 200),
        ]);
    }
}
