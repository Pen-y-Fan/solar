<?php

namespace App\Application\Commands\Energy;

use App\Application\Commands\Contracts\Command;
use App\Application\Commands\Contracts\CommandHandler;
use App\Domain\Energy\Actions\RefreshOctopusTariffs as RefreshOctopusTariffsAction;
use App\Support\Actions\ActionResult;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

final readonly class RefreshOctopusTariffsCommandHandler implements CommandHandler
{
    public function __construct(private RefreshOctopusTariffsAction $action)
    {
    }

    public function handle(Command $command): ActionResult
    {
        assert($command instanceof RefreshOctopusTariffsCommand);
        $startedAt = microtime(true);
        Log::info('RefreshOctopusTariffsCommand started');

        try {
            $from = null;
            if ($command->from !== null) {
                $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $command->from, 'Europe/London');
                if ($parsed === null || $parsed->format('Y-m-d') !== $command->from) {
                    throw new RuntimeException('The tariff refresh start date must use the Y-m-d format.');
                }

                $from = $parsed->utc();
            }

            $result = $this->action->refresh(from: $from);
            if (! $result->isSuccess()) {
                throw new RuntimeException($result->getMessage() ?? 'Octopus tariff refresh failed.');
            }

            Log::info('RefreshOctopusTariffsCommand finished', [
                'success' => true,
                'ms' => (int) ((microtime(true) - $startedAt) * 1000),
            ]);

            return $result;
        } catch (Throwable $exception) {
            Log::warning('RefreshOctopusTariffsCommand failed', [
                'exception' => $exception::class,
                'ms' => (int) ((microtime(true) - $startedAt) * 1000),
            ]);

            return ActionResult::failure($exception->getMessage());
        }
    }
}
