<?php

declare(strict_types=1);

namespace App\Application\Withdrawals\Providers;

use App\Application\Money\CurrencyMinorUnits;
use App\Application\Payments\BachsApi;
use App\Application\Withdrawals\AutoPayRefusal;
use App\Application\Withdrawals\AutoPayResult;
use App\Application\Withdrawals\AutoWithdrawalProvider;
use App\Application\Withdrawals\PayoutInstruction;
use App\Models\WithdrawalPayoutRecipient;
use App\Models\WithdrawalRequest;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;

/**
 * Bachs Pay behind the shared auto-withdrawal contract.
 *
 * Bachs pays out from an account's *own* balance to that account holder's
 * verified destination ("A destination must belong to you"), so paying members
 * is the Connect flow, not a single call:
 *
 *   1. open a recipient account for the member            `POST /accounts`
 *   2. submit the account holder's name                   `POST /accounts/{id}`
 *   3. register their bank account as a payout destination `POST /accounts/{id}`
 *   4. move the payout (plus its fee) into that account    `POST /transfers`
 *   5. pay out to the destination from that account        `POST /payouts`
 *
 * Steps 1–3 are onboarding and happen once per member + bank account; the ids
 * are cached in `withdrawal_payout_recipients` and reused. Steps 4–5 run for
 * every payout, each with its own idempotency key so a retry cannot pay twice.
 *
 * Every refusal becomes {@see AutoPayRefusal} carrying the provider's own words;
 * a request stays in `processing` with that message in `failure_reason`, and the
 * operator can retry or pay by hand.
 */
final class BachsPayoutProvider implements AutoWithdrawalProvider
{
    /** Provider statuses that mean the money has arrived. */
    private const COMPLETED_STATUSES = ['completed', 'paid', 'succeeded', 'successful'];

    public function key(): string
    {
        return 'bachs';
    }

    public function label(): string
    {
        return 'Bachs Pay';
    }

    public function configured(): bool
    {
        return BachsApi::configured();
    }

    /** @return list<string> */
    public function currencies(): array
    {
        $configured = (array) config('trustlens.withdrawal_providers.bachs.currencies', ['NGN']);

        return array_values(array_map('strtoupper', $configured));
    }

    /** @return list<string> */
    public function methods(): array
    {
        return array_values((array) config('trustlens.withdrawal_providers.bachs.methods', ['bank_transfer']));
    }

    public function refusal(WithdrawalRequest $withdrawal): ?string
    {
        if (! $this->configured()) {
            return 'Bachs is not configured: save the BACHS_API_KEY on System settings → API keys & secrets.';
        }

        if (! in_array(PayoutInstruction::railFor($withdrawal), $this->methods(), true)) {
            return 'Bachs only pays bank transfers automatically; this request uses another withdrawal method.';
        }

        $currency = strtoupper((string) $withdrawal->currency);
        if (! in_array($currency, $this->currencies(), true)) {
            return 'Bachs only pays NGN automatically; this request is in '.($currency !== '' ? $currency : 'an unknown currency').'.';
        }

        $problems = PayoutInstruction::problems($withdrawal);

        return $problems === [] ? null : implode(' ', $problems);
    }

    public function pay(PayoutInstruction $instruction): AutoPayResult
    {
        $config = BachsApi::config();
        $base = BachsApi::baseUrl($config);

        if (! $this->configured()) {
            return AutoPayResult::failed('Bachs is not configured: save the BACHS_API_KEY on System settings → API keys & secrets.');
        }

        try {
            $recipient = $this->recipient($instruction, $config, $base);
            $fundedMinor = $this->fund($recipient, $instruction, $config, $base);
            $result = $this->createPayout($recipient, $instruction, $config, $base, $fundedMinor);

            $recipient->forceFill(['last_used_at' => now()])->save();

            return $result;
        } catch (AutoPayRefusal $refusal) {
            $this->rememberFailure($instruction, $refusal);

            return $refusal->pendingReview
                ? AutoPayResult::pendingReview($refusal->getMessage(), $refusal->context)
                : AutoPayResult::failed($refusal->getMessage(), $refusal->context);
        } catch (ConnectionException) {
            return AutoPayResult::failed('Bachs could not be reached, so the payout is unconfirmed. Check the Bachs dashboard before retrying.');
        }
    }

    public function status(string $reference, ?string $accountId = null): array
    {
        $config = BachsApi::config();
        $base = BachsApi::baseUrl($config);

        if (! $this->configured()) {
            return ['reached' => false, 'status' => 'unknown', 'message' => 'Bachs is not configured.', 'reference' => $reference];
        }

        try {
            $response = BachsApi::client($config, $accountId)->get($base.'/payouts/'.rawurlencode($reference));
        } catch (ConnectionException) {
            return ['reached' => false, 'status' => 'unknown', 'message' => 'Bachs could not be reached.', 'reference' => $reference];
        }

        if (! $response->successful()) {
            return ['reached' => false, 'status' => 'unknown', 'message' => BachsApi::errorMessage($response), 'reference' => $reference];
        }

        $status = strtolower((string) (data_get($response->json(), 'status') ?? 'unknown'));

        return [
            'reached' => true,
            'status' => $status,
            'message' => 'Bachs reports the payout as '.$status.'.',
            'reference' => $reference,
        ];
    }

    // -----------------------------------------------------------------------
    // Onboarding
    // -----------------------------------------------------------------------

    /**
     * The cached payee, onboarding it at Bachs when it is new or incomplete.
     *
     * @param  array<string, mixed>  $config
     */
    private function recipient(PayoutInstruction $instruction, array $config, string $base): WithdrawalPayoutRecipient
    {
        $recipient = WithdrawalPayoutRecipient::query()
            ->where('provider', $this->key())
            ->where('user_id', $instruction->userId)
            ->where('currency', $instruction->currency)
            ->where('bank_code', (string) $instruction->bankCode)
            ->where('account_number', $instruction->accountNumber)
            ->first();

        if ($recipient !== null && $recipient->isUsable()) {
            if ($instruction->accountName !== '' && $recipient->account_name !== $instruction->accountName) {
                $recipient->forceFill(['account_name' => $instruction->accountName])->save();
            }

            return $recipient;
        }

        $recipient ??= new WithdrawalPayoutRecipient([
            'user_id' => $instruction->userId,
            'provider' => $this->key(),
            'currency' => $instruction->currency,
            'bank_code' => (string) $instruction->bankCode,
            'account_number' => $instruction->accountNumber,
            'status' => 'pending',
        ]);

        $recipient->forceFill(['account_name' => $instruction->accountName])->save();

        if (! $recipient->external_account_id) {
            $recipient->forceFill([
                'external_account_id' => $this->openAccount($instruction, $config, $base),
                // A destination belongs to the account it was registered on, so
                // a freshly opened one starts without a destination.
                'destination_id' => null,
            ])->save();
        }

        $accountId = (string) $recipient->external_account_id;

        if (! $recipient->destination_id) {
            $this->submitHolder($accountId, $instruction, $config, $base);
            $recipient->forceFill([
                'destination_id' => $this->submitDestination($accountId, $instruction, $config, $base),
                'status' => 'active',
                'failure_reason' => null,
                'registered_at' => now(),
            ])->save();
        }

        return $recipient->refresh();
    }

    /** @param array<string, mixed> $config */
    private function openAccount(PayoutInstruction $instruction, array $config, string $base): string
    {
        $response = BachsApi::client($config)->post($base.'/accounts', [
            'contact_email' => $instruction->userEmail !== null && $instruction->userEmail !== ''
                ? $instruction->userEmail
                : (string) config('mail.from.address', 'support@tlstore.app'),
            'display_name' => $instruction->accountName !== ''
                ? $instruction->accountName
                : 'TLStore member #'.$instruction->userId,
            'country' => 'NG',
            'entity_type' => 'individual',
            'configuration' => [
                'recipient' => [
                    'capabilities' => [
                        'payouts' => ['requested' => true],
                        'transfers' => ['requested' => true],
                    ],
                ],
            ],
        ]);

        if (! $response->successful()) {
            throw new AutoPayRefusal(
                'Bachs refused to open a payout account for this member: '.BachsApi::errorMessage($response),
                ['step' => 'account'],
            );
        }

        $id = data_get($response->json(), 'id') ?? data_get($response->json(), 'data.id');

        if (! is_string($id) || trim($id) === '') {
            throw new AutoPayRefusal(
                'Bachs opened no payout account: the response carried no account id.',
                ['step' => 'account', 'body' => $response->json()],
            );
        }

        return $id;
    }

    /** @param array<string, mixed> $config */
    private function submitHolder(string $accountId, PayoutInstruction $instruction, array $config, string $base): void
    {
        $name = trim($instruction->accountName) !== '' ? trim($instruction->accountName) : 'TLStore Member #'.$instruction->userId;
        $parts = preg_split('/\s+/', $name) ?: [$name];
        $first = (string) array_shift($parts);
        $last = trim(implode(' ', $parts));

        $response = BachsApi::client($config, $accountId)->post($base.'/accounts/'.rawurlencode($accountId), [
            'fields' => [
                'persons' => [[
                    'first_name' => $first,
                    'last_name' => $last !== '' ? $last : 'Member',
                    'relationship' => ['representative' => true],
                ]],
            ],
        ]);

        if (! $response->successful()) {
            throw new AutoPayRefusal(
                'Bachs refused the account holder details: '.BachsApi::errorMessage($response),
                ['step' => 'person'],
            );
        }
    }

    /** @param array<string, mixed> $config */
    private function submitDestination(string $accountId, PayoutInstruction $instruction, array $config, string $base): string
    {
        $response = BachsApi::client($config, $accountId)->post($base.'/accounts/'.rawurlencode($accountId), [
            'fields' => [
                'payout_destination' => [
                    'currency' => $instruction->currency,
                    'type' => 'bank_account',
                    'account_number' => $instruction->accountNumber,
                    'account_name' => $instruction->accountName,
                    'bank_code' => (string) $instruction->bankCode,
                ],
            ],
        ]);

        if (! $response->successful()) {
            throw new AutoPayRefusal(
                'Bachs refused this member\'s bank account: '.BachsApi::errorMessage($response),
                ['step' => 'destination'],
            );
        }

        $body = $response->json();
        $destinationId = data_get($body, 'fields.payout_destination.id') ?? data_get($body, 'payout_destination.id');
        $capability = strtolower((string) data_get($body, 'configuration.recipient.capabilities.payouts.status', ''));

        if (! is_string($destinationId) || trim($destinationId) === '') {
            $destinationId = $this->findDestination($accountId, $instruction, $config, $base);
        }

        if (! is_string($destinationId) || trim($destinationId) === '') {
            throw new AutoPayRefusal(
                'Bachs accepted the bank account but is still reviewing it, so it cannot be paid yet. Retry once the destination is usable on the Bachs dashboard.',
                ['step' => 'destination', 'capability' => $capability],
                pendingReview: true,
            );
        }

        return $destinationId;
    }

    /** @param array<string, mixed> $config */
    private function findDestination(string $accountId, PayoutInstruction $instruction, array $config, string $base): ?string
    {
        $response = BachsApi::client($config, $accountId)->get($base.'/payouts/destinations');

        if (! $response->successful()) {
            return null;
        }

        $rows = data_get($response->json(), 'data');
        $rows = is_array($rows) ? $rows : (array) $response->json();

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $number = (string) (data_get($row, 'account_number') ?? data_get($row, 'bank_account.account_number') ?? '');
            $code = (string) (data_get($row, 'bank_code') ?? data_get($row, 'bank_account.bank_code') ?? '');
            $id = (string) (data_get($row, 'id') ?? '');

            if ($id === '' || $number !== $instruction->accountNumber) {
                continue;
            }

            if ($code !== '' && $code !== (string) $instruction->bankCode) {
                continue;
            }

            return $id;
        }

        return null;
    }

    // -----------------------------------------------------------------------
    // Funding and payout
    // -----------------------------------------------------------------------

    /**
     * Move the payout (plus Bachs's fee) into the member's payout account.
     *
     * A retry must not fund twice, so the account's balance is read first: when
     * it already covers the payout, nothing is transferred. When the fee cannot
     * be estimated the payout amount is funded alone and Bachs's own
     * `INSUFFICIENT_BALANCE` refusal is reported verbatim.
     *
     * @param  array<string, mixed>  $config
     * @return int the amount funded (0 when the account was already funded)
     */
    private function fund(WithdrawalPayoutRecipient $recipient, PayoutInstruction $instruction, array $config, string $base): int
    {
        $gross = max($instruction->amountMinor, $this->estimateGross($instruction, $config, $base));
        $available = $this->accountBalance((string) $recipient->external_account_id, $instruction->currency, $config, $base);

        if ($available !== null && $available >= $gross) {
            return 0;
        }

        $response = BachsApi::client($config, null, 'withdrawal-'.$instruction->withdrawalId.'-funding')
            ->post($base.'/transfers', [
                'destination' => (string) $recipient->external_account_id,
                'amount' => BachsApi::amount($gross, $instruction->currency),
                'currency' => $instruction->currency,
                'transfer_group' => 'withdrawal-'.$instruction->withdrawalId,
                'description' => $instruction->narration,
            ]);

        if (! $response->successful()) {
            throw new AutoPayRefusal(
                'Bachs refused to fund the payout account: '.BachsApi::errorMessage($response)
                .' The platform balance may be short; nothing was sent to the member.',
                ['step' => 'transfer'],
            );
        }

        return $gross;
    }

    /**
     * The amount to move so the payout amount still arrives after Bachs's fee.
     *
     * `POST /payouts/estimate` answers `gross_from_amount`; when it cannot be
     * read the payout amount is used as-is rather than guessing a fee.
     *
     * @param  array<string, mixed>  $config
     */
    private function estimateGross(PayoutInstruction $instruction, array $config, string $base): int
    {
        try {
            $response = BachsApi::client($config)->post($base.'/payouts/estimate', [
                'amount' => BachsApi::amount($instruction->amountMinor, $instruction->currency),
                'currency' => $instruction->currency,
                'payout_method' => 'BANK_TRANSFER',
            ]);
        } catch (ConnectionException) {
            return $instruction->amountMinor;
        }

        if (! $response->successful()) {
            Log::info('bachs.payout_estimate_unavailable', [
                'withdrawal_id' => $instruction->withdrawalId,
                'status' => $response->status(),
            ]);

            return $instruction->amountMinor;
        }

        $gross = data_get($response->json(), 'gross_from_amount');
        $grossMinor = is_numeric($gross)
            ? CurrencyMinorUnits::toMinor((float) $gross, $instruction->currency)
            : 0;

        return max($instruction->amountMinor, $grossMinor);
    }

    /**
     * The account's balance in the payout currency, in minor units.
     *
     * Bachs's balance payload shape is not guaranteed, so this returns null
     * (meaning "unknown, fund anyway") instead of a wrong number.
     *
     * @param  array<string, mixed>  $config
     */
    private function accountBalance(string $accountId, string $currency, array $config, string $base): ?int
    {
        if ($accountId === '') {
            return null;
        }

        try {
            $response = BachsApi::client($config, $accountId)->get($base.'/balances');
        } catch (ConnectionException) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $rows = data_get($response->json(), 'balances') ?? data_get($response->json(), 'data');
        $rows = is_array($rows) ? $rows : [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            if (strtoupper((string) (data_get($row, 'currency') ?? '')) !== strtoupper($currency)) {
                continue;
            }

            $amount = data_get($row, 'available_balance') ?? data_get($row, 'available') ?? data_get($row, 'balance');

            if (! is_numeric($amount)) {
                return null;
            }

            return CurrencyMinorUnits::toMinor((float) $amount, $currency);
        }

        return null;
    }

    /** @param array<string, mixed> $config */
    private function createPayout(
        WithdrawalPayoutRecipient $recipient,
        PayoutInstruction $instruction,
        array $config,
        string $base,
        int $fundedMinor,
    ): AutoPayResult {
        $response = BachsApi::client($config, (string) $recipient->external_account_id, 'withdrawal-'.$instruction->withdrawalId)
            ->post($base.'/payouts', [
                'destination' => (string) $recipient->destination_id,
                'amount' => BachsApi::amount($instruction->amountMinor, $instruction->currency),
                'reference' => $instruction->reference,
            ]);

        if (! $response->successful()) {
            throw new AutoPayRefusal(
                'Bachs refused the payout: '.BachsApi::errorMessage($response),
                ['step' => 'payout'],
            );
        }

        $body = $response->json();
        $reference = data_get($body, 'id') ?? data_get($body, 'data.id');

        if (! is_string($reference) || trim($reference) === '') {
            throw new AutoPayRefusal(
                'Bachs accepted the request but returned no payout id, so it cannot be tracked. Check the Bachs dashboard before retrying.',
                ['step' => 'payout', 'body' => $body],
            );
        }

        $status = strtolower((string) (data_get($body, 'status') ?? data_get($body, 'data.status') ?? 'pending'));

        return AutoPayResult::accepted(
            $reference,
            'Bachs accepted payout '.$reference.' ('.$status.').',
            [
                'step' => 'payout',
                'provider_status' => $status,
                'funded_minor' => $fundedMinor,
                'destination' => $recipient->destination_id,
            ],
            in_array($status, self::COMPLETED_STATUSES, true),
        );
    }

    /**
     * Keep the payee row honest when onboarding stops half-way.
     *
     * Only onboarding steps are recorded here: a refused *payout* says nothing
     * about the payee, and overwriting its status would force a full
     * re-registration on the next attempt.
     */
    private function rememberFailure(PayoutInstruction $instruction, AutoPayRefusal $refusal): void
    {
        $step = (string) ($refusal->context['step'] ?? '');

        if (! in_array($step, ['account', 'person', 'destination'], true)) {
            return;
        }

        WithdrawalPayoutRecipient::query()
            ->where('provider', $this->key())
            ->where('user_id', $instruction->userId)
            ->where('currency', $instruction->currency)
            ->where('bank_code', (string) $instruction->bankCode)
            ->where('account_number', $instruction->accountNumber)
            ->update([
                'status' => $refusal->pendingReview ? 'pending' : 'failed',
                'failure_reason' => $refusal->getMessage(),
                'updated_at' => now(),
            ]);
    }
}
