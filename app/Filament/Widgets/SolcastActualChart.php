<?php

namespace App\Filament\Widgets;

use App\Domain\Forecasting\Models\ActualForecast;
use Filament\Widgets\ChartWidget;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

class SolcastActualChart extends ChartWidget
{
    protected ?string $heading = 'Solcast actual';

    protected ?string $pollingInterval = '120s';

    protected function getData(): array
    {
        $rawData = $this->getDatabaseData();

        if ($rawData->count() === 0) {
            $this->heading = 'No data for Solcast actual';

            return [];
        }
        $lastRecord = $rawData->last();

        $this->heading = sprintf(
            'Solcast actual from %s to %s (last updated %s)',
            Carbon::parse($rawData->first()['period_end'], 'UTC')
                ->timezone('Europe/London')
                ->format('D jS M Y H:i'),
            Carbon::parse($lastRecord['period_end'], 'UTC')
                ->timezone('Europe/London')
                ->format('jS M H:i'),
            Carbon::parse($lastRecord['updated_at'], 'UTC')
                ->timezone('Europe/London')
                ->format('D jS M H:i')
        );

        return [
            'datasets' => [
                [
                    'label' => 'Solcast actual',
                    'data' => $rawData->map(function ($item) {
                        return $item['pv_estimate'];
                    }),
                ],
            ],
            'labels' => $rawData->map(function ($item) {
                return Carbon::parse($item['period_end'], 'UTC')
                    ->timezone('Europe/London')
                    ->format('H:i');
            }),
        ];
    }

    protected function getType(): string
    {
        return 'line';
    }

    private function getDatabaseData(): Collection
    {
        return ActualForecast::query()
            ->where('period_end', '>=', now()->startOfHour()->subDay())->orderBy('period_end')
            ->limit(48)
            ->get();
    }
}
