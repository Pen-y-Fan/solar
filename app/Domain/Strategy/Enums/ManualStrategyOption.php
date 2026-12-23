<?php

declare(strict_types=1);

namespace App\Domain\Strategy\Enums;

enum ManualStrategyOption: string
{
    case Strategy1 = 'strategy1';
    case Strategy2 = 'strategy2';
    case DischargeBattery = 'discharge';
    case ChargeBattery = 'charge';
}
