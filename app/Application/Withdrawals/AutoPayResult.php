<?php

declare(strict_types=1);

namespace App\Application\Withdrawals;

/**
 * What a payout provider said about one attempt.
 *
 * `accepted` is the only success the console acts on: the provider took the
 * payment and returned its own reference, so the request can be settled. A
 * refusal carries the provider's words verbatim — the operator reads them in the
 * drawer and in `failure_reason`, and finance needs them when a bank rejects a
 * transfer.
 */
final class AutoPayResult
{
    /** @param array<string, mixed> $meta */
    private function __construct(
        public readonly bool $accepted,
        public readonly string $status,
        public readonly ?string $reference,
        public readonly string $message,
        public readonly array $meta = [],
    ) {}

    /**
     * The provider took the payout.
     *
     * `$completed` is true when the provider also reported a terminal success
     * (Bachs answers `completed` in sandbox and on instant rails); otherwise the
     * payout is in flight and the provider's status is polled from the drawer.
     *
     * @param array<string, mixed> $meta
     */
    public static function accepted(?string $reference, string $message, array $meta = [], bool $completed = false): self
    {
        return new self(true, $completed ? 'completed' : 'accepted', $reference, $message, $meta);
    }

    /**
     * The provider may still clear the payee (Bachs reviews a new recipient).
     * Nothing was paid, so the request stays in processing.
     *
     * @param array<string, mixed> $meta
     */
    public static function pendingReview(string $message, array $meta = []): self
    {
        return new self(false, 'pending_review', null, $message, $meta);
    }

    /** @param array<string, mixed> $meta */
    public static function failed(string $message, array $meta = []): self
    {
        return new self(false, 'failed', null, $message, $meta);
    }

    public function failed(): bool
    {
        return ! $this->accepted;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'accepted' => $this->accepted,
            'status' => $this->status,
            'reference' => $this->reference,
            'message' => $this->message,
        ];
    }
}
