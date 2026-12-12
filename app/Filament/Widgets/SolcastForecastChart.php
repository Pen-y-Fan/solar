<?php

namespace App\Filament\Widgets;

use App\Domain\Forecasting\Models\Forecast;
use Filament\Widgets\ChartWidget;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

class SolcastForecastChart extends ChartWidget
{
    protected ?string $heading = 'Solcast forecast';

    protected ?string $pollingInterval = '120s';

    protected function getData(): array
    {
        $rawData = $this->getDatabaseData();

        if ($rawData->count() === 0) {
            $this->heading = 'No data for Solcast forecast';

            return [];
        }

        $this->heading = sprintf(
            'Solcast forecast for %s to %s (last updated %s)',
            Carbon::parse($rawData->first()['period_end'], 'UTC')
                ->timezone('Europe/London')
                ->format('D jS M Y H:i'),
            Carbon::parse($rawData->last()['period_end'], 'UTC')
                ->timezone('Europe/London')
                ->format('jS M H:i'),
            Carbon::parse($rawData->last()['updated_at'], 'UTC')
                ->timezone('Europe/London')
                ->format('D jS M Y H:i'),
        );

        return [
            'datasets' => [
                [
                    'label' => 'Forecast (10%)',
                    'data' => $rawData->map(fn ($item): string => $item['pv_estimate10']),
                    'fill' => '+1',
                    'backgroundColor' => 'rgba(75, 192, 192, 0.2)',
                    'borderColor' => 'rgb(75, 192, 192)',
                ],
                [
                    'label' => 'Forecast',
                    'data' => $rawData->map(fn ($item): string => $item['pv_estimate']),
                    'fill' => '+1',
                    'backgroundColor' => 'rgba(255, 99, 132, 0.2)',
                    'borderColor' => 'rgb(255, 99, 132)',
                ],
                [
                    'label' => 'Forecast (90%)',
                    'data' => $rawData->map(fn ($item): string => $item['pv_estimate90']),
                ],
            ],
            'labels' => $rawData->map(fn ($item): string => Carbon::parse($item['period_end'], 'UTC')
                ->timezone('Europe/London')
                ->format('H:i')),
        ];
    }

    private function getDatabaseData(): Collection
    {
        return Forecast::query()
            ->where('period_end', '>=', now()->startOfHour())
            ->orderBy('period_end')
            ->limit(48)
            ->get();
    }

    protected function getType(): string
    {
        return 'line';
    }
}
