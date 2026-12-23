<?php

declare(strict_types=1);

namespace App\Domain\Energy\Actions;

use App\Domain\Energy\Models\AgileExport;
use App\Domain\Energy\Models\AgileImport;
use App\Support\Actions\ActionResult;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

final class RefreshOctopusTariffs
{
    private const int PAGE_LIMIT = 100;

    private const int HALF_HOUR_MINUTES = 30;

    public function execute(): ActionResult
    {
        return $this->refresh();
    }

    public function refresh(bool $import = true, bool $export = true, ?CarbonImmutable $from = null): ActionResult
    {
        if (! $import && ! $export) {
            return ActionResult::failure('At least one Octopus tariff direction must be selected.');
        }

        try {
            $baseUrl = rtrim((string) config('octopus.api_base_url'), '/');
            $account = trim((string) config('octopus.account'));
            $apiKey = trim((string) config('octopus.api_key'));

            if ($baseUrl === '' || $account === '' || $apiKey === '') {
                throw new RuntimeException('Octopus API URL, account, and API key must be configured.');
            }

            $now = CarbonImmutable::now('UTC');
            $currentSlot = $now
                ->setMinute(intdiv($now->minute, self::HALF_HOUR_MINUTES) * self::HALF_HOUR_MINUTES)
                ->setSecond(0)
                ->setMicrosecond(0);
            $periodFrom = $currentSlot->subDay();
            $periodTo = $periodFrom->addDays(3);

            if ($from !== null) {
                $backfillFrom = $this->ceilToHalfHour($from->utc());
                if ($backfillFrom->greaterThanOrEqualTo($periodTo)) {
                    throw new RuntimeException('The Octopus tariff refresh start date must not be in the future.');
                }

                $periodFrom = $backfillFrom->lessThan($periodFrom) ? $backfillFrom : $periodFrom;
            }
            $accountData = $this->fetchAccount($baseUrl, $account, $apiKey);

            $importRates = $import
                ? $this->fetchRatesForDirection($accountData, $baseUrl, 'import', $periodFrom, $periodTo)
                : ['rates' => [], 'missing_slots' => 0];
            $exportRates = $export
                ? $this->fetchRatesForDirection($accountData, $baseUrl, 'export', $periodFrom, $periodTo)
                : ['rates' => [], 'missing_slots' => 0];

            DB::transaction(function () use ($import, $export, $importRates, $exportRates): void {
                if ($import && $importRates['rates'] !== []) {
                    AgileImport::upsert(
                        $importRates['rates'],
                        uniqueBy: ['valid_from'],
                        update: ['value_exc_vat', 'value_inc_vat', 'valid_to'],
                    );
                }

                if ($export && $exportRates['rates'] !== []) {
                    AgileExport::upsert(
                        $exportRates['rates'],
                        uniqueBy: ['valid_from'],
                        update: ['value_exc_vat', 'value_inc_vat', 'valid_to'],
                    );
                }
            });

            $missingSlots = [
                'import' => $importRates['missing_slots'],
                'export' => $exportRates['missing_slots'],
            ];

            Log::info('Octopus tariff rates refreshed', [
                'import_records' => count($importRates['rates']),
                'export_records' => count($exportRates['rates']),
                'import_missing_slots' => $missingSlots['import'],
                'export_missing_slots' => $missingSlots['export'],
            ]);

            return ActionResult::success(
                [
                    'import_records' => count($importRates['rates']),
                    'export_records' => count($exportRates['rates']),
                    'missing_coverage_slots' => $missingSlots,
                ],
                sprintf(
                    'Octopus tariff rates refreshed; missing half-hour slots: import %d, export %d.',
                    $missingSlots['import'],
                    $missingSlots['export'],
                ),
            );
        } catch (Throwable $exception) {
            Log::warning('Octopus tariff refresh failed', ['exception' => $exception::class]);

            return ActionResult::failure($exception->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchAccount(string $baseUrl, string $account, string $apiKey): array
    {
        $response = Http::acceptJson()
            ->withBasicAuth($apiKey, '')
            ->get($baseUrl . '/v1/accounts/' . rawurlencode($account) . '/');
        $response->throw();

        $data = $response->json();
        if (! is_array($data)) {
            throw new RuntimeException('Octopus account response was not a JSON object.');
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $accountData
     * @return array{
     *     rates: list<array{
     *         value_exc_vat: float,
     *         value_inc_vat: float,
     *         valid_from: string,
     *         valid_to: string
     *     }>,
     *     missing_slots: int
     * }
     */
    private function fetchRatesForDirection(
        array $accountData,
        string $baseUrl,
        string $direction,
        CarbonImmutable $periodFrom,
        CarbonImmutable $periodTo,
    ): array {
        $mpanConfigKey = $direction . '_mpan';
        $mpan = trim((string) config('octopus.' . $mpanConfigKey));
        if ($mpan === '') {
            throw new RuntimeException(sprintf('The Octopus %s MPAN must be configured.', $direction));
        }

        $agreements = $this->findAgreements($accountData, $mpan, $direction, $periodFrom, $periodTo);
        $ratesByStart = [];

        foreach ($agreements as $agreement) {
            $agreementFrom = $agreement['valid_from']->greaterThan($periodFrom)
                ? $agreement['valid_from']
                : $periodFrom;
            $agreementTo = $agreement['valid_to'] !== null && $agreement['valid_to']->lessThan($periodTo)
                ? $agreement['valid_to']
                : $periodTo;

            foreach (
                $this->fetchAgreementRates(
                    $baseUrl,
                    $agreement['tariff_code'],
                    $agreementFrom,
                    $agreementTo,
                ) as $rate
            ) {
                $rateFrom = CarbonImmutable::parse($rate['valid_from'], 'UTC')->utc();
                $rateTo = $rate['valid_to'] === null
                    ? $agreementTo
                    : CarbonImmutable::parse($rate['valid_to'], 'UTC')->utc();
                $rateFrom = $rateFrom->lessThan($agreementFrom) ? $agreementFrom : $rateFrom;
                $rateTo = $rateTo->greaterThan($agreementTo) ? $agreementTo : $rateTo;

                for (
                    $slotFrom = $this->ceilToHalfHour($rateFrom);
                    $slotFrom->addMinutes(self::HALF_HOUR_MINUTES)->lessThanOrEqualTo($rateTo);
                    $slotFrom = $slotFrom->addMinutes(self::HALF_HOUR_MINUTES)
                ) {
                    $key = $slotFrom->format('Y-m-d H:i:s');
                    if (isset($ratesByStart[$key]) && ! $rate['preferred']) {
                        continue;
                    }

                    $ratesByStart[$key] = [
                        'value_exc_vat' => $rate['value_exc_vat'],
                        'value_inc_vat' => $rate['value_inc_vat'],
                        'valid_from' => $key,
                        'valid_to' => $slotFrom->addMinutes(self::HALF_HOUR_MINUTES)->format('Y-m-d H:i:s'),
                    ];
                }
            }
        }

        $rateStarts = array_fill_keys(array_keys($ratesByStart), true);
        foreach ($this->storedRateStarts($direction, $periodFrom, $periodTo) as $storedStart => $_) {
            $rateStarts[$storedStart] = true;
        }

        return [
            'rates' => array_values($ratesByStart),
            'missing_slots' => $this->countMissingSlots($agreements, $rateStarts, $periodFrom, $periodTo),
        ];
    }

    /**
     * @param  array<string, mixed>  $accountData
     * @return list<array{tariff_code: string, valid_from: CarbonImmutable, valid_to: CarbonImmutable|null}>
     */
    private function findAgreements(
        array $accountData,
        string $configuredMpan,
        string $direction,
        CarbonImmutable $periodFrom,
        CarbonImmutable $periodTo,
    ): array {
        $agreements = [];
        $foundMpan = false;
        $configuredMpan = preg_replace('/\s+/', '', $configuredMpan) ?? $configuredMpan;

        foreach ($accountData['properties'] ?? [] as $property) {
            if (! is_array($property)) {
                continue;
            }

            foreach ($property['electricity_meter_points'] ?? [] as $meterPoint) {
                if (! is_array($meterPoint) || ! isset($meterPoint['mpan'])) {
                    continue;
                }

                $mpan = preg_replace('/\s+/', '', (string) $meterPoint['mpan']);
                if ($mpan !== $configuredMpan) {
                    continue;
                }

                $foundMpan = true;
                foreach ($meterPoint['agreements'] ?? [] as $agreement) {
                    if (! is_array($agreement) || ! is_string($agreement['tariff_code'] ?? null)) {
                        continue;
                    }

                    if (! is_string($agreement['valid_from'] ?? null)) {
                        continue;
                    }

                    $validFrom = CarbonImmutable::parse($agreement['valid_from'])->utc();
                    $validTo = is_string($agreement['valid_to'] ?? null)
                        ? CarbonImmutable::parse($agreement['valid_to'])->utc()
                        : null;

                    if (
                        $validFrom->greaterThanOrEqualTo($periodTo)
                        || ($validTo !== null && $validTo->lessThanOrEqualTo($periodFrom))
                    ) {
                        continue;
                    }

                    $agreements[] = [
                        'tariff_code' => $agreement['tariff_code'],
                        'valid_from' => $validFrom,
                        'valid_to' => $validTo,
                    ];
                }
            }
        }

        if (! $foundMpan) {
            throw new RuntimeException(sprintf(
                'The configured Octopus %s MPAN was not found on the account.',
                $direction,
            ));
        }

        if ($agreements === []) {
            throw new RuntimeException(sprintf(
                'No Octopus %s tariff agreement covers the refresh period.',
                $direction,
            ));
        }

        usort(
            $agreements,
            static fn (array $first, array $second): int => $first['valid_from']->getTimestamp()
                <=> $second['valid_from']->getTimestamp(),
        );

        return $agreements;
    }

    private function ceilToHalfHour(CarbonImmutable $time): CarbonImmutable
    {
        $slotSeconds = self::HALF_HOUR_MINUTES * 60;
        $remainder = $time->getTimestamp() % $slotSeconds;
        $time = $time->setMicrosecond(0);

        return $remainder === 0 ? $time : $time->addSeconds($slotSeconds - $remainder);
    }

    /**
     * @return list<array{
     *     value_exc_vat: float,
     *     value_inc_vat: float,
     *     valid_from: string,
     *     valid_to: string|null,
     *     preferred: bool
     * }>
     */
    private function fetchAgreementRates(
        string $baseUrl,
        string $tariffCode,
        CarbonImmutable $periodFrom,
        CarbonImmutable $periodTo,
    ): array {
        $productCode = $this->productCodeFromTariffCode($tariffCode);
        $url = sprintf(
            '%s/v1/products/%s/electricity-tariffs/%s/standard-unit-rates/',
            $baseUrl,
            rawurlencode($productCode),
            rawurlencode($tariffCode),
        );
        $query = [
            'page_size' => 1500,
            'period_from' => $periodFrom->format('Y-m-d\TH:i:s\Z'),
            'period_to' => $periodTo->format('Y-m-d\TH:i:s\Z'),
        ];
        $rates = [];
        $visited = [];

        for ($page = 0; $url !== null && $page < self::PAGE_LIMIT; $page++) {
            if (isset($visited[$url])) {
                throw new RuntimeException('Octopus tariff pagination returned a repeated page.');
            }

            $visited[$url] = true;
            $response = $page === 0
                ? Http::acceptJson()->get($url, $query)
                : Http::acceptJson()->get($url);
            $response->throw();
            $payload = $response->json();

            if (! is_array($payload) || ! is_array($payload['results'] ?? null)) {
                throw new RuntimeException('Octopus tariff response did not contain a results list.');
            }

            foreach ($payload['results'] as $item) {
                if (
                    ! is_array($item)
                    || ! is_numeric($item['value_exc_vat'] ?? null)
                    || ! is_numeric($item['value_inc_vat'] ?? null)
                    || ! is_string($item['valid_from'] ?? null)
                    || ! (is_string($item['valid_to'] ?? null) || ($item['valid_to'] ?? null) === null)
                ) {
                    throw new RuntimeException('Octopus tariff response contains an invalid rate row.');
                }

                $rates[] = [
                    'value_exc_vat' => (float) $item['value_exc_vat'],
                    'value_inc_vat' => (float) $item['value_inc_vat'],
                    'valid_from' => CarbonImmutable::parse($item['valid_from'])->utc()->format('Y-m-d H:i:s'),
                    'valid_to' => isset($item['valid_to'])
                        ? CarbonImmutable::parse($item['valid_to'])->utc()->format('Y-m-d H:i:s')
                        : null,
                    'preferred' => ($item['payment_method'] ?? null) !== 'NON_DIRECT_DEBIT',
                ];
            }

            $next = $payload['next'] ?? null;
            if ($next === null) {
                $url = null;

                continue;
            }

            if (! is_string($next) || trim($next) === '') {
                throw new RuntimeException('Octopus tariff pagination returned an invalid next-page URL.');
            }

            $url = $this->resolveNextPageUrl($baseUrl, $url, $next);
        }

        if ($url !== null) {
            throw new RuntimeException('Octopus tariff pagination exceeded the maximum page count.');
        }

        return $rates;
    }

    private function productCodeFromTariffCode(string $tariffCode): string
    {
        if (preg_match('/^E-[0-9]+R-(.+)-[A-Z]$/', $tariffCode, $matches) !== 1) {
            throw new RuntimeException('The Octopus agreement tariff code has an unsupported format.');
        }

        return $matches[1];
    }

    private function resolveNextPageUrl(string $baseUrl, string $currentUrl, string $next): string
    {
        if (str_starts_with($next, $baseUrl . '/')) {
            return $next;
        }

        if (str_starts_with($next, '/')) {
            return $baseUrl . $next;
        }

        if (str_starts_with($next, '?')) {
            return strtok($currentUrl, '?') . $next;
        }

        throw new RuntimeException('Octopus tariff pagination returned a URL outside the configured API host.');
    }

    /**
     * @return array<string, true>
     */
    private function storedRateStarts(
        string $direction,
        CarbonImmutable $periodFrom,
        CarbonImmutable $periodTo,
    ): array {
        $model = $direction === 'import' ? AgileImport::class : AgileExport::class;

        return array_fill_keys(
            $model::query()
                ->where('valid_from', '>=', $periodFrom->format('Y-m-d H:i:s'))
                ->where('valid_from', '<', $periodTo->format('Y-m-d H:i:s'))
                ->whereNotNull('valid_to')
                ->whereNotNull('value_exc_vat')
                ->whereNotNull('value_inc_vat')
                ->get(['valid_from', 'valid_to'])
                ->filter(
                    static fn ($rate): bool => $rate->valid_from !== null
                        && $rate->valid_to !== null
                        && $rate->valid_to->getTimestamp() - $rate->valid_from->getTimestamp()
                            === self::HALF_HOUR_MINUTES * 60
                )
                ->map(static fn ($rate): string => $rate->valid_from->utc()->format('Y-m-d H:i:s'))
                ->all(),
            true,
        );
    }

    /**
     * @param  list<array{
     *     tariff_code: string,
     *     valid_from: CarbonImmutable,
     *     valid_to: CarbonImmutable|null
     * }>  $agreements
     * @param  array<string, true>  $rateStarts
     */
    private function countMissingSlots(
        array $agreements,
        array $rateStarts,
        CarbonImmutable $periodFrom,
        CarbonImmutable $periodTo,
    ): int {
        $missing = 0;

        for (
            $slotFrom = $periodFrom;
            $slotFrom->lessThan($periodTo);
            $slotFrom = $slotFrom->addMinutes(self::HALF_HOUR_MINUTES)
        ) {
            $slotTo = $slotFrom->addMinutes(self::HALF_HOUR_MINUTES);
            $coveredByAgreement = false;

            foreach ($agreements as $agreement) {
                if (
                    $agreement['valid_from']->lessThanOrEqualTo($slotFrom)
                    && ($agreement['valid_to'] === null || $agreement['valid_to']->greaterThanOrEqualTo($slotTo))
                ) {
                    $coveredByAgreement = true;
                    break;
                }
            }

            if ($coveredByAgreement && ! isset($rateStarts[$slotFrom->format('Y-m-d H:i:s')])) {
                $missing++;
            }
        }

        return $missing;
    }
}
