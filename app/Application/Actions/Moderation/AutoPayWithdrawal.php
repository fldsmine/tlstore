<?php

declare(strict_types=1);

namespace App\Application\Actions\Moderation;

use App\Application\Withdrawals\PayoutInstruction;
use App\Application\Withdrawals\WithdrawalProviders;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\WithdrawalRequest;
use Illuminate\Validation\ValidationException;

/**
 * Pay one `processing` withdrawal through the active payout provider.
 *
 * The two outcomes an operator cares about:
 *
 *   - **accepted** — the provider took the payout and gave a reference, so the
 *     request is settled through {@see SettleWithdrawal}: the reservation posts,
 *     the member is notified, Telegram fires and `withdrawal.paid` is audited,
 *     exactly as a manual "Mark paid" would. The provider's id becomes the
 *     request's `provider_reference`, so the receipt and the audit trail name it.
 *   - **refused** — the provider's own words go into `failure_reason` and the
 *     request stays `processing`, ready for a retry or a manual payment. Nothing
 *     is released and no money moves in the ledger.
 *
 * A provider that is still reviewing the payee is not a failure: the message is
 * recorded and the request also stays `processing`.
 */
final class AutoPayWithdrawal
{
    public function __construct(
        private readonly WithdrawalProviders $providers,
        private readonly SettleWithdrawal $settle,
    ) {}

    /**
     * @return array{id: int, ok: bool, status: string, message: string, reference: ?string, provider: ?string, paid: bool}
     */
    public function handle(Admin $admin, WithdrawalRequest $withdrawal): array
    {
        $withdrawal = WithdrawalRequest::query()->findOrFail($withdrawal->id);
        $status = $withdrawal->status instanceof \BackedEnum
            ? (string) $withdrawal->status->value
            : (string) $withdrawal->status;

        if ($status !== 'processing') {
            return $this->summary($withdrawal, false, 'skipped', 'Only a request marked as processing can be paid automatically.', null);
        }

        $check = $this->providers->check($withdrawal);

        if (! $check['ok']) {
            return $this->recordRefusal($admin, $withdrawal, (string) ($check['reason'] ?? 'Auto pay is unavailable.'), null, 'failed');
        }

        $provider = $this->providers->active();

        if ($provider === null) {
            return $this->recordRefusal($admin, $withdrawal, 'No payout provider is configured.', null, 'failed');
        }

        try {
            $instruction = PayoutInstruction::make($withdrawal);
        } catch (ValidationException $exception) {
            return $this->recordRefusal(
                $admin,
                $withdrawal,
                (string) ($exception->validator->errors()->first() ?: 'The payout details are incomplete.'),
                $provider->key(),
                'failed',
            );
        }

        $result = $provider->pay($instruction);

        if (! $result->accepted) {
            return $this->recordRefusal(
                $admin,
                $withdrawal,
                $result->message,
                $provider->key(),
                $result->status === 'pending_review' ? 'pending_review' : 'failed',
                $result->reference,
            );
        }

        $settled = $this->settle->handle($admin, $withdrawal, 'paid', $result->reference, null);

        $settled->forceFill([
            'auto_provider' => $provider->key(),
            'auto_pay_status' => $result->status,
            'auto_pay_reference' => $result->reference,
            'auto_pay_message' => $result->message,
            'auto_pay_attempted_at' => now(),
            'auto_pay_attempts' => (int) $withdrawal->auto_pay_attempts + 1,
        ])->save();

        AuditLog::query()->create([
            'actor_admin_id' => $admin->id,
            'action' => 'withdrawal.auto_pay_succeeded',
            'entity_type' => 'withdrawal_request',
            'entity_id' => (string) $withdrawal->id,
            'after_values' => [
                'provider' => $provider->key(),
                'provider_status' => $result->status,
                'provider_reference' => $result->reference,
                'amount_minor' => $instruction->amountMinor,
                'currency' => $instruction->currency,
            ],
            'created_at' => now(),
        ]);

        return $this->summary($settled->refresh(), true, 'paid', $result->message.'. Marked as paid.', $result->reference, $provider->key());
    }

    /**
     * Record a refused attempt and leave the request in processing.
     *
     * @return array{id: int, ok: bool, status: string, message: string, reference: ?string, provider: ?string, paid: bool}
     */
    private function recordRefusal(
        Admin $admin,
        WithdrawalRequest $withdrawal,
        string $message,
        ?string $provider,
        string $autoStatus,
        ?string $reference = null,
    ): array {
        $message = trim($message) !== '' ? trim($message) : 'The provider refused the payout without a reason.';

        $withdrawal->forceFill([
            'auto_provider' => $provider,
            'auto_pay_status' => $autoStatus,
            'auto_pay_reference' => $reference,
            'auto_pay_message' => $message,
            'auto_pay_attempted_at' => now(),
            'auto_pay_attempts' => (int) $withdrawal->auto_pay_attempts + 1,
            // The request stays in processing: a retry, or a manual payment,
            // is still the operator's call. Nothing was paid.
            'status' => 'processing',
            'failure_reason' => $autoStatus === 'pending_review' ? $withdrawal->failure_reason : $message,
        ])->save();

        AuditLog::query()->create([
            'actor_admin_id' => $admin->id,
            'action' => 'withdrawal.auto_pay_failed',
            'entity_type' => 'withdrawal_request',
            'entity_id' => (string) $withdrawal->id,
            'after_values' => [
                'provider' => $provider,
                'provider_status' => $autoStatus,
                'provider_reference' => $reference,
                'reason' => $message,
            ],
            'created_at' => now(),
        ]);

        return $this->summary($withdrawal->refresh(), false, $autoStatus, $message, $reference, $provider);
    }

    /**
     * @return array{id: int, ok: bool, status: string, message: string, reference: ?string, provider: ?string, paid: bool}
     */
    private function summary(
        WithdrawalRequest $withdrawal,
        bool $ok,
        string $status,
        string $message,
        ?string $reference,
        ?string $provider = null,
    ): array {
        return [
            'id' => (int) $withdrawal->id,
            'ok' => $ok,
            'status' => $status,
            'message' => $message,
            'reference' => $reference,
            'provider' => $provider,
            'paid' => $ok,
        ];
    }
}
