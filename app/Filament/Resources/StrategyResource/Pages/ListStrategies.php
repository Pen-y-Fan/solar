<?php

namespace App\Filament\Resources\StrategyResource\Pages;

use App\Application\Commands\Bus\CommandBus;
use App\Application\Commands\Energy\RefreshOctopusTariffsCommand;
use App\Application\Commands\Strategy\CalculateBatteryCommand;
use App\Domain\Strategy\Models\Strategy;
use App\Filament\Resources\StrategyResource;
use App\Filament\Resources\StrategyResource\Widgets\CostChart;
use App\Filament\Resources\StrategyResource\Widgets\ElectricImportExportChart;
use App\Filament\Resources\StrategyResource\Widgets\StrategyChart;
use Filament\Actions;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Pages\Concerns\ExposesTableToWidgets;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Carbon;

class ListStrategies extends ListRecords
{
    use ExposesTableToWidgets;

    protected static string $resource = StrategyResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('fetchTariff')
                ->label('Fetch Tariff')
                ->icon('heroicon-m-arrow-down-tray')
                ->color('gray')
                ->modalDescription(
                    'Fetches the import and export rates of the Octopus account tariff for the last 24 hours and'
                    . ' the next 48 hours.'
                )
                ->modalSubmitActionLabel('Fetch')
                ->schema([
                    DatePicker::make('from')
                        ->label('Backfill from')
                        ->helperText('Optional: also fetch the rates since this date.')
                        ->maxDate(fn (): string => now('Europe/London')->format('Y-m-d')),
                ])
                ->action(function (array $data, CommandBus $bus): void {
                    $from = filled($data['from'] ?? null)
                        ? Carbon::parse($data['from'])->format('Y-m-d')
                        : null;

                    $result = $bus->dispatch(new RefreshOctopusTariffsCommand($from));

                    if (! $result->isSuccess()) {
                        Notification::make()
                            ->title('Tariff fetch failed')
                            ->body($result->getMessage() ?? 'Octopus tariff refresh failed.')
                            ->danger()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title('Tariff fetched')
                        ->body($result->getMessage() ?? 'Octopus tariff rates refreshed.')
                        ->success()
                        ->send();
                }),
            Actions\CreateAction::make(),
        ];
    }

    public function mount(): void
    {
        parent::mount();

        $this->checkAndRunPendingCalculations();
    }

    public function updatedTableFilters(): void
    {
        $this->checkAndRunPendingCalculations();
    }

    private function checkAndRunPendingCalculations(): void
    {
        $date = now()->format('Y-m-d');
        if (isset($this->tableFilters['period']['value'])) {
            $date = $this->tableFilters['period']['value'];
        }

        $hasPending = Strategy::query()
            ->whereDate('period', $date)
            ->whereNull('battery_percentage1')
            ->exists();

        if ($hasPending) {
            /** @var CommandBus $bus */
            $bus = app(CommandBus::class);
            $bus->dispatch(new CalculateBatteryCommand(date: $date));
        }
    }

    public function getHeaderWidgets(): array
    {
        $date = now()->format('Y-m-d');
        if (isset($this->tableFilters['period']['value'])) {
            $date = $this->tableFilters['period']['value'];
        }

        $widgets = [
            CostChart::class,
            StrategyChart::class,
        ];

        if (! ($date === now()->format('Y-m-d') || $date === now()->addDay()->format('Y-m-d'))) {
            $widgets[] = ElectricImportExportChart::class;
        }

        return $widgets;
    }
}
