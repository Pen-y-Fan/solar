<?php

namespace App\Application\Commands\Energy;

use App\Application\Commands\Contracts\Command;

final class RefreshOctopusTariffsCommand implements Command
{
    /**
     * @param  string|null  $from  Optional Europe/London date (Y-m-d) to backfill historical rates from.
     */
    public function __construct(public ?string $from = null)
    {
    }
}
