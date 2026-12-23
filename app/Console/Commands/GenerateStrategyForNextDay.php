<?php

namespace App\Console\Commands;

use App\Application\Commands\Bus\CommandBus;
use App\Application\Commands\Strategy\GenerateStrategyCommand;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:generate-strategy {period? : Cycle end date in Europe/London, defaults to tomorrow}')]
#[Description('Generate the strategy for a selected cycle date')]
final class GenerateStrategyForNextDay extends Command
{
    public function handle(CommandBus $bus): int
    {
        $period = $this->argument('period');
        $period = is_string($period) && $period !== ''
            ? $period
            : CarbonImmutable::tomorrow('Europe/London')->toDateString();

        $result = $bus->dispatch(new GenerateStrategyCommand(period: $period));
        if (! $result->isSuccess()) {
            $this->error($result->getMessage() ?? 'Strategy generation failed');

            return self::FAILURE;
        }

        $this->info($result->getMessage() ?? 'Strategy generated');

        return self::SUCCESS;
    }
}
