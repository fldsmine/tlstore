<?php

declare(strict_types=1);

namespace App\Application\Actions\Moderation;

use App\Application\Withdrawals\PayoutInstruction;
use App\Application\Withdrawals\WithdrawalProviders;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\WithdrawalPayoutRecipient;
use App\Models\WithdrawalRequest;
use Illuminate\Validation\ValidationException;

/**
 * Ask the provider what became of a payout that was already released.
 *
 * Providers pay out asynchronously: an accepted payout can still fail at the
 * bank minutes later. The console has no webhook for payouts yet, so an
 * operator can pull the provider's status from the drawer.
 *
 * A `paid` request is **not** demoted on a late failure — the ledger has already
 * posted and a demotion would need a reversal that finance must decide. The
 * failure is recorded (message, `auto_pay_status`) and audited as
 * `withdrawal.payout_failed_after_payment`, which is the flag to act on.
 */
final class RefreshWithdrawalPayoutStatus
{
    public function __construct(private readonly WithdrawalProviders $providers) {}

    /**
     * @return array{reached: bool, status: string, message: string, reference: ?string, auto: array<string, mixed>}
     */
    public function handle(Admin $admin, WithdrawalRequest $withdrawal): array
    {
        $withdrawal = WithdrawalRequest::query()->findOrFail($withdrawal->id);
        $reference = trim((string) ($withdrawal->auto_pay_reference ?: $withdrawal->provider_reference));

        if ($reference === '') {
            return [
                'reached' => false,
                'status' => 'unknown',
                'message' => 'This request has no provider payout to check.',
                'reference' => null,
                'auto' => $this->auto($withdrawal),
            ];
        }

        $provider = $this->providers->find($withdrawal->auto_provider) ?? $this->providers->active();

        if ($provider === null) {
            return [
                'reached' => false,
                'status' => 'unknown',
                'message' => 'No payout provider is configured, so the payout cannot be checked.',
                'reference' => $reference,
                'auto' => $this->auto($withdrawal),
            ];
        }

        $status = $provider->status($reference, $this->payeeAccountId($withdrawal, $provider->key()));

        if (($status['reached'] ?? false) === true) {
            $withdrawal->forceFill([
                'auto_provider' => $withdrawal->auto_provider ?: $provider->key(),
                'auto_pay_status' => (string) $status['status'],
                'auto_pay_message' => (string) $status['message'],
            ])->save();

            if ((string) $status['status'] === 'failed') {
                AuditLog::query()->create([
                    'actor_admin_id' => $admin->id,
                    'action' => 'withdrawal.payout_failed_after_payment',
                    'entity_type' => 'withdrawal_request',
                    'entity_id' => (string) $withdrawal->id,
                    'after_values' => [
                        'provider' => $provider->key(),
                        'provider_reference' => $reference,
                        'provider_status' => 'failed',
                        'reason' => (string) $status['message'],
                    ],
                    'created_at' => now(),
                ]);
            }
        }

        return [
            'reached' => (bool) ($status['reached'] ?? false),
            'status' => (string) ($status['status'] ?? 'unknown'),
            'message' => (string) ($status['message'] ?? 'The provider did not answer.'),
            'reference' => $reference,
            'auto' => $this->auto($withdrawal->refresh()),
        ];
    }

    /**
     * The provider-side payee the payout was created for, when it is cached.
     */
    private function payeeAccountId(WithdrawalRequest $withdrawal, string $providerKey): ?string
    {
        try {
            $instruction = PayoutInstruction::make($withdrawal);
        } catch (ValidationException) {
            return null;
        }

        $recipient = WithdrawalPayoutRecipient::query()
            ->where('provider', $providerKey)
            ->where('user_id', $instruction->userId)
            ->where('currency', $instruction->currency)
            ->where('bank_code', (string) $instruction->bankCode)
            ->where('account_number', $instruction->accountNumber)
            ->first();

        $id = $recipient?->external_account_id;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /** @return array<string, mixed> */
    private function auto(WithdrawalRequest $withdrawal): array
    {
        return [
            'provider' => $withdrawal->auto_provider,
            'status' => $withdrawal->auto_pay_status,
            'reference' => $withdrawal->auto_pay_reference,
            'message' => $withdrawal->auto_pay_message,
            'attempts' => (int) $withdrawal->auto_pay_attempts,
            'attempted_at' => $withdrawal->auto_pay_attempted_at?->format('d M Y H:i'),
        ];
    }
}
