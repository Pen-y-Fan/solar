<?php

declare(strict_types=1);

namespace App\Application\Queries\Strategy;

use App\Domain\Strategy\Models\Strategy;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Builds the read-model series used by the StrategyChart widget.
 *
 * Input: Collection<Strategy> (e.g., page table records)
 * Output: Collection<array{
 *   period_end: \Carbon\CarbonImmutable,
 *   import: float,
 *   export: float,
 *   cost: float,
 *   acc_cost: float,
 *   charging: bool|int|string|null,
 *   battery_percent: float|int|null,
 *   import_accumulative_cost: float,
 *   export_accumulative_cost: float,
 *   battery_discharge_cost: float|null,
 * }>
 */
final class StrategyManualSeriesQuery
{
    /**
     * @param  Collection<int, Strategy>  $strategies
     */
    public function run(Collection $strategies): Collection
    {
        $accumulativeCost = 0.0;
        $exportAccumulativeCost = 0.0;
        $importAccumulativeCost = 0.0;

        /** @var array<int, array{period_end: CarbonImmutable, import: float, export: float, cost: float, acc_cost: float, charging: bool|int|string|null, battery_percent: float|int|null, import_accumulative_cost: float, export_accumulative_cost: float, battery_discharge_cost: float|null}> $data */
        $data = [];

        /** @var Strategy $strategy */
        foreach ($strategies as $strategy) {
            // Maintain the existing widget math but typed
            $import = (float) (($strategy->import_amount ?? 0) + ($strategy->battery_charge_amount ?? 0));
            $export = (float) ($strategy->export_amount ?? 0);

            $importCost = $import * (float) ($strategy->import_value_inc_vat ?? 0);
            $exportCost = $export * (float) ($strategy->export_value_inc_vat ?? 0);

            $batteryDischargeCost = $strategy->battery_discharge_cost === null
                ? null
                : (float) $strategy->battery_discharge_cost;
            $cost = $batteryDischargeCost === null
                ? $importCost - $exportCost
                : ((float) ($strategy->import_amount ?? 0) * (float) ($strategy->import_value_inc_vat ?? 0))
                    + $batteryDischargeCost
                    - $exportCost;
            $accumulativeCost += $cost;

            $importAccumulativeCost += $importCost;
            $exportAccumulativeCost += $exportCost;

            /** @var CarbonImmutable|null $period */
            $period = $strategy->period instanceof CarbonInterface
                ? $strategy->period->toImmutable()
                : null;

            $data[] = [
                'period_end' => $period ?? now()->toImmutable(),
                'import' => $import,
                'export' => $export,
                'import_cost' => $importCost,
                'export_cost' => $exportCost,
                'cost' => $cost,
                'acc_cost' => $accumulativeCost,
                'charging' => $strategy->strategy_manual,
                'battery_percent' => $strategy->battery_percentage_manual,
                'import_accumulative_cost' => $importAccumulativeCost,
                'export_accumulative_cost' => $exportAccumulativeCost,
                'battery_discharge_cost' => $batteryDischargeCost,
            ];
        }

        return collect($data);
    }
}
