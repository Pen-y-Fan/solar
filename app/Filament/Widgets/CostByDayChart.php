<?php

namespace App\Filament\Widgets;

use App\Application\Queries\Energy\MonthlyCostByDayQuery;
use Carbon\CarbonImmutable;
use Filament\Widgets\ChartWidget;
use Livewire\Attributes\Reactive;

/**
 * @phpstan-import-type DailyCost from MonthlyCostByDayQuery
 */
class CostByDayChart extends ChartWidget
{
    private const string IMPORT_COLOUR = '239, 68, 68';

    private const string EXPORT_COLOUR = '34, 197, 94';

    protected static bool $isDiscovered = false;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected ?string $maxHeight = '480px';

    protected ?string $heading = 'Cost per day';

    #[Reactive]
    public ?string $month = null;

    protected function getData(): array
    {
        $query = app(MonthlyCostByDayQuery::class);
        $monthKey = array_key_exists((string) $this->month, $query->monthOptions())
            ? (string) $this->month
            : $query->currentMonthKey();
        $days = $query->run($monthKey);

        $this->heading = sprintf(
            'Cost per day for %s',
            CarbonImmutable::parse($days[0]['date'], MonthlyCostByDayQuery::TIMEZONE)->format('F Y'),
        );
        $this->description = $this->describe($days);

        return [
            'datasets' => [
                $this->dataset('Import cost (actual)', $days, 'actual_import_cost', self::IMPORT_COLOUR),
                $this->dataset('Export credit (actual)', $days, 'actual_export_credit', self::EXPORT_COLOUR),
                $this->dataset('Import cost (estimated)', $days, 'estimated_import_cost', self::IMPORT_COLOUR),
                $this->dataset('Export credit (estimated)', $days, 'estimated_export_credit', self::EXPORT_COLOUR),
            ],
            'labels' => array_map(
                static fn (array $day): string => CarbonImmutable::parse($day['date'])->format('j M'),
                $days,
            ),
        ];
    }

    protected function getType(): string
    {
        return 'line';
    }

    protected function getOptions(): array
    {
        return [
            'spanGaps' => false,
            'interaction' => [
                'mode' => 'index',
                'intersect' => false,
            ],
            'scales' => [
                'y' => [
                    'title' => [
                        'display' => true,
                        'text' => 'Import cost above zero, export credit below zero (£)',
                    ],
                ],
            ],
        ];
    }

    /**
     * Import spend is plotted above zero in red and export credit below zero in green; estimates are dashed.
     *
     * @param  list<DailyCost>  $days
     * @return array<string, mixed>
     */
    private function dataset(string $label, array $days, string $key, string $colour): array
    {
        $sign = $colour === self::EXPORT_COLOUR ? -1 : 1;
        $estimated = str_starts_with($key, 'estimated_');

        return [
            'label' => $label,
            'data' => array_map(
                static fn (array $day): ?float => $day[$key] === null ? null : round($sign * $day[$key], 2),
                $days,
            ),
            'borderColor' => sprintf('rgb(%s)', $colour),
            'backgroundColor' => sprintf('rgba(%s, %s)', $colour, $estimated ? '0.08' : '0.3'),
            'borderDash' => $estimated ? [6, 4] : [],
            'borderWidth' => 2,
            'fill' => 'origin',
            'tension' => 0.2,
        ];
    }

    /**
     * Totals for the month plus the past days whose data is missing or incomplete.
     *
     * @param  list<DailyCost>  $days
     */
    private function describe(array $days): string
    {
        $today = CarbonImmutable::now(MonthlyCostByDayQuery::TIMEZONE)->format('Y-m-d');
        $pastDays = array_filter($days, static fn (array $day): bool => $day['date'] < $today);

        $parts = [
            sprintf(
                'Actual: import %s, export %s.',
                $this->total($days, 'actual_import_cost'),
                $this->total($days, 'actual_export_credit'),
            ),
            sprintf(
                'Estimated: import %s, export %s.',
                $this->total($days, 'estimated_import_cost'),
                $this->total($days, 'estimated_export_credit'),
            ),
        ];

        $incompleteActual = $this->dayNumbers(array_filter(
            $pastDays,
            static fn (array $day): bool => ! $day['actual_import_complete'] || ! $day['actual_export_complete'],
        ));
        if ($incompleteActual !== '') {
            $parts[] = sprintf('Actual readings or rates missing or incomplete on: %s.', $incompleteActual);
        }

        $incompleteEstimates = $this->dayNumbers(array_filter(
            $pastDays,
            static fn (array $day): bool => ! $day['estimated_import_complete']
                || ! $day['estimated_export_complete'],
        ));
        if ($incompleteEstimates !== '') {
            $parts[] = sprintf('Strategy estimate missing or incomplete on: %s.', $incompleteEstimates);
        }

        $parts[] = 'Standing charges are not included.';

        return implode(' ', $parts);
    }

    /**
     * @param  list<DailyCost>  $days
     */
    private function total(array $days, string $key): string
    {
        $values = array_filter(array_column($days, $key), static fn (?float $value): bool => $value !== null);

        return $values === [] ? 'no data' : sprintf('£%.2f', array_sum($values));
    }

    /**
     * @param  array<int, DailyCost>  $days
     */
    private function dayNumbers(array $days): string
    {
        return implode(', ', array_map(
            static fn (array $day): string => (string) (int) substr($day['date'], -2),
            $days,
        ));
    }
}
