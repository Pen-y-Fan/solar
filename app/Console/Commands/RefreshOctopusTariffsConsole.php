<?php

namespace App\Console\Commands;

use App\Application\Commands\Bus\CommandBus;
use App\Application\Commands\Energy\RefreshOctopusTariffsCommand;
use Illuminate\Console\Command;

final class RefreshOctopusTariffsConsole extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:refresh-octopus-tariffs
        {--from= : Backfill rates from this Europe/London date (Y-m-d)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Refresh account-specific Octopus import and export tariffs';

    /**
     * Execute the console command.
     */
    public function handle(CommandBus $commandBus): int
    {
        $from = $this->option('from');
        $result = $commandBus->dispatch(new RefreshOctopusTariffsCommand(
            is_string($from) && $from !== '' ? $from : null,
        ));

        if (! $result->isSuccess()) {
            $this->error($result->getMessage() ?? 'Octopus tariff refresh failed.');

            return self::FAILURE;
        }

        $this->info($result->getMessage() ?? 'Octopus tariff rates refreshed.');

        return self::SUCCESS;
    }
}
