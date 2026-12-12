<?php

declare(strict_types=1);

namespace App\Domain\Energy\Actions;

use App\Domain\Energy\Models\OctopusImport as OctopusImportModel;
use App\Support\Actions\ActionResult;
use App\Support\Actions\Contracts\ActionInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OctopusImport implements ActionInterface
{
    /**
     * @deprecated Use execute() returning ActionResult instead.
     */
    public function run()
    {
        $this->execute();
    }

    /**
     * @throws \Throwable
     */
    public function execute(): ActionResult
    {
        try {
            Log::info('Start running Octopus import action');

            $result = OctopusImportModel::query()
                ->latest('interval_start')
                ->first('interval_start');

            $lastImportStart = $result ? $result->interval_start : now()->subDays(2);

            throw_if(
                $lastImportStart >= now()->subDay(),
                sprintf(
                    'Last updated in the day, try again in %s',
                    $lastImportStart->addDay()->diffForHumans()
                )
            );

            // fetch the latest import data
            $data = $this->getImportData();

            // save it to the database
            OctopusImportModel::upsert(
                $data,
                uniqueBy: ['interval_start'],
                update: ['consumption']
            );

            return ActionResult::success(['records' => count($data)], 'Octopus import updated');
        } catch (\Throwable $e) {
            Log::warning('OctopusImport failed', ['exception' => $e->getMessage()]);

            return ActionResult::failure($e->getMessage());
        }
    }

    /**
     * @throws \Throwable
     */
    private function getImportData()
    {
        $api = Config::get('octopus.api_key');
        $importMpan = Config::get('octopus.import_mpan');
        $importSerialNumber = Config::get('octopus.import_serial_number');
        $baseUrl = rtrim((string) Config::get('octopus.api_base_url'), '/');

        $url = sprintf(
            // https://developer.octopus.energy/rest/guides/endpoints
            // ?page_size=200&period_from=2023-03-29T00:00Z&period_to=2023-03-29T01:29Z&order_by=period
            '%s/v1/electricity-meter-points/%s/meters/%s/consumption?page_size=200',
            $baseUrl,
            rawurlencode((string) $importMpan),
            rawurlencode((string) $importSerialNumber),
        );

        try {
            $response = Http::withBasicAuth($api, '')->get($url);
        } catch (ConnectionException $e) {
            Log::error('There was a connection error trying to get Octopus import data:' . $e->getMessage());
            throw new \RuntimeException('There was a connection error trying to get Octopus import data:'
                . $e->getMessage());
        }

        $data = $response->json();
        Log::info('Octopus import action', ['successful' => $response->successful()]);

        throw_if($response->failed(), 'Unsuccessful Octopus import, check the log file for more details.');

        return collect($data['results'])
            ->map(function ($item) {
                return [
                    // "consumption":0.001,"interval_start":"2024-06-15T00:00:00+01:00","interval_end":"2024-06-15T00:30:00+01:00"
                    'consumption' => $item['consumption'],
                    'interval_start' => Carbon::parse($item['interval_start'])->timezone('UTC')->toDateTimeString(),
                    'interval_end' => Carbon::parse($item['interval_end'])->timezone('UTC')->toDateTimeString(),
                ];
            })->toArray();
    }
}
