<?php

declare(strict_types=1);

namespace App\Application\Payments;

use App\Application\Money\CurrencyMinorUnits;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Shared Bachs plumbing for payouts.
 *
 * Bachs authenticates with a bearer secret key. A payout "acts as" an account
 * through the `X-Account-Id` header, and every money-moving call must carry an
 * `Idempotency-Key` — a retry without one pays twice. Amounts are decimal
 * strings in the destination's currency (`"9000.00"`), not minor units.
 *
 * Kept next to {@see FincraApi} so the drivers do not each reinvent headers,
 * amount formatting and error extraction.
 */
final class BachsApi
{
    /** @return array<string, mixed> */
    public static function config(): array
    {
        return (array) config('trustlens.payment_gateways.bachs', []);
    }

    /** A payout only needs the secret key; the webhook secret is for pay-ins. */
    public static function configured(): bool
    {
        $secret = self::config()['secret_key'] ?? null;

        return is_string($secret) && trim($secret) !== '';
    }

    /** @param array<string, mixed> $config */
    public static function client(array $config, ?string $accountId = null, ?string $idempotencyKey = null): PendingRequest
    {
        $request = Http::acceptJson()
            ->timeout(20)
            ->withToken((string) ($config['secret_key'] ?? ''));

        if ($accountId !== null && $accountId !== '') {
            $request = $request->withHeaders(['X-Account-Id' => $accountId]);
        }

        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $request = $request->withHeaders(['Idempotency-Key' => $idempotencyKey]);
        }

        return $request;
    }

    /** @param array<string, mixed> $config */
    public static function baseUrl(array $config): string
    {
        return rtrim((string) ($config['base_url'] ?? 'https://api.bachs.io/v1'), '/');
    }

    /**
     * Bachs wants a two-decimal string in major units: "9000.00".
     */
    public static function amount(int $amountMinor, string $currency): string
    {
        return number_format(
            CurrencyMinorUnits::fromMinor($amountMinor, strtoupper($currency)),
            max(2, CurrencyMinorUnits::precision(strtoupper($currency))),
            '.',
            '',
        );
    }

    /**
     * The provider's own words, whatever shape the error arrived in.
     *
     * Bachs answers `{code, message}` on refusals and sometimes nests it under
     * `error`; a gateway page or a timeout has no body at all, so the status is
     * the fallback rather than an empty reason.
     */
    public static function errorMessage(Response $response): string
    {
        $body = $response->json();
        $body = is_array($body) ? $body : [];

        $code = (string) (data_get($body, 'code') ?? data_get($body, 'error.code') ?? '');
        $message = (string) (data_get($body, 'message') ?? data_get($body, 'error.message') ?? '');

        if ($message === '' && $code === '') {
            $message = 'Bachs answered HTTP '.$response->status().'.';
        }

        $message = trim($message);

        return $code !== '' && ! str_contains($message, $code)
            ? $code.': '.$message
            : $message;
    }
}
