<?php

namespace App\Features\Vas\Infrastructure;

use App\Application\Money\CurrencyMinorUnits;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Thin HTTP boundary for the VTU.ng Partner API (https://developer.vtu.ng/docs).
 *
 * Differences to VTpass that this class owns so callers never see them:
 *   - JSON bodies instead of form posts, `Authorization: Bearer` instead of
 *     `api-key`/`secret-key`/`public-key` headers.
 *   - `/v1/bills/*` resource routes instead of `api/pay` + `serviceID`.
 *   - Every write carries a mandatory `Idempotency-Key` header (UUID v4). The
 *     same key is the reconciliation handle: GET /v1/transactions/{key}.
 *   - Statuses `completed|processing|pending|refunded|failed|cancelled` are
 *     translated to the app's `delivered|pending|failed|reversed` vocabulary.
 *
 * Amounts in VTU.ng requests and responses are major currency units (naira);
 * the rest of the app works in minor units, so conversions stay in here.
 */
final class VtuNgClient
{
    /** Service key (app vocabulary) => purchase endpoint. */
    private const PURCHASE_PATHS = [
        'airtime' => 'bills/airtime',
        'data' => 'bills/data',
        'tv' => 'bills/cable-tv',
        'electricity' => 'bills/electricity',
        'education' => 'bills/education',
    ];

    /** Service key (app vocabulary) => plan/package listing endpoint. */
    private const PLAN_PATHS = [
        'data' => 'bills/data-plans',
        'tv' => 'bills/cable-packages',
        'education' => 'bills/education-plans',
    ];

    public function configured(): bool
    {
        return filled(config('services.vtu_ng.api_key'));
    }

    /**
     * @return array{ok:bool,variations:list<array{code:string,name:string,amount_minor:int,fixed_price:bool}>,message:string}
     */
    public function variations(string $service, string $providerId, ?string $serviceType = null): array
    {
        $path = self::PLAN_PATHS[$service] ?? null;
        if ($path === null) {
            return ['ok' => false, 'variations' => [], 'message' => 'This service does not use a plan list.'];
        }

        try {
            // Data is listed per network; cable TV and education per provider,
            // and education needs `service_type` to split WAEC's result-checker
            // PINs from its registration fees.
            $query = $service === 'data'
                ? ['network' => $providerId]
                : array_filter(['provider' => $providerId, 'service_type' => $serviceType], static fn ($value): bool => $value !== null && $value !== '');
            $response = $this->client()->get($path, $query);
            $rows = $this->rows($response);

            if (! $response->successful() || $rows === []) {
                return ['ok' => false, 'variations' => [], 'message' => 'VTU.ng could not provide plans for this service.'];
            }

            $variations = collect($rows)
                ->filter(fn ($row): bool => is_array($row))
                ->map(fn (array $row): array => [
                    'code' => trim((string) ($row['variation_code']
                        ?? $row['plan_code']
                        ?? $row['package_code']
                        ?? $row['code']
                        ?? $row['slug']
                        ?? $row['id']
                        ?? '')),
                    'name' => trim((string) ($row['name']
                        ?? $row['plan_name']
                        ?? $row['package_name']
                        ?? $row['label']
                        ?? $row['description']
                        ?? '')),
                    'amount_minor' => $this->minorFrom($row['amount'] ?? $row['price'] ?? $row['variation_amount'] ?? null),
                    'fixed_price' => true,
                ])
                ->filter(fn (array $row): bool => $row['code'] !== '' && $row['name'] !== '' && $row['amount_minor'] !== null)
                ->values()
                ->all();

            if ($variations === []) {
                return ['ok' => false, 'variations' => [], 'message' => 'No plans are currently available for this service.'];
            }

            return ['ok' => true, 'variations' => $variations, 'message' => ''];
        } catch (Throwable $exception) {
            Log::warning('VTU.ng catalog request failed', [
                'service' => $service,
                'provider' => $providerId,
                'exception' => $exception::class,
            ]);

            return ['ok' => false, 'variations' => [], 'message' => 'VTU.ng is temporarily unavailable. Please try again.'];
        }
    }

    /**
     * Verify a recipient before a purchase.
     *
     * Electricity is the odd one out: VTU.ng addresses a DisCo by `disco_slug`
     * (`ikedc`, `ekedc`, …) and rejects `provider` with "The disco slug field is
     * required". Cable TV verifies by smartcard number and JAMB by profile id
     * *plus* the item (`variation_code`) the customer is buying.
     *
     * @return array{ok:bool,customer_name:?string,message:string}
     */
    public function verify(string $service, string $providerId, string $customerId, ?string $type = null): array
    {
        [$path, $body] = match ($service) {
            'electricity' => ['bills/electricity/verify-meter', [
                'disco_slug' => $providerId,
                'meter_number' => $customerId,
                'meter_type' => $type ?: 'prepaid',
            ]],
            'tv' => ['bills/cable-tv/verify-smartcard', [
                'provider' => $providerId,
                'smartcard_number' => $customerId,
            ]],
            'education' => ['bills/education/verify-jamb', array_filter([
                'provider' => $providerId,
                'profile_id' => $customerId,
                'variation_code' => $type,
            ], static fn ($value): bool => $value !== null && $value !== '')],
            default => [null, []],
        };

        if ($path === null) {
            return ['ok' => false, 'customer_name' => null, 'message' => 'Recipient verification is not available for this service.'];
        }

        try {
            $response = $this->client()->post($path, $body);
            $json = (array) $response->json();
            // Success: {"message": "...", "verification": {...}}. Older payloads
            // carried the recipient under `data`/`transaction`, so keep both.
            $data = (array) (
                data_get($json, 'verification')
                ?? data_get($json, 'data')
                ?? data_get($json, 'transaction')
                ?? []
            );
            $name = trim((string) (
                data_get($data, 'customer_name')
                ?? data_get($data, 'customerName')
                ?? data_get($data, 'account_name')
                ?? data_get($data, 'name')
                ?? data_get($json, 'customer_name')
                ?? ''
            ));

            $ok = $response->successful() && $name !== '';

            return [
                'ok' => $ok,
                'customer_name' => $ok ? $name : null,
                'message' => $ok ? '' : $this->errorMessage($json, 'We could not verify those details. Check them and try again.'),
            ];
        } catch (Throwable $exception) {
            Log::warning('VTU.ng recipient verification failed', [
                'service' => $service,
                'provider' => $providerId,
                'exception' => $exception::class,
            ]);

            return ['ok' => false, 'customer_name' => null, 'message' => 'Recipient verification is temporarily unavailable. Please try again.'];
        }
    }

    /**
     * @param  array<string,mixed>  $body
     * @return array{reached:bool,status:string,external_id:?string,token:?string,code:?string,message:string}
     */
    public function purchase(string $service, array $body, string $idempotencyKey): array
    {
        $path = self::PURCHASE_PATHS[$service] ?? null;
        if ($path === null) {
            return $this->outcome(false, 'pending', null, null, null, 'This service is not available from VTU.ng.');
        }

        try {
            $response = $this->client()
                ->withHeaders(['Idempotency-Key' => $idempotencyKey])
                ->post($path, $body);

            return $this->normalizeOutcome($response, purchaseRequest: true);
        } catch (Throwable $exception) {
            Log::warning('VTU.ng purchase request failed', [
                'service' => $service,
                'idempotency_key' => $idempotencyKey,
                'exception' => $exception::class,
            ]);

            return $this->outcome(false, 'pending', null, null, null, 'VTU.ng is still confirming this request.');
        }
    }

    /** Reconcile by the Idempotency-Key used for the purchase. */
    /** @return array{reached:bool,status:string,external_id:?string,token:?string,code:?string,message:string} */
    public function transaction(string $idempotencyKey): array
    {
        try {
            $response = $this->client()->get(
                'transactions/'.rawurlencode($idempotencyKey),
                ['type' => 'bill_payment'],
            );

            // A 404 means the write never reached VTU.ng. Never fail the order on
            // it: the request may still be in flight, and releasing the reserved
            // debit while a purchase lands would double-spend the wallet.
            if ($response->status() === 404) {
                return $this->outcome(true, 'pending', null, null, 'not_found', 'VTU.ng has no record of this request yet.');
            }

            return $this->normalizeOutcome($response);
        } catch (Throwable $exception) {
            Log::warning('VTU.ng transaction lookup failed', [
                'idempotency_key' => $idempotencyKey,
                'exception' => $exception::class,
            ]);

            return $this->outcome(false, 'pending', null, null, null, 'VTU.ng is temporarily unavailable. The purchase is still pending.');
        }
    }

    private function client(): PendingRequest
    {
        $baseUrl = rtrim((string) config('services.vtu_ng.base_url', 'https://sandbox.vtu.ng/v1'), '/');

        return Http::baseUrl($baseUrl)
            ->acceptJson()
            ->asJson()
            ->connectTimeout(8)
            ->timeout(max(5, (int) config('services.vtu_ng.timeout', 20)))
            ->withToken((string) config('services.vtu_ng.api_key'));
    }

    /** @return list<array<string,mixed>> */
    private function rows(Response $response): array
    {
        return $this->rowsFrom((array) $response->json());
    }

    /** Walks `data`, `plans`, … containers until it finds the first list of rows. */
    /** @return list<array<string,mixed>> */
    private function rowsFrom(array $json): array
    {
        foreach (['data', 'plans', 'packages', 'products', 'variations'] as $key) {
            $value = $json[$key] ?? null;
            if (! is_array($value)) {
                continue;
            }

            if (array_is_list($value)) {
                $rows = array_values(array_filter($value, 'is_array'));
                if ($rows !== []) {
                    return $rows;
                }

                continue;
            }

            $nested = $this->rowsFrom($value);
            if ($nested !== []) {
                return $nested;
            }
        }

        return [];
    }

    /** @return array{reached:bool,status:string,external_id:?string,token:?string,code:?string,message:string} */
    private function normalizeOutcome(Response $response, bool $purchaseRequest = false): array
    {
        $json = (array) $response->json();
        $transaction = (array) (data_get($json, 'transaction') ?? data_get($json, 'data') ?? []);
        $statusField = $transaction['status'] ?? data_get($json, 'status');
        // Webhook-style payloads carry {"status":{"value":"completed"}}.
        $providerStatus = strtolower((string) (is_array($statusField) ? ($statusField['value'] ?? '') : $statusField));
        $code = $this->errorCode($json);
        $message = $this->errorMessage($json, (string) ($json['message'] ?? ''));

        // VTU.ng answers every rejected write with a 4xx and creates no
        // transaction ("if the purchase request failed (any 4xx), there is
        // nothing to poll"). Those are safe to fail and refund. A 409 means the
        // same idempotency key is in flight and a 429 means slow down, so both
        // stay pending until reconciliation.
        if ($purchaseRequest && $response->clientError()) {
            $status = $response->status();
            if ($status === 409 || $status === 429) {
                return $this->outcome(false, 'pending', null, null, $code, 'VTU.ng is still confirming this request.');
            }

            Log::warning('VTU.ng rejected a purchase request', [
                'http_status' => $status,
                'provider_code' => $code,
                'provider_message' => mb_substr($message, 0, 240),
            ]);

            return $this->outcome(
                true,
                'failed',
                null,
                null,
                $code,
                $message !== '' ? $message : 'VTU.ng rejected this request.',
            );
        }

        if (! $response->successful() || $providerStatus === '') {
            Log::warning('VTU.ng returned an inconclusive transaction response', [
                'http_status' => $response->status(),
                'provider_code' => $code,
                'provider_message' => mb_substr($message, 0, 240),
            ]);

            return $this->outcome(false, 'pending', null, null, $code, 'VTU.ng is still confirming this request.');
        }

        $status = match ($providerStatus) {
            'completed', 'successful', 'success', 'delivered' => 'delivered',
            'failed', 'cancelled', 'canceled', 'rejected' => 'failed',
            'refunded', 'reversed' => 'reversed',
            default => 'pending',
        };

        $externalId = $transaction['reference'] ?? $transaction['id'] ?? null;
        $token = $this->fulfilmentToken($transaction, $json);

        return $this->outcome(
            true,
            $status,
            filled($externalId) ? (string) $externalId : null,
            filled($token) ? (string) $token : null,
            $code,
            mb_substr($message !== '' ? $message : ucfirst($providerStatus), 0, 240),
        );
    }

    /**
     * What the member actually bought: an electricity token (prepaid meters
     * return it in `metadata`, with the units), education PINs, or a plain
     * `token`/`units` field. Without this the purchase is delivered but the
     * receipt is empty.
     *
     * @param  array<string,mixed>  $transaction
     * @param  array<string,mixed>  $json
     */
    private function fulfilmentToken(array $transaction, array $json): ?string
    {
        $token = $transaction['token']
            ?? $transaction['units']
            ?? data_get($transaction, 'meta.token')
            ?? data_get($transaction, 'metadata.token')
            ?? data_get($transaction, 'metadata.electricity_token')
            ?? data_get($transaction, 'metadata.meter_token')
            ?? data_get($json, 'token');

        $token = is_scalar($token) ? trim((string) $token) : '';

        if ($token === '') {
            $token = $this->examPins($transaction);
        }

        // Prepaid electricity: "1234 5678 … (45.0 units)" reads better on the
        // receipt than the bare token.
        $units = data_get($transaction, 'metadata.electricity_units') ?? data_get($transaction, 'metadata.units');
        $units = is_scalar($units) ? trim((string) $units) : '';
        if ($token !== '' && $units !== '' && ! str_contains($token, $units)) {
            $token .= " ({$units} units)";
        }

        return $token !== '' ? $token : null;
    }

    /** @param array<string,mixed> $transaction */
    private function examPins(array $transaction): string
    {
        $pins = data_get($transaction, 'education_exam_pins.pins');
        if (! is_array($pins)) {
            return '';
        }

        $lines = [];
        foreach ($pins as $pin) {
            if (! is_array($pin)) {
                continue;
            }

            $code = trim((string) ($pin['pin'] ?? ''));
            $serial = trim((string) ($pin['serial'] ?? ''));
            if ($code === '') {
                continue;
            }

            $lines[] = $serial !== '' ? "PIN {$code} (serial {$serial})" : "PIN {$code}";
        }

        return implode("\n", $lines);
    }

    /** @return array{reached:bool,status:string,external_id:?string,token:?string,code:?string,message:string} */
    private function outcome(bool $reached, string $status, ?string $externalId, ?string $token, ?string $code, string $message): array
    {
        return [
            'reached' => $reached,
            'status' => $status,
            'external_id' => $externalId,
            'token' => $token,
            'code' => $code,
            'message' => $message,
        ];
    }

    private function errorCode(array $json): ?string
    {
        $code = data_get($json, 'error.code') ?? data_get($json, 'code') ?? null;

        return filled($code) ? (string) $code : null;
    }

    private function errorMessage(array $json, string $fallback): string
    {
        // Structured errors first, then the field map: a validation rejection
        // ("The disco slug field is required") says more in `errors.*` than the
        // generic "The given data was invalid." Laravel puts in `message`.
        $message = trim((string) (data_get($json, 'error.message') ?? ''));

        if ($message === '') {
            foreach ((array) data_get($json, 'errors', []) as $messages) {
                $first = is_array($messages) ? reset($messages) : $messages;
                if (is_string($first) && trim($first) !== '') {
                    $message = trim($first);
                    break;
                }
            }
        }

        if ($message === '') {
            $message = trim((string) (data_get($json, 'message') ?? ''));
        }

        return $message !== '' ? $message : $fallback;
    }

    private function minorFrom(mixed $value): ?int
    {
        if (is_array($value)) {
            $value = $value['raw'] ?? $value['value'] ?? null;
        }

        return is_numeric($value) ? CurrencyMinorUnits::toMinor((string) $value, 'NGN') : null;
    }
}
