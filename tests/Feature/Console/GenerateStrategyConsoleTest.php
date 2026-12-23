<?php

namespace Tests\Feature\Console;

use App\Application\Commands\Bus\CommandBus;
use App\Application\Commands\Strategy\GenerateStrategyCommand;
use App\Support\Actions\ActionResult;
use Carbon\CarbonImmutable;
use Mockery;
use Tests\TestCase;

final class GenerateStrategyConsoleTest extends TestCase
{
    public function testDefaultsToTomorrowInLondonDuringWinter(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-23 16:35:00', 'UTC'));
        $commandBus = Mockery::mock(CommandBus::class);
        $commandBus->shouldReceive('dispatch')
            ->once()
            ->with(Mockery::on(
                static fn (mixed $command): bool => $command instanceof GenerateStrategyCommand
                    && $command->period === '2026-12-24',
            ))
            ->andReturn(ActionResult::success(null, 'Strategies generated'));
        $this->app->instance(CommandBus::class, $commandBus);

        $this->artisan('app:generate-strategy')
            ->expectsOutputToContain('Strategies generated')
            ->assertSuccessful();
    }

    public function testDefaultsToTomorrowInLondonDuringSummer(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-06-22 16:35:00', 'UTC'));
        $commandBus = Mockery::mock(CommandBus::class);
        $commandBus->shouldReceive('dispatch')
            ->once()
            ->with(Mockery::on(
                static fn (mixed $command): bool => $command instanceof GenerateStrategyCommand
                    && $command->period === '2026-06-23',
            ))
            ->andReturn(ActionResult::success(null, 'Strategies generated'));
        $this->app->instance(CommandBus::class, $commandBus);

        $this->artisan('app:generate-strategy')
            ->expectsOutputToContain('Strategies generated')
            ->assertSuccessful();
    }

    public function testExplicitCycleDateIsPassedThroughAndFailuresAreReported(): void
    {
        $commandBus = Mockery::mock(CommandBus::class);
        $commandBus->shouldReceive('dispatch')
            ->once()
            ->with(Mockery::on(
                static fn (mixed $command): bool => $command instanceof GenerateStrategyCommand
                    && $command->period === '2026-12-28',
            ))
            ->andReturn(ActionResult::failure('Strategy generation failed'));
        $this->app->instance(CommandBus::class, $commandBus);

        $this->artisan('app:generate-strategy', ['period' => '2026-12-28'])
            ->expectsOutputToContain('Strategy generation failed')
            ->assertExitCode(1);
    }
}
