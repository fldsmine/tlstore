<?php

namespace App\Application\Actions\Money;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\ExchangeRateSnapshot;
use Illuminate\Support\Facades\DB;

/**
 * Writes a manual override snapshot for one pair.
 *
 * The store keeps every rate change as a dated snapshot, so this never edits
 * history: it adds a row now, stamped with the operator and an optional note.
 * The next successful "Reload live rates" writes a newer row and takes over
 * again. The previous rate is captured in the audit entry.
 */
final class RecordManualExchangeRate
{
    public function handle(Admin $admin, string $base, string $quote, float $rate, ?string $note = null): ExchangeRateSnapshot
    {
        $base = strtoupper($base);
        $quote = strtoupper($quote);
        $now = now();

        return DB::transaction(function () use ($admin, $base, $quote, $rate, $note, $now): ExchangeRateSnapshot {
            $previous = ExchangeRateSnapshot::query()
                ->where('base_currency', $base)
                ->where('quote_currency', $quote)
                ->orderByDesc('fetched_at')
                ->orderByDesc('id')
                ->first();

            $snapshot = ExchangeRateSnapshot::query()->updateOrCreate(
                ['base_currency' => $base, 'quote_currency' => $quote, 'fetched_at' => $now],
                [
                    'rate' => $rate,
                    'source' => (string) config('exchange_rates.manual_source', 'manual_admin'),
                    'is_fallback' => false,
                    'source_published_at' => null,
                    'note' => $note,
                    'updated_by_admin_id' => $admin->id,
                ],
            );

            AuditLog::query()->create([
                'actor_admin_id' => $admin->id,
                'action' => 'exchange_rate.manual_update',
                'entity_type' => 'exchange_rate_snapshot',
                'entity_id' => $base.'/'.$quote,
                'before_values' => [
                    'rate' => $previous?->rate,
                    'source' => $previous?->source,
                    'fetched_at' => $previous?->fetched_at?->toIso8601String(),
                ],
                'after_values' => [
                    'rate' => $rate,
                    'source' => $snapshot->source,
                    'note' => $note,
                    'fetched_at' => $now->toIso8601String(),
                    'snapshot_id' => $snapshot->id,
                ],
                'created_at' => $now,
            ]);

            return $snapshot->refresh()->load('updatedByAdmin');
        });
    }
}
