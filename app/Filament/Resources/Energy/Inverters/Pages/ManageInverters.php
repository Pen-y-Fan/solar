<?php

namespace App\Filament\Resources\Energy\Inverters\Pages;

use App\Application\Commands\Bus\CommandBus;
use App\Application\Commands\Strategy\GetInverterDayDataCommand;
use App\Domain\Energy\Models\Inverter;
use App\Filament\Resources\Energy\Inverters\InverterResource;
use App\Filament\Widgets\InverterCountChart;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Support\Carbon;

class ManageInverters extends ManageRecords
{
    private const string TIMEZONE = 'Europe/London';

    protected static string $resource = InverterResource::class;

    protected function getHeaderWidgets(): array
    {
        return [
            InverterCountChart::class,
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('fetchInverterData')
                ->label('Fetch Inverter Data')
                ->schema([
                    DatePicker::make('date')
                        ->default(fn (): string => $this->defaultFetchDate())
                        ->required(),
                ])
                ->action(function (array $data, CommandBus $bus): void {
                    $date = Carbon::parse($data['date']);
                    $bus->dispatch(new GetInverterDayDataCommand($date->format('Y-m-d')));

                    Notification::make()
                        ->title('Fetching Inverter Data')
                        ->body(sprintf('Data for %s has been requested.', $date->format('d-m-Y')))
                        ->success()
                        ->send();
                }),
        ];
    }

    /**
     * Yesterday in London time, or today once yesterday has been fetched.
     *
     * Yesterday counts as fetched when its last half-hour reading is stored: a fetch made while that day
     * was still in progress only holds readings up to the time of the fetch.
     */
    private function defaultFetchDate(): string
    {
        $today = CarbonImmutable::now(self::TIMEZONE)->startOfDay();

        $yesterdayFetched = Inverter::query()
            ->where('period', '>=', $today->subMinutes(30)->utc())
            ->where('period', '<', $today->utc())
            ->exists();

        return ($yesterdayFetched ? $today : $today->subDay())->format('Y-m-d');
    }
}
