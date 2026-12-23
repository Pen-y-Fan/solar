<?php

namespace Tests\Feature\Application\Commands;

use App\Application\Commands\Bus\CommandBus;
use App\Application\Commands\Strategy\SetManualStrategyCommand;
use App\Domain\Strategy\Enums\ManualStrategyOption;
use App\Domain\Strategy\Helpers\DateUtils;
use App\Domain\Strategy\Models\Strategy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class SetManualStrategyCommandHandlerTest extends TestCase
{
    use RefreshDatabase;

    public function testEachManualOptionUsesTheSelectedCycleAndRecalculatesTheBattery(): void
    {
        $date = '2026-12-13';
        [$start, $end] = DateUtils::calculateDateRange1600to1600($date);
        Strategy::factory()->create([
            'period' => $start->copy()->subMinutes(30),
            'battery_percentage_manual' => 100,
            'battery_average_cost' => 20.0,
        ]);

        $strategies = collect();
        for ($slot = 0; $slot < 48; $slot++) {
            $strategies->push(Strategy::factory()->create([
                'period' => $start->copy()->addMinutes(30 * $slot),
                'strategy1' => $slot === 6,
                'strategy2' => $slot === 7,
                'consumption_manual' => 0.0,
                'import_value_inc_vat' => 20.0,
                'strategy_manual' => false,
            ]));
        }

        $afterCycle = Strategy::factory()->create([
            'period' => $end,
            'strategy_manual' => true,
        ]);
        $bus = app(CommandBus::class);

        foreach (ManualStrategyOption::cases() as $option) {
            $result = $bus->dispatch(new SetManualStrategyCommand($option, $date));

            $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
            $this->assertNotNull($strategies[0]->fresh()->battery_percentage_manual);
            $this->assertNotNull($strategies[0]->fresh()->battery_discharge_cost);
            $this->assertTrue($afterCycle->fresh()->strategy_manual, 'The half-open range excludes the next cycle');

            if ($option === ManualStrategyOption::Strategy1) {
                $this->assertTrue($strategies[6]->fresh()->strategy_manual);
                $this->assertFalse($strategies[7]->fresh()->strategy_manual);
            } elseif ($option === ManualStrategyOption::Strategy2) {
                $this->assertFalse($strategies[6]->fresh()->strategy_manual);
                $this->assertTrue($strategies[7]->fresh()->strategy_manual);
            } elseif ($option === ManualStrategyOption::DischargeBattery) {
                $this->assertSame(0, $strategies->filter(
                    static fn (Strategy $strategy): bool => $strategy->fresh()->strategy_manual,
                )->count());
            } else {
                $this->assertFalse($strategies[0]->fresh()->strategy_manual, '16:00 is a mandatory discharge slot');
                $this->assertFalse($strategies[5]->fresh()->strategy_manual, '18:30 is a mandatory discharge slot');
                $this->assertTrue($strategies[6]->fresh()->strategy_manual, 'Charging starts at 19:00');
                $this->assertTrue($strategies[47]->fresh()->strategy_manual, '15:30 is the final selected slot');
            }
        }
    }

    public function testManualSelectionFailsWhenTheCycleHasNoRows(): void
    {
        $result = app(CommandBus::class)->dispatch(new SetManualStrategyCommand(
            ManualStrategyOption::DischargeBattery,
            '2026-12-13',
        ));

        $this->assertFalse($result->isSuccess());
        $this->assertSame('No strategy rows found for the selected date', $result->getMessage());
    }
}
