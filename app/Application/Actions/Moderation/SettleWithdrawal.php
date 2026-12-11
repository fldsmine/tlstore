<?php

namespace App\Application\Actions\Moderation;

use App\Application\Money\CurrencyMinorUnits;
use App\Enums\WithdrawalRequestStatus;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\LedgerEntry;
use App\Models\Notification;
use App\Models\WithdrawalRequest;
use App\Jobs\SendWithdrawalStatusTelegramJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

final class SettleWithdrawal
{
    public function handle(Admin $admin, WithdrawalRequest $withdrawal, string $decision, ?string $providerReference, ?string $reason): WithdrawalRequest
    {
        $settled = DB::transaction(function () use ($admin, $withdrawal, $decision, $providerReference, $reason): WithdrawalRequest {
            $withdrawal = WithdrawalRequest::query()->lockForUpdate()->findOrFail($withdrawal->id);
            // `processing` is the console's "we are paying this" state: the money
            // may be in flight, so paying or rejecting it must still settle the
            // same reservation. Anything past those two states is final.
            $status = $withdrawal->status instanceof WithdrawalRequestStatus
                ? $withdrawal->status->value
                : (string) $withdrawal->status;
            if (! in_array($status, ['pending', 'processing'], true)) {
                throw ValidationException::withMessages(['withdrawal' => 'This withdrawal is no longer open for settlement.']);
            }
            if (! in_array($decision, ['paid', 'rejected'], true)) {
                throw ValidationException::withMessages(['decision' => 'Decision must be paid or rejected.']);
            }

            $now = now();
            $reservation = LedgerEntry::query()->where('source_type', 'withdrawal_request')
                ->where('source_id', $withdrawal->id)->where('entry_type', 'withdrawal_reservation')->lockForUpdate()->firstOrFail();
            // Older requests reserved requested amount + fee. Normalize their
            // reservation to the request amount before posting or releasing it.
            if ((int) $reservation->amount_minor !== (int) $withdrawal->amount_minor) {
                $reservation->update([
                    'amount_minor' => (int) $withdrawal->amount_minor,
                    'description' => 'Withdrawal request',
                    'metadata' => array_merge($reservation->metadata ?? [], [
                        'withdrawal_amount_minor' => (int) $withdrawal->amount_minor,
                        'fee_minor' => (int) $withdrawal->fee_minor,
                        'payout_minor' => max(0, (int) $withdrawal->amount_minor - (int) $withdrawal->fee_minor),
                    ]),
                ]);
                $reservation->refresh();
            }
            if ($decision === 'paid') {
                $reservation->update(['status' => 'posted', 'posted_at' => $now, 'available_at' => $now]);
            } else {
                $reservation->update(['status' => 'posted', 'posted_at' => $now, 'available_at' => $now]);
                LedgerEntry::query()->firstOrCreate(['idempotency_key' => 'withdrawal-release:'.$withdrawal->id], [
                    'wallet_id' => $withdrawal->wallet_id,
                    'entry_type' => 'withdrawal_release', 'direction' => 'credit',
                    'amount_minor' => $reservation->amount_minor, 'status' => 'posted',
                    'source_type' => 'withdrawal_request', 'source_id' => $withdrawal->id,
                    'description' => 'Release reserved funds for rejected withdrawal',
                    'available_at' => $now, 'posted_at' => $now,
                ]);
            }

            $withdrawal->update([
                'status' => $decision,
                'processed_by_admin_id' => $admin->id,
                'provider_reference' => $providerReference,
                'failure_reason' => $decision === 'rejected' ? $reason : null,
                'processed_at' => $now,
            ]);
            $currency = strtoupper((string) ($withdrawal->currency ?: 'NGN'));
            $amount = number_format(
                CurrencyMinorUnits::fromMinor((int) $withdrawal->amount_minor, $currency),
                CurrencyMinorUnits::precision($currency),
            );
            $walletType = $withdrawal->wallet?->wallet_type;
            Notification::query()->firstOrCreate(
                ['notification_key' => 'withdrawal-decision-'.$withdrawal->id],
                [
                    'user_id' => $withdrawal->user_id,
                    'type' => 'withdrawal_decision',
                    'title' => $decision === 'paid' ? 'Withdrawal processed' : 'Withdrawal not approved',
                    'body' => $decision === 'paid'
                        ? 'Your withdrawal of '.$amount.' '.$currency.' has been marked as paid'.($providerReference ? ' (reference '.$providerReference.')' : '').'.'
                        : 'Your withdrawal of '.$amount.' '.$currency.' was not approved and the reserved funds are back in your wallet. '.($reason ?? 'Please contact support for more information.'),
                    'data' => [
                        'withdrawal_id' => $withdrawal->id,
                        'amount_minor' => (int) $withdrawal->amount_minor,
                        'amount' => $amount,
                        'currency' => $currency,
                        'reference' => (string) ($providerReference ?: $withdrawal->id),
                        'wallet_type' => $walletType?->value,
                        'wallet' => $walletType?->label() ?? 'Wallet',
                        'reason' => $reason,
                        'processed_at' => $now->toFormattedDateString(),
                        'status' => $decision,
                    ],
                ],
            );
            AuditLog::query()->create([
                'actor_admin_id' => $admin->id, 'action' => 'withdrawal.'.$decision,
                'entity_type' => 'withdrawal_request', 'entity_id' => (string) $withdrawal->id,
                'after_values' => ['decision' => $decision, 'provider_reference' => $providerReference, 'reason' => $reason],
                'created_at' => $now,
            ]);

            return $withdrawal->refresh();
        });

        $this->notifyTelegram($settled);

        return $settled;
    }

    /** A Telegram outage must not undo or block a settled withdrawal. */
    private function notifyTelegram(WithdrawalRequest $withdrawal): void
    {
        try {
            SendWithdrawalStatusTelegramJob::dispatch($withdrawal->id);
        } catch (\Throwable $error) {
            Log::warning('telegram.withdrawal_status_dispatch_failed', [
                'withdrawal_id' => $withdrawal->id,
                'error' => $error->getMessage(),
            ]);
        }
    }
}
