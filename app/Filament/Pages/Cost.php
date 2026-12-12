<?php

namespace App\Filament\Pages;

use App\Application\Queries\Energy\MonthlyCostByDayQuery;
use App\Filament\Widgets\CostByDayChart;
use BackedEnum;
use Filament\Actions\SelectAction;
use Filament\Pages\Page;

class Cost extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $title = 'Cost';

    protected static ?string $slug = 'cost';

    /**
     * Selected month formatted as `mm-yyyy`.
     */
    public string $month = '';

    public function mount(): void
    {
        $this->month = app(MonthlyCostByDayQuery::class)->currentMonthKey();
    }

    public function updatedMonth(): void
    {
        $query = app(MonthlyCostByDayQuery::class);

        if (! array_key_exists($this->month, $query->monthOptions())) {
            $this->month = $query->currentMonthKey();
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            SelectAction::make('month')
                ->label('Month')
                ->options(fn (): array => app(MonthlyCostByDayQuery::class)->monthOptions()),
        ];
    }

    protected function getHeaderWidgets(): array
    {
        return [
            CostByDayChart::class,
        ];
    }

    public function getHeaderWidgetsColumns(): int|array
    {
        return 1;
    }

    /**
     * @return array<string, mixed>
     */
    public function getWidgetData(): array
    {
        return [
            'month' => $this->month,
        ];
    }
}
