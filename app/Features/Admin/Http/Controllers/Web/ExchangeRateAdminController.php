<?php

namespace App\Features\Admin\Http\Controllers\Web;

use App\Application\Actions\Money\RecordManualExchangeRate;
use App\Application\Actions\Money\RefreshExchangeRates;
use App\Application\Money\ExchangeRateFetchException;
use App\Features\Admin\Support\AdminPermissions;
use App\Models\Admin;
use App\Models\ExchangeRateSnapshot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Exchange-rate console, replacing `/admin/modules/exchange-rates`.
 *
 * Two write paths, both of them dated snapshots:
 *   - "Reload live rates" pulls the configured feed and writes one row per
 *     tracked currency;
 *   - "Manual rate" writes an operator row for a single pair, for when the feed
 *     is stale, down or simply wrong.
 *
 * CurrencyConverter reads the newest row per pair, so whichever was written
 * last wins and the audit trail keeps every change.
 */
final class ExchangeRateAdminController
{
    private const AREA = 'exchange-rates';

    public const SOURCES = [
        'live' => 'Live feed',
        'manual_admin' => 'Manual override',
        'fallback' => 'Fallback seed',
    ];

    public const SORTS = ['currency', 'rate', 'updated'];

    public function index(): View
    {
        $this->authorizeAccess();

        return view('admin.exchange-rates.index', [
            'title' => 'Exchange rates',
            'config' => [
                'base' => $this->defaultBase(),
                'bases' => $this->baseOptions(),
                'provider' => (string) config('exchange_rates.provider', 'live feed'),
                'stale_after_hours' => (int) config('exchange_rates.stale_after_hours', 24),
                'endpoint_configured' => trim((string) config('exchange_rates.endpoint', '')) !== '',
                'endpoints' => [
                    'data' => route('admin.exchange-rates.data'),
                    'show' => route('admin.exchange-rates.show', ['base' => '__base__', 'quote' => '__quote__']),
                    'manual' => route('admin.exchange-rates.manual'),
                    'refresh' => route('admin.exchange-rates.refresh'),
                ],
                'sources' => self::SOURCES,
                'sorts' => ['currency' => 'Currency A–Z', 'rate' => 'Highest rate', 'updated' => 'Recently updated'],
            ],
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $this->authorizeAccess();

        $filters = $this->filters($request);
        $snapshots = $this->latestFor($filters['base']);

        if ($filters['source'] !== 'all') {
            $wanted = $filters['source'] === 'manual' ? 'manual_admin' : $filters['source'];
            $snapshots = $snapshots->filter(fn (ExchangeRateSnapshot $snapshot): bool => $this->sourceKey($snapshot) === $wanted);
        }
        if ($filters['q'] !== '') {
            $term = Str::lower($filters['q']);
            $snapshots = $snapshots->filter(function (ExchangeRateSnapshot $snapshot) use ($term): bool {
                return str_contains(Str::lower($snapshot->quote_currency), $term)
                    || str_contains(Str::lower((string) $snapshot->note), $term)
                    || str_contains(Str::lower((string) ($snapshot->updatedByAdmin?->full_name)), $term)
                    || str_contains(Str::lower((string) $snapshot->source), $term);
            });
        }

        $snapshots = match ($filters['sort']) {
            'rate' => $snapshots->sortByDesc(fn (ExchangeRateSnapshot $snapshot): float => (float) $snapshot->rate),
            'updated' => $snapshots->sortByDesc(fn (ExchangeRateSnapshot $snapshot): int => (int) $snapshot->id),
            default => $snapshots->sortBy(fn (ExchangeRateSnapshot $snapshot): string => $snapshot->quote_currency),
        };

        return response()->json($this->payload($filters['base'], $snapshots->values(), $filters));
    }

    public function show(string $base, string $quote): JsonResponse
    {
        $this->authorizeAccess();

        $base = strtoupper($base);
        $quote = strtoupper($quote);

        return response()->json(['pair' => $this->pairPayload($base, $quote)]);
    }

    public function manual(Request $request, RecordManualExchangeRate $record): JsonResponse
    {
        $this->authorizeAccess();

        $data = $request->validate([
            'base' => ['required', 'string', 'size:3', 'alpha'],
            'quote' => ['required', 'string', 'size:3', 'alpha', 'different:base'],
            'rate' => ['required', 'numeric', 'gt:0', 'max:1000000000'],
            'note' => ['nullable', 'string', 'max:191'],
        ]);

        $base = strtoupper($data['base']);
        $quote = strtoupper($data['quote']);

        if (! in_array($quote, $this->trackedCurrencies($base), true)) {
            throw ValidationException::withMessages([
                'quote' => 'That currency is not tracked yet. Pick one of the currencies already in the rate board.',
            ]);
        }

        $snapshot = $record->handle($this->admin(), $base, $quote, (float) $data['rate'], $data['note'] ?? null);

        return response()->json([
            'message' => 'Manual rate saved: 1 '.$base.' = '.$this->formatRate((float) $snapshot->rate).' '.$quote.'. The store uses it from now until the next live reload.',
            'pair' => $this->pairPayload($base, $quote),
            'data' => $this->payload($base, $this->latestFor($base), $this->filters($request)),
        ]);
    }

    public function refresh(Request $request, RefreshExchangeRates $refresh): JsonResponse
    {
        $this->authorizeAccess();

        $data = $request->validate([
            'base' => ['sometimes', 'nullable', 'string', 'size:3', 'alpha'],
        ]);
        $base = strtoupper((string) ($data['base'] ?? $this->defaultBase()));

        try {
            $summary = $refresh->handle($this->admin(), $base);
        } catch (ExchangeRateFetchException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'manual_available' => true,
            ], 502);
        } catch (ValidationException $exception) {
            return response()->json([
                'message' => collect($exception->errors())->flatten()->first() ?? 'No rates were refreshed.',
                'errors' => $exception->errors(),
                'manual_available' => true,
            ], 422);
        }

        return response()->json([
            'message' => $summary['updated'].' live rate'.($summary['updated'] === 1 ? '' : 's').' refreshed from '.$summary['source'].'.',
            'summary' => $summary,
            'data' => $this->payload($base, $this->latestFor($base), $this->filters($request)),
        ]);
    }

    // -----------------------------------------------------------------------
    // Payloads
    // -----------------------------------------------------------------------

    /**
     * @param  Collection<int, ExchangeRateSnapshot>  $snapshots
     * @return array<string, mixed>
     */
    private function payload(string $base, Collection $snapshots, array $filters): array
    {
        $staleHours = max(1, (int) config('exchange_rates.stale_after_hours', 24));
        $rows = $snapshots->map(fn (ExchangeRateSnapshot $snapshot): array => $this->row($snapshot, $base, $staleHours))->values();
        $live = $rows->where('is_live', true);

        $lastLive = ExchangeRateSnapshot::query()
            ->where('base_currency', $base)
            ->whereNotIn('source', [(string) config('exchange_rates.manual_source', 'manual_admin')])
            ->orderByDesc('fetched_at')
            ->orderByDesc('id')
            ->first();

        $lastLiveAgeHours = $lastLive?->fetched_at ? round($lastLive->fetched_at->diffInMinutes(now()) / 60, 1) : null;

        return [
            'base' => $base,
            'bases' => $this->baseOptions(),
            'rows' => $rows->all(),
            'meta' => [
                'total' => $rows->count(),
                'paginated' => false,
                'from' => $rows->isEmpty() ? null : 1,
                'to' => $rows->isEmpty() ? null : $rows->count(),
            ],
            'stats' => [
                [
                    'key' => 'pairs',
                    'label' => 'Pairs tracked',
                    'value' => number_format($rows->count()),
                    'hint' => 'Quoted against '.$base,
                    'icon' => '⇄',
                ],
                [
                    'key' => 'live',
                    'label' => 'Fresh rates',
                    'value' => number_format($live->where('stale', false)->count()),
                    'hint' => 'Updated in the last '.$staleHours.'h',
                    'icon' => '✓',
                ],
                [
                    'key' => 'manual',
                    'label' => 'Manual overrides',
                    'value' => number_format($rows->where('is_manual', true)->count()),
                    'hint' => 'Override the feed until the next reload',
                    'icon' => '✎',
                ],
                [
                    'key' => 'stale',
                    'label' => 'Stale pairs',
                    'value' => number_format($rows->where('stale', true)->count()),
                    'hint' => 'Older than '.$staleHours.'h or fallback',
                    'icon' => '⚠',
                ],
            ],
            'status_counts' => [
                'all' => $rows->count(),
                'live' => $rows->where('source', '!=', (string) config('exchange_rates.manual_source', 'manual_admin'))->count(),
                'manual' => $rows->where('is_manual', true)->count(),
                'fallback' => $rows->where('is_fallback', true)->count(),
            ],
            'freshness' => [
                'provider' => (string) config('exchange_rates.provider', 'live feed'),
                'endpoint_configured' => trim((string) config('exchange_rates.endpoint', '')) !== '',
                'last_live_at' => $lastLive?->fetched_at?->format('d M Y H:i'),
                'last_live_age' => $lastLive?->fetched_at?->diffForHumans(null, true),
                'last_live_age_hours' => $lastLiveAgeHours,
                'is_stale' => $lastLiveAgeHours === null || $lastLiveAgeHours > $staleHours,
                'stale_after_hours' => $staleHours,
                'last_live_source' => $lastLive?->source,
            ],
            'filters' => $filters,
            'currencies' => $this->trackedCurrencies($base),
            'sources' => self::SOURCES,
            'sorts' => ['currency' => 'Currency A–Z', 'rate' => 'Highest rate', 'updated' => 'Recently updated'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function row(ExchangeRateSnapshot $snapshot, string $base, int $staleHours): array
    {
        $rate = (float) $snapshot->rate;
        $isManual = $this->sourceKey($snapshot) === 'manual_admin';
        $stale = $this->isStale($snapshot, $staleHours);

        return [
            'base' => $snapshot->base_currency,
            'quote' => $snapshot->quote_currency,
            'rate' => $this->formatRate($rate),
            'rate_raw' => $rate,
            'inverse' => $rate > 0 ? $this->formatRate(1 / $rate) : '—',
            'source' => $this->sourceKey($snapshot),
            'source_label' => $this->sourceLabel($snapshot),
            'tone' => $isManual ? 'gold' : ($stale ? 'red' : ($snapshot->is_fallback ? 'muted' : 'green')),
            'is_manual' => $isManual,
            'is_fallback' => (bool) $snapshot->is_fallback,
            'is_live' => ! $isManual,
            'stale' => $stale,
            'fetched_at' => $snapshot->fetched_at?->format('d M Y H:i'),
            'age' => $snapshot->fetched_at?->diffForHumans(null, true) ?? '—',
            'note' => (string) ($snapshot->note ?? ''),
            'updated_by' => $snapshot->updatedByAdmin?->full_name,
            'published_at' => $snapshot->source_published_at?->format('d M Y H:i'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function pairPayload(string $base, string $quote): array
    {
        $history = ExchangeRateSnapshot::query()
            ->with('updatedByAdmin:id,full_name')
            ->where('base_currency', $base)
            ->where('quote_currency', $quote)
            ->orderByDesc('fetched_at')
            ->orderByDesc('id')
            ->limit(30)
            ->get();

        $current = $history->first();
        $previous = $history->skip(1)->first();
        $liveReference = $history->first(fn (ExchangeRateSnapshot $snapshot): bool => $this->sourceKey($snapshot) !== 'manual_admin');

        $staleHours = max(1, (int) config('exchange_rates.stale_after_hours', 24));
        $delta = null;
        if ($current && $previous && (float) $previous->rate > 0) {
            $delta = round((((float) $current->rate - (float) $previous->rate) / (float) $previous->rate) * 100, 4);
        }

        return [
            'base' => $base,
            'quote' => $quote,
            'current' => $current ? $this->row($current, $base, $staleHours) : null,
            'previous' => $previous ? $this->row($previous, $base, $staleHours) : null,
            'delta_percent' => $delta,
            'live_reference' => $liveReference ? $this->row($liveReference, $base, $staleHours) : null,
            'manual' => [
                'rate' => $current ? (string) $current->rate : '',
                'note' => (string) ($current->note ?? ''),
            ],
            'history' => $history->map(fn (ExchangeRateSnapshot $snapshot): array => array_merge(
                $this->row($snapshot, $base, $staleHours),
                ['id' => $snapshot->id],
            ))->values()->all(),
            'currencies' => $this->trackedCurrencies($base),
            'can_edit' => true,
        ];
    }

    // -----------------------------------------------------------------------
    // Queries and helpers
    // -----------------------------------------------------------------------

    /**
     * Newest snapshot per quote currency for one base.
     *
     * @return Collection<int, ExchangeRateSnapshot>
     */
    private function latestFor(string $base): Collection
    {
        $latest = ExchangeRateSnapshot::query()
            ->selectRaw('quote_currency, MAX(fetched_at) AS latest_fetched_at')
            ->where('base_currency', $base)
            ->groupBy('quote_currency');

        return ExchangeRateSnapshot::query()
            ->with('updatedByAdmin:id,full_name')
            ->joinSub($latest, 'latest_rates', function ($join): void {
                $join->on('exchange_rate_snapshots.quote_currency', '=', 'latest_rates.quote_currency')
                    ->on('exchange_rate_snapshots.fetched_at', '=', 'latest_rates.latest_fetched_at');
            })
            ->where('exchange_rate_snapshots.base_currency', $base)
            ->orderByDesc('exchange_rate_snapshots.id')
            ->get(['exchange_rate_snapshots.*'])
            ->unique('quote_currency')
            ->values();
    }

    /**
     * @return array<string, string>
     */
    private function filters(Request $request): array
    {
        $base = strtoupper(trim((string) $request->query('base', $this->defaultBase())));
        if (! (bool) preg_match('/^[A-Z]{3}$/', $base)) {
            $base = $this->defaultBase();
        }

        $source = (string) $request->query('source', 'all');
        if (! in_array($source, ['all', 'live', 'manual', 'fallback'], true)) {
            $source = 'all';
        }

        $sort = (string) $request->query('sort', 'currency');
        if (! in_array($sort, self::SORTS, true)) {
            $sort = 'currency';
        }

        return [
            'base' => $base,
            'q' => trim((string) $request->query('q', '')),
            'source' => $source,
            'sort' => $sort,
        ];
    }

    private function defaultBase(): string
    {
        return strtoupper((string) config('exchange_rates.base_currency', 'USD'));
    }

    /**
     * @return array<int, string>
     */
    private function baseOptions(): array
    {
        $bases = ExchangeRateSnapshot::query()->distinct()->orderBy('base_currency')->pluck('base_currency')->all();
        $bases[] = $this->defaultBase();

        return array_values(array_unique(array_filter(array_map(
            static fn ($code): string => strtoupper((string) $code),
            $bases,
        ))));
    }

    /**
     * Currencies that can be edited against the given base.
     *
     * @return array<int, string>
     */
    private function trackedCurrencies(string $base): array
    {
        $codes = array_map('strtoupper', (array) config('exchange_rates.currencies', []));
        $codes = array_merge(
            $codes,
            ExchangeRateSnapshot::query()->distinct()->pluck('quote_currency')->all(),
            DB::table('countries')->where('is_available', true)->whereNotNull('default_currency')->distinct()->pluck('default_currency')->all(),
        );

        $codes = array_values(array_unique(array_filter(array_map(
            static fn ($code): string => strtoupper((string) $code),
            $codes,
        ), static fn (string $code): bool => (bool) preg_match('/^[A-Z]{3}$/', $code) && $code !== $base)));

        sort($codes);

        return $codes;
    }

    private function sourceKey(ExchangeRateSnapshot $snapshot): string
    {
        if ((bool) $snapshot->is_fallback) {
            return 'fallback';
        }

        return $snapshot->source === (string) config('exchange_rates.manual_source', 'manual_admin')
            ? 'manual_admin'
            : 'live';
    }

    private function sourceLabel(ExchangeRateSnapshot $snapshot): string
    {
        if ((bool) $snapshot->is_fallback) {
            return 'Fallback seed';
        }

        return $this->sourceKey($snapshot) === 'manual_admin'
            ? 'Manual override'
            : 'Live · '.$snapshot->source;
    }

    private function isStale(ExchangeRateSnapshot $snapshot, int $staleHours): bool
    {
        if ((bool) $snapshot->is_fallback || ! $snapshot->fetched_at) {
            return true;
        }

        return $snapshot->fetched_at->lt(now()->subHours($staleHours));
    }

    private function formatRate(float $rate): string
    {
        if ($rate >= 1000) {
            return number_format($rate, 2, '.', ',');
        }

        $decimals = $rate >= 1 ? 6 : 8;

        return rtrim(rtrim(number_format($rate, $decimals, '.', ''), '0'), '.');
    }

    private function admin(): Admin
    {
        /** @var Admin $admin */
        $admin = Auth::guard('admin')->user();

        return $admin;
    }

    private function authorizeAccess(): void
    {
        abort_unless(AdminPermissions::allows(Auth::guard('admin')->user()?->role, self::AREA), 403);
    }
}
