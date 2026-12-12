<?php

declare(strict_types=1);

namespace App\Domain\Strategy\Exceptions;

use RuntimeException;

final class MissingBatteryValuationException extends RuntimeException
{
    public static function noFluxRate(): self
    {
        return new self(
            'Battery storage cost is unknown: no previous cycle value and no Flux import rate are available.'
        );
    }
}
