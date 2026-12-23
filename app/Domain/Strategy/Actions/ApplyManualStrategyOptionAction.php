<?php

declare(strict_types=1);

namespace App\Domain\Strategy\Actions;

use App\Domain\Strategy\Enums\ManualStrategyOption;
use App\Domain\Strategy\Helpers\DateUtils;
use App\Domain\Strategy\Models\Strategy;

final class ApplyManualStrategyOptionAction
{
    public function execute(ManualStrategyOption $option, string $date): int
    {
        [$start, $end] = DateUtils::calculateDateRange1600to1600($date);
        $strategies = Strategy::query()
            ->where('period', '>=', $start)
            ->where('period', '<', $end)
            ->orderBy('period')
            ->get(['id', 'period', 'strategy1', 'strategy2']);

        $updates = [];
        foreach ($strategies as $strategy) {
            if ($strategy->period === null) {
                continue;
            }

            $localTime = $strategy->period->timezone('Europe/London')->format('H:i');
            $isPeakPeriod = $localTime >= '16:00' && $localTime < '19:00';

            $updates[] = [
                'id' => $strategy->id,
                'strategy_manual' => $isPeakPeriod
                    ? false
                    : $this->shouldCharge($option, $strategy, $localTime),
            ];
        }

        if ($updates !== []) {
            Strategy::upsert($updates, ['id'], ['strategy_manual']);
        }

        return count($updates);
    }

    private function shouldCharge(ManualStrategyOption $option, Strategy $strategy, string $localTime): bool
    {
        return match ($option) {
            ManualStrategyOption::Strategy1 => (bool) $strategy->strategy1,
            ManualStrategyOption::Strategy2 => (bool) $strategy->strategy2,
            ManualStrategyOption::DischargeBattery => false,
            ManualStrategyOption::ChargeBattery => $localTime >= '19:00' || $localTime < '16:00',
        };
    }
}
