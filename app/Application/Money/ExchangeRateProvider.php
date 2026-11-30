<?php

namespace App\Application\Money;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Reads a live FX feed and normalises it to one base currency.
 *
 * The endpoint and JSON paths live in config/exchange_rates.php, so the console
 * is not tied to a single provider. The default (open.er-api.com) needs no key.
 */
final class ExchangeRateProvider
{
    /**
     * @return array{base:string, source:string, published_at:?CarbonImmutable, rates:array<string, float>}
     *
     * @throws ExchangeRateFetchException
     */
    public function fetch(?string $base = null): array
    {
        $base = strtoupper($base ?: (string) config('exchange_rates.base_currency', 'USD'));
        $endpoint = trim((string) config('exchange_rates.endpoint', ''));

        if ($endpoint === '') {
            throw new ExchangeRateFetchException('No live exchange-rate endpoint is configured, so rates can only be edited manually.');
        }

        $url = str_replace(['{base}', '{BASE}'], $base, $endpoint);

        try {
            $response = Http::acceptJson()
                ->timeout(max(1, (int) config('exchange_rates.timeout', 10)))
                ->get($url);
        } catch (ConnectionException $exception) {
            throw new ExchangeRateFetchException('The live exchange-rate source could not be reached. '.$exception->getMessage());
        }

        if (! $response->successful()) {
            throw new ExchangeRateFetchException('The live exchange-rate source answered with HTTP '.$response->status().'. You can still edit rates manually.');
        }

        $payload = $response->json();
        if (! is_array($payload)) {
            throw new ExchangeRateFetchException('The live exchange-rate source did not return JSON.');
        }

        $declaredResult = $payload['result'] ?? null;
        if (is_string($declaredResult) && strtolower($declaredResult) !== 'success') {
            throw new ExchangeRateFetchException('The live exchange-rate source reported an error: '.$declaredResult.'.');
        }

        $rates = data_get($payload, (string) config('exchange_rates.rates_path', 'rates'));
        if (! is_array($rates) || $rates === []) {
            throw new ExchangeRateFetchException('The live exchange-rate source returned no rates.');
        }

        $returnedBase = strtoupper((string) (data_get($payload, (string) config('exchange_rates.base_path', 'base_code')) ?: $base));
        // Factor that turns "units of quote per 1 returnedBase" into
        // "units of quote per 1 requested base": divide by the number of
        // requested-base units in one returnedBase (the feed's own rate for $base).
        $baseFactor = $returnedBase === $base ? 1.0 : (float) ($rates[$base] ?? 0);
        if ($baseFactor <= 0) {
            throw new ExchangeRateFetchException('The live exchange-rate source returned rates in an unsupported base currency.');
        }

        $normalised = [];
        foreach ($rates as $quote => $rate) {
            $code = strtoupper((string) $quote);
            $value = (float) $rate;
            if (! preg_match('/^[A-Z]{3}$/', $code) || $value <= 0) {
                continue;
            }

            // Convert to "units of quote per 1 base", whatever base the feed used.
            $normalised[$code] = $value / $baseFactor;
        }

        if ($normalised === []) {
            throw new ExchangeRateFetchException('The live exchange-rate source returned no usable rates.');
        }

        $publishedAt = null;
        $publishedUnix = data_get($payload, (string) config('exchange_rates.published_at_path', 'time_last_update_unix'));
        if (is_numeric($publishedUnix) && (int) $publishedUnix > 0) {
            $publishedAt = CarbonImmutable::createFromTimestampUTC((int) $publishedUnix);
        }

        return [
            'base' => $base,
            'source' => (string) config('exchange_rates.provider', 'live'),
            'published_at' => $publishedAt,
            'rates' => $normalised,
        ];
    }
}
