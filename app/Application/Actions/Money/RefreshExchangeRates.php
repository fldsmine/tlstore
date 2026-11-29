<?php

namespace App\Application\Actions\Money;

use App\Application\Money\ExchangeRateFetchException;
use App\Application\Money\ExchangeRateProvider;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\ExchangeRateSnapshot;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Writes one dated snapshot per supported currency from the live feed.
 *
 * Because CurrencyConverter reads the newest row per pair, the rows written
 * here override any older manual rate — which is exactly what "Reload live
 * rates" should do. If the feed is down the exception is re-thrown unchanged so
 * the console can show the provider's message and keep manual editing open.
 */
final class RefreshExchangeRates
{
    public function __construct(private readonly ExchangeRateProvider $provider)
    {
    }

    /**
     * @return array{base:string, source:string, updated:int, skipped:int, fetched_at:string, published_at:?string}
     *
     * @throws ExchangeRateFetchException
     */
    public function handle(?Admin $admin = null, ?string $base = null): array
    {
        $feed = $this->provider->fetch($base);
        $base = $feed['base'];
        $source = (string) config('exchange_rates.provider', 'live');
        $allowed = $this->supportedCurrencies($base);
        $now = now();

        $updated = 0;
        $skipped = 0;

        DB::transaction(function () use ($feed, $base, $source, $allowed, $now, $admin, &$updated, &$skipped): void {
            foreach ($feed['rates'] as $quote => $rate) {
                if ($quote === $base) {
                    continue;
                }
                if (! in_array($quote, $allowed, true)) {
                    $skipped++;
                    continue;
                }

                ExchangeRateSnapshot::query()->updateOrCreate(
                    ['base_currency' => $base, 'quote_currency' => $quote, 'fetched_at' => $now],
                    [
                        'rate' => $rate,
                        'source' => $source,
                        'is_fallback' => false,
                        'source_published_at' => $feed['published_at'],
                        'note' => null,
                        'updated_by_admin_id' => $admin?->id,
                    ],
                );
                $updated++;
            }
        });

        if ($updated === 0) {
            throw ValidationException::withMessages([
                'rates' => 'The live source answered but returned none of the currencies this store tracks. Manual editing is still available.',
            ]);
        }

        AuditLog::query()->create([
            'actor_admin_id' => $admin?->id,
            'action' => 'exchange_rate.live_refresh',
            'entity_type' => 'exchange_rate_snapshot',
            'entity_id' => $base,
            'after_values' => [
                'base' => $base,
                'source' => $feed['source'],
                'updated' => $updated,
                'skipped' => $skipped,
                'fetched_at' => $now->toIso8601String(),
                'published_at' => $feed['published_at']?->toIso8601String(),
            ],
            'created_at' => $now,
        ]);

        return [
            'base' => $base,
            'source' => (string) config('exchange_rates.provider', $feed['source']),
            'updated' => $updated,
            'skipped' => $skipped,
            'fetched_at' => $now->toDateTimeString(),
            'published_at' => $feed['published_at']?->toDateTimeString(),
        ];
    }

    /**
     * Currencies the console writes: the configured list, every currency we
     * already hold a snapshot for, and the default currency of each available
     * country.
     *
     * @return array<int, string>
     */
    private function supportedCurrencies(string $base): array
    {
        $codes = array_map('strtoupper', (array) config('exchange_rates.currencies', []));
        $codes[] = $base;

        $existing = ExchangeRateSnapshot::query()->distinct()->pluck('quote_currency')->all();
        $countries = DB::table('countries')
            ->where('is_available', true)
            ->whereNotNull('default_currency')
            ->distinct()
            ->pluck('default_currency')
            ->all();

        $codes = array_merge($codes, $existing, $countries);

        return array_values(array_unique(array_filter(array_map(
            static fn ($code): string => strtoupper((string) $code),
            $codes,
        ), static fn (string $code): bool => (bool) preg_match('/^[A-Z]{3}$/', $code))));
    }
}
