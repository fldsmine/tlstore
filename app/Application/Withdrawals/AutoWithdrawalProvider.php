<?php

declare(strict_types=1);

namespace App\Application\Withdrawals;

use App\Models\WithdrawalRequest;

/**
 * One thing every payout provider must answer.
 *
 * The console's "Auto pay" sends a member's payout to whichever provider is
 * active. Providers differ in rails, currencies and onboarding, so each one
 * decides for itself whether it can pay a request and says why not — the
 * console never guesses, and it never sends a request the provider would bounce.
 */
interface AutoWithdrawalProvider
{
    /** Stable key stored on `withdrawal_requests.auto_provider` (e.g. `bachs`). */
    public function key(): string;

    public function label(): string;

    /** True when the credentials this provider needs are present. */
    public function configured(): bool;

    /** Currencies this provider can pay out today, e.g. `['NGN']`. */
    public function currencies(): array;

    /** Payout methods it can pay, e.g. `['bank_transfer']`. */
    public function methods(): array;

    /**
     * Why this provider cannot pay the request, or null when it can.
     *
     * Covers credentials, the rail, the currency and the payout details, so a
     * bulk run can explain every skip before anything leaves the server.
     */
    public function refusal(WithdrawalRequest $withdrawal): ?string;

    /**
     * Send the payout. Returning `accepted` means the provider took the
     * payment and gave a reference; anything else must be a failure with the
     * provider's message, never an exception.
     */
    public function pay(PayoutInstruction $instruction): AutoPayResult;

    /**
     * Ask the provider what became of a payout it accepted earlier.
     *
     * `$accountId` is the provider-side payee the payout was created for; some
     * providers only answer for that account, so the caller passes the cached id
     * when it has one and null otherwise.
     *
     * @return array{reached:bool,status:string,message:string,reference:?string}
     */
    public function status(string $reference, ?string $accountId = null): array;
}
