<?php

declare(strict_types=1);

namespace App\Domain\Strategy\Services;

use App\Domain\Strategy\DTOs\StrategyCostCalculatorRequest;
use App\Domain\Strategy\DTOs\StrategyCostCalculatorResult;
use App\Domain\Strategy\Enums\StrategyType;
use App\Domain\Strategy\ValueObjects\BatteryLedger;
use App\Helpers\CalculateBatteryPercentage;

class StrategyCostCalculator
{
    public function calculateTotalCost(StrategyCostCalculatorRequest $request): StrategyCostCalculatorResult
    {
        $totalCost = 0.0;
        $comparisonCost = 0.0;
        $batteryResults = collect();
        $currentBattery = $request->startBattery;
        $calc = new CalculateBatteryPercentage();
        $calc->startBatteryPercentage($request->startBattery);

        $ledgerService = new BatteryLedgerService();
        $usedFallbackValuation = $request->startBatteryAverageCost === null;
        $ledger = new BatteryLedger(
            CalculateBatteryPercentage::percentageToKwh($request->startBattery),
            $request->startBatteryAverageCost
                ?? $ledgerService->fallbackOpeningAverageCost($request->strategies),
        );

        foreach ($request->strategies as $strategy) {
            $chargeStrategy = match ($request->strategyType) {
                StrategyType::Strategy1 => $strategy->strategy1,
                StrategyType::Strategy2 => $strategy->strategy2,
                StrategyType::ManualStrategy => $strategy->strategy_manual ?? false,
            };
            $batteryResult = $calc
                ->isCharging($chargeStrategy)
                ->consumption($strategy->consumption_manual ?? 0.0)
                ->estimatePVkWh($strategy->forecast->pv_estimate ?? 0.0)
                ->calculate();

            $importRate = $strategy->import_value_inc_vat ?? null;
            $exportCredit = $batteryResult->exportAmount * ($strategy->export_value_inc_vat ?? 0.0);

            $ledgerEntry = $ledgerService->applySlot(
                $ledger,
                $strategy->period ?? null,
                $importRate,
                $batteryResult,
            );
            $ledger = $ledgerEntry->ledger;

            $periodCost = ($batteryResult->importAmount + $batteryResult->chargeAmount) * ($importRate ?? 0.0)
                - $exportCredit;
            $totalCost += $periodCost;
            $comparisonCost += $batteryResult->importAmount * ($importRate ?? 0.0)
                + $ledgerEntry->dischargeCostPence
                - $exportCredit;
            $currentBattery = $batteryResult->batteryPercentage;
            $batteryResults->add($batteryResult->withAverageStorageCost(
                $ledger->averageCostPence,
                $ledgerEntry->dischargeCostPence,
            ));
        }

        return new StrategyCostCalculatorResult(
            $totalCost,
            $currentBattery,
            $batteryResults,
            $comparisonCost,
            $ledger->averageCostPence,
            $usedFallbackValuation,
        );
    }
}
