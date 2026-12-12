<?php

declare(strict_types=1);

namespace App\Domain\Energy\Actions;

use App\Support\Actions\ActionResult;
use App\Support\Actions\Contracts\ActionInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class Account implements ActionInterface
{
    /**
     * @deprecated Use execute() returning ActionResult instead.
     */
    public function run(): void
    {
        $this->execute();
    }

    public function execute(): ActionResult
    {
        try {
            Log::info('Start running Octopus account action');
            $this->getAccountData();

            return ActionResult::success(null, 'Octopus account fetched');
        } catch (\Throwable $e) {
            Log::warning('Account action failed', ['exception' => $e::class]);

            return ActionResult::failure($e->getMessage());
        }
    }

    /**
     * @throws \Throwable
     */
    private function getAccountData(): void
    {
        $api = Config::get('octopus.api_key');
        $account = Config::get('octopus.account');
        $baseUrl = rtrim((string) Config::get('octopus.api_base_url'), '/');
        $url = sprintf('%s/v1/accounts/%s/', $baseUrl, rawurlencode((string) $account));

        try {
            $response = Http::acceptJson()->withBasicAuth((string) $api, '')->get($url);
        } catch (ConnectionException $e) {
            Log::error('There was a connection error trying to get Octopus account data.');
            throw new \RuntimeException(
                'There was a connection error trying to get Octopus account data.',
                previous: $e
            );
        }

        Log::info(
            'Octopus account action',
            [
                'successful' => $response->successful(),
            ]
        );

        throw_if($response->failed(), 'Unsuccessful Octopus account, check the log file for more details.');
    }
}
