<?php

declare(strict_types=1);

namespace App\Application\Commands\Strategy;

use App\Application\Commands\Contracts\Command;
use App\Domain\Strategy\Enums\ManualStrategyOption;

final readonly class SetManualStrategyCommand implements Command
{
    public function __construct(
        public ManualStrategyOption $option,
        public string $date,
    ) {
    }
}
