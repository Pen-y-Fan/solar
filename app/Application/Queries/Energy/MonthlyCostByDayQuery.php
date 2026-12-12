<?php

declare(strict_types=1);

namespace App\Application\Queries\Energy;

use App\Domain\Energy\Models\AgileExport;
use App\Domain\Energy\Models\AgileImport;
use App\Domain\Energy\Models\OctopusExport;
use App\Domain\Energy\Models\OctopusImport;
use App\Domain\Energy\Models\OutgoingOctopus;
use App\Domain\Strategy\Models\Strategy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

/**
 * Daily import spend and export credit for one month, grouped by Europe/London calendar day.
 *
 * Actual values come from the Octopus meter readings priced with the stored half-hour rates; estimated
 * values come from the strategy slots. The meter streams, rates and strategy slots are aggregated
 * independently. A value is null when nothing could be priced for the day and its `*_complete` flag is
 * false when fewer half-hour slots than the day contains could be priced. Standing charges and battery
 * valuation are not included.
 *
 * @phpstan-type DailyCost array{
 *     date: string,
 *     expected_slots: int,
 *     actual_import_cost: float|null,
 *     actual_export_credit: float|null,
 *     estimated_import_cost: float|null,
 *     estimated_export_credit: float|null,
 *     actual_import_complete: bool,
 *     actual_export_complete: bool,
 *     estimated_import_complete: bool,
 *     estimated_export_complete: bool,
 * }
 */
final class MonthlyCostByDayQuery
{
    public const string TIMEZONE = 'Europe/London';

    public const int SELECTABLE_MONTHS = 12;

    private const int SLOT_SECONDS = 1800;

    /**
     * The current month and the preceding eleven months, newest first, keyed by `mm-yyyy`.
     *
     * @return array<string, string>
     */
    public function monthOptions(): array
    {
        $month = CarbonImmutable::now(self::TIMEZONE)->startOfMonth();
        $options = [];

        for ($index = 0; $index < self::SELECTABLE_MONTHS; $index++) {
            $options[$month->format('m-Y')] = $month->format('F Y');
            $month = $month->subMonthNoOverflow();
        }

        return $options;
    }

    public function currentMonthKey(): string
    {
        return CarbonImmutable::now(self::TIMEZONE)->format('m-Y');
    }

    /**
     * @param  string  $monthKey  Month formatted as `mm-yyyy`, for example `11-2026`.
     * @return list<DailyCost>  One entry per calendar day of the month, in date order.
     */
    public function run(string $monthKey): array
    {
        $monthStart = $this->parseMonthKey($monthKey);
        $monthEnd = $monthStart->addMonth();
        $fromUtc = $monthStart->utc();
        $toUtc = $monthEnd->utc();

        $importReadings = $this->valuesByTimestamp(OctopusImport::query(), 'interval_start', $fromUtc, $toUtc);
        $exportReadings = $this->valuesByTimestamp(OctopusExport::query(), 'interval_start', $fromUtc, $toUtc);
        $importRates = $this->valuesByTimestamp(AgileImport::query(), 'valid_from', $fromUtc, $toUtc);
        $exportRates = $this->valuesByTimestamp(AgileExport::query(), 'valid_from', $fromUtc, $toUtc);
        $strategies = $this->valuesByTimestamp(Strategy::query(), 'period', $fromUtc, $toUtc);

        $days = [];

        for ($day = $monthStart; $day->lessThan($monthEnd); $day = $day->addDay()) {
            $days[] = $this->dailyCost(
                $day,
                $importReadings,
                $exportReadings,
                $importRates,
                $exportRates,
                $strategies,
            );
        }

        return $days;
    }

    /**
     * @param  array<int, object>  $importReadings
     * @param  array<int, object>  $exportReadings
     * @param  array<int, object>  $importRates
     * @param  array<int, object>  $exportRates
     * @param  array<int, object>  $strategies
     * @return DailyCost
     */
    private function dailyCost(
        CarbonImmutable $day,
        array $importReadings,
        array $exportReadings,
        array $importRates,
        array $exportRates,
        array $strategies,
    ): array {
        $dayStart = $day->getTimestamp();
        $dayEnd = $day->addDay()->getTimestamp();
        $expectedSlots = intdiv($dayEnd - $dayStart, self::SLOT_SECONDS);

        $pence = [
            'actual_import' => 0.0,
            'actual_export' => 0.0,
            'estimated_import' => 0.0,
            'estimated_export' => 0.0,
        ];
        $slots = [
            'actual_import' => 0,
            'actual_export' => 0,
            'estimated_import' => 0,
            'estimated_export' => 0,
        ];

        for ($slot = $dayStart; $slot < $dayEnd; $slot += self::SLOT_SECONDS) {
            $importKwh = $this->number($importReadings[$slot] ?? null, 'consumption');
            $importRate = $this->number($importRates[$slot] ?? null, 'value_inc_vat');
            if ($importKwh !== null && $importRate !== null) {
                $pence['actual_import'] += $importKwh * $importRate;
                $slots['actual_import']++;
            }

            $exportKwh = $this->number($exportReadings[$slot] ?? null, 'consumption');
            $exportRate = $this->exportRate($exportRates[$slot] ?? null, $slot);
            if ($exportKwh !== null && $exportRate !== null) {
                $pence['actual_export'] += $exportKwh * $exportRate;
                $slots['actual_export']++;
            }

            $strategy = $strategies[$slot] ?? null;
            $estimatedImportKwh = $this->number($strategy, 'import_amount');
            $estimatedImportRate = $this->number($strategy, 'import_value_inc_vat');
            if ($estimatedImportKwh !== null && $estimatedImportRate !== null) {
                $gridChargeKwh = $this->number($strategy, 'battery_charge_amount') ?? 0.0;
                $pence['estimated_import'] += ($estimatedImportKwh + $gridChargeKwh) * $estimatedImportRate;
                $slots['estimated_import']++;
            }

            $estimatedExportKwh = $this->number($strategy, 'export_amount');
            $estimatedExportRate = $this->number($strategy, 'export_value_inc_vat');
            if ($estimatedExportKwh !== null && $estimatedExportRate !== null) {
                $pence['estimated_export'] += $estimatedExportKwh * $estimatedExportRate;
                $slots['estimated_export']++;
            }
        }

        return [
            'date' => $day->format('Y-m-d'),
            'expected_slots' => $expectedSlots,
            'actual_import_cost' => $this->pounds($pence['actual_import'], $slots['actual_import']),
            'actual_export_credit' => $this->pounds($pence['actual_export'], $slots['actual_export']),
            'estimated_import_cost' => $this->pounds($pence['estimated_import'], $slots['estimated_import']),
            'estimated_export_credit' => $this->pounds($pence['estimated_export'], $slots['estimated_export']),
            'actual_import_complete' => $slots['actual_import'] === $expectedSlots,
            'actual_export_complete' => $slots['actual_export'] === $expectedSlots,
            'estimated_import_complete' => $slots['estimated_import'] === $expectedSlots,
            'estimated_export_complete' => $slots['estimated_export'] === $expectedSlots,
        ];
    }

    private function parseMonthKey(string $monthKey): CarbonImmutable
    {
        if (preg_match('/^(0[1-9]|1[0-2])-(\d{4})$/', $monthKey, $matches) !== 1) {
            throw new InvalidArgumentException('The month must use the mm-yyyy format, for example 11-2026.');
        }

        return CarbonImmutable::create((int) $matches[2], (int) $matches[1], 1, 0, 0, 0, self::TIMEZONE);
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return array<int, object>  Rows keyed by the Unix timestamp of the start of their half-hour slot.
     */
    private function valuesByTimestamp(
        Builder $query,
        string $timeColumn,
        CarbonImmutable $fromUtc,
        CarbonImmutable $toUtc,
    ): array {
        $rows = [];

        $query
            ->where($timeColumn, '>=', $fromUtc)
            ->where($timeColumn, '<', $toUtc)
            ->toBase()
            ->get()
            ->each(static function (object $row) use (&$rows, $timeColumn): void {
                $rows[CarbonImmutable::parse((string) $row->{$timeColumn}, 'UTC')->getTimestamp()] = $row;
            });

        return $rows;
    }

    private function number(?object $row, string $column): ?float
    {
        $value = $row->{$column} ?? null;

        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * Export is paid at the VAT-exclusive stored rate; intervals without a stored rate fall back to the
     * historical fixed Outgoing rate when one applied.
     */
    private function exportRate(?object $rate, int $slot): ?float
    {
        return $this->number($rate, 'value_exc_vat')
            ?? $this->number($rate, 'value_inc_vat')
            ?? OutgoingOctopus::historicalRate(CarbonImmutable::createFromTimestampUTC($slot));
    }

    private function pounds(float $pence, int $pricedSlots): ?float
    {
        return $pricedSlots === 0 ? null : round($pence / 100, 4);
    }
}
