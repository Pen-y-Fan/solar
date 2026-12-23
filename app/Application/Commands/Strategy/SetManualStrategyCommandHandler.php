<?php

declare(strict_types=1);

namespace App\Application\Commands\Strategy;

use App\Application\Commands\Bus\CommandBus;
use App\Application\Commands\Contracts\Command;
use App\Application\Commands\Contracts\CommandHandler;
use App\Domain\Strategy\Actions\ApplyManualStrategyOptionAction;
use App\Domain\Strategy\Enums\ManualStrategyOption;
use App\Support\Actions\ActionResult;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final readonly class SetManualStrategyCommandHandler implements CommandHandler
{
    public function __construct(
        private ApplyManualStrategyOptionAction $action,
        private CommandBus $commandBus,
    ) {
    }

    public function handle(Command $command): ActionResult
    {
        assert($command instanceof SetManualStrategyCommand);

        try {
            return DB::transaction(function () use ($command): ActionResult {
                $updatedCount = $this->action->execute($command->option, $command->date);
                if ($updatedCount === 0) {
                    return ActionResult::failure('No strategy rows found for the selected date');
                }

                $result = $this->commandBus->dispatch(new CalculateBatteryCommand(date: $command->date));
                if (! $result->isSuccess()) {
                    throw new RuntimeException($result->getMessage() ?? 'Battery recalculation failed');
                }

                $message = sprintf(
                    '%s. %s',
                    $this->optionLabel($command->option),
                    $result->getMessage() ?? 'Battery recalculated',
                );

                return ActionResult::success(null, $message);
            });
        } catch (Throwable $exception) {
            return ActionResult::failure('Could not update strategy: ' . $exception->getMessage());
        }
    }

    private function optionLabel(ManualStrategyOption $option): string
    {
        return match ($option) {
            ManualStrategyOption::Strategy1 => 'Strategy 1 selected',
            ManualStrategyOption::Strategy2 => 'Strategy 2 selected',
            ManualStrategyOption::DischargeBattery => 'Battery discharge selected',
            ManualStrategyOption::ChargeBattery => 'Battery charging selected',
        };
    }
}
