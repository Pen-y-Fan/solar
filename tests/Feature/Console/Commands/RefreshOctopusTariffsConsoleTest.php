<?php

declare(strict_types=1);

namespace Tests\Feature\Console\Commands;

use App\Application\Commands\Bus\CommandBus;
use App\Application\Commands\Energy\RefreshOctopusTariffsCommand;
use App\Support\Actions\ActionResult;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

final class RefreshOctopusTariffsConsoleTest extends TestCase
{
    public function testArtisanEntryPointDispatchesTariffRefresh(): void
    {
        $commandBus = Mockery::mock(CommandBus::class);
        $this->app->instance(CommandBus::class, $commandBus);
        $commandBus->shouldReceive('dispatch')
            ->with(Mockery::type(RefreshOctopusTariffsCommand::class))
            ->once()
            ->andReturn(ActionResult::success(null, 'Tariffs refreshed'));

        $this->artisan('app:refresh-octopus-tariffs')
            ->expectsOutputToContain('Tariffs refreshed')
            ->assertSuccessful();
    }

    public function testArtisanEntryPointPassesTheBackfillDateAndReportsFailures(): void
    {
        $commandBus = Mockery::mock(CommandBus::class);
        $this->app->instance(CommandBus::class, $commandBus);
        $commandBus->shouldReceive('dispatch')
            ->with(Mockery::on(
                static fn (mixed $command): bool => $command instanceof RefreshOctopusTariffsCommand
                    && $command->from === '2026-11-09',
            ))
            ->once()
            ->andReturn(ActionResult::failure('Refresh failed'));

        $this->artisan('app:refresh-octopus-tariffs', ['--from' => '2026-11-09'])
            ->expectsOutputToContain('Refresh failed')
            ->assertFailed();
    }

    public function testInvalidBackfillDateIsRejectedWithoutCallingOctopus(): void
    {
        Http::fake();

        $this->artisan('app:refresh-octopus-tariffs', ['--from' => '09-11-2026'])
            ->assertFailed();

        Http::assertNothingSent();
    }

    public function testTariffRefreshIsScheduledDailyInLondonTime(): void
    {
        /** @var Collection<int, Event> $events */
        $events = collect(app(Schedule::class)->events());
        $event = $events->first(
            static fn (Event $event): bool => str_contains(
                (string) $event->command,
                'app:refresh-octopus-tariffs',
            ),
        );

        $this->assertNotNull($event);
        $this->assertSame('30 16 * * *', $event->expression);
        $this->assertSame('Europe/London', $event->timezone);
    }
}
