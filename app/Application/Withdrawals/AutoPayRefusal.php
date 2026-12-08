<?php

declare(strict_types=1);

namespace App\Application\Withdrawals;

/**
 * A refusal raised while onboarding a payee at a provider.
 *
 * The provider driver throws this instead of returning a result because the
 * onboarding happens inside {@see AutoWithdrawalProvider::pay()} and its message
 * is what the operator reads. `context` names the step, so a support ticket can
 * say "destination registration was refused" instead of "auto pay failed".
 */
final class AutoPayRefusal extends \RuntimeException
{
    /**
     * @param  array<string, mixed>  $context
     * @param  bool  $pendingReview  the provider has not refused: it is still
     *                               reviewing the payee, so a later retry can
     *                               succeed without anything being wrong.
     */
    public function __construct(
        string $message,
        public readonly array $context = [],
        public readonly bool $pendingReview = false,
    ) {
        parent::__construct($message);
    }
}
