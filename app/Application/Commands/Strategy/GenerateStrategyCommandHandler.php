<?php

declare(strict_types=1);

namespace App\Application\Commands\Strategy;

use App\Application\Commands\Contracts\Command;
use App\Application\Commands\Contracts\CommandHandler;
use App\Domain\Energy\Actions\RefreshOctopusTariffs;
use App\Domain\Strategy\Actions\GenerateStrategyAction;
use App\Support\Actions\ActionResult;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use App\Domain\Strategy\Events\StrategyGenerated;

final readonly class GenerateStrategyCommandHandler implements CommandHandler
{
    public function __construct(
        private GenerateStrategyAction $action,
        private RefreshOctopusTariffs $tariffs,
    ) {
    }

    public function handle(Command $command): ActionResult
    {
        assert($command instanceof GenerateStrategyCommand);

        $validator = Validator::make(['period' => $command->period], [
            'period' => ['required', 'string'],
        ]);

        if ($validator->fails()) {
            return ActionResult::failure('Invalid period', 'validation_failed');
        }

        $start = microtime(true);
        Log::info('GenerateStrategyCommand started', ['period' => $command->period]);

        try {
            $this->action->filter = $command->period;
            $result = $this->action->execute();
            if (!$result->isSuccess() && $result->getCode() === GenerateStrategyAction::MISSING_RATES) {
                $result = $this->refreshTariffsAndRetry($result);
            }
            if (!$result->isSuccess()) {
                Log::warning('GenerateStrategyCommand failed', [
                    'period'  => $command->period,
                    'message' => $result->getMessage() ?? 'Strategy generation failed',
                    'ms'        => (int)((microtime(true) - $start) * 1000),
                ]);
                throw new \RuntimeException($result->getMessage() ?? 'Strategy generation failed');
            }

            // Emit domain event for observability/integration
            Event::dispatch(new StrategyGenerated($command->period));

            Log::info('GenerateStrategyCommand finished', [
                'period'  => $command->period,
                'success' => true,
                'ms'      => (int)((microtime(true) - $start) * 1000),
            ]);

            return $result;
        } catch (\Throwable $e) {
            Log::warning('GenerateStrategyCommand failed', [
                'period'    => $command->period,
                'exception' => $e->getMessage(),
                'ms'        => (int)((microtime(true) - $start) * 1000),
            ]);
            return ActionResult::failure($e->getMessage());
        }
    }

    /**
     * The cycle has slots without a stored rate: fetch the account tariff once and generate again.
     */
    private function refreshTariffsAndRetry(ActionResult $missingRates): ActionResult
    {
        Log::info('GenerateStrategyCommand refreshing Octopus tariff rates for slots without a stored rate');

        $refresh = $this->tariffs->execute();
        if (!$refresh->isSuccess()) {
            return ActionResult::failure(
                sprintf(
                    '%s The tariff refresh failed: %s',
                    $missingRates->getMessage(),
                    Str::limit($refresh->getMessage() ?? 'unknown error')
                ),
                GenerateStrategyAction::MISSING_RATES
            );
        }

        $result = $this->action->execute();
        if (!$result->isSuccess() && $result->getCode() === GenerateStrategyAction::MISSING_RATES) {
            return ActionResult::failure(
                $result->getMessage()
                . ' The tariff was refreshed, but Octopus returned no rates for these slots; try again later.',
                GenerateStrategyAction::MISSING_RATES
            );
        }

        return $result;
    }
}
