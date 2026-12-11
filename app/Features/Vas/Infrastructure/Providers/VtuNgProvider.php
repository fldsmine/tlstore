<?php

namespace App\Features\Vas\Infrastructure\Providers;

use App\Application\Money\CurrencyMinorUnits;
use App\Features\Vas\Infrastructure\VtuNgClient;
use App\Models\VtuOrder;

/**
 * VTU.ng Partner API behind the shared VAS contract.
 *
 * The app's catalog ids are VTpass-shaped (`mtn-data`, `etisalat-data`, …) while
 * VTU.ng addresses billers by its own slug (`mtn`, `t2mobile`, `ikedc`, …), so
 * every id goes through {@see self::PROVIDER_IDS}. Providers missing from the
 * map are reported as unsupported and hidden from the catalog while VTU.ng is
 * the active provider, instead of being sent as a request that cannot succeed.
 *
 * The slugs are VTU.ng's, not display names: 9mobile is `t2mobile`, Showmax is
 * not sold at all, and electricity is addressed by disco slug (`ikedc`,
 * `ekedc`, …) in a `disco_slug` field — sending `provider` there is rejected
 * with "The disco slug field is required".
 */
final class VtuNgProvider implements VasProvider
{
    /**
     * Canonical catalog id => VTU.ng slug.
     *
     * @var array<string, array<string, string>>
     */
    private const PROVIDER_IDS = [
        'airtime' => [
            'mtn' => 'mtn',
            'glo' => 'glo',
            'airtel' => 'airtel',
            '9mobile' => 't2mobile',
        ],
        'data' => [
            'mtn-data' => 'mtn',
            'glo-data' => 'glo',
            'airtel-data' => 'airtel',
            'etisalat-data' => 't2mobile',
            'smile-direct' => 'smile',
        ],
        'tv' => [
            'dstv' => 'dstv',
            'gotv' => 'gotv',
            'startimes' => 'startimes',
        ],
        'electricity' => [
            'ikeja-electric' => 'ikedc',
            'eko-electric' => 'ekedc',
            'abuja-electric' => 'aedc',
            'kano-electric' => 'kedco',
            'portharcourt-electric' => 'phed',
            'jos-electric' => 'jed',
            'ibadan-electric' => 'ibedc',
            'kaduna-electric' => 'kaedco',
            'enugu-electric' => 'eedc',
            'benin-electric' => 'bedc',
        ],
        'education' => [
            'jamb' => 'jamb',
            'waec' => 'waec',
            'waec-registration' => 'waec',
        ],
    ];

    /**
     * Catalog id => VTU.ng `service_type` for education. A single upstream
     * provider (`waec`) sells both the result-checker PIN and the registration,
     * so only this extra field tells them apart.
     *
     * @var array<string, string>
     */
    private const EDUCATION_SERVICE_TYPES = [
        'waec' => 'result_checker',
        'waec-registration' => 'registration',
        'jamb' => 'jamb',
    ];

    public function __construct(private readonly VtuNgClient $client) {}

    public function key(): string
    {
        return 'vtu_ng';
    }

    public function label(): string
    {
        return 'VTU.ng';
    }

    public function configured(): bool
    {
        return $this->client->configured();
    }

    public function providerId(string $service, string $serviceId): ?string
    {
        return self::PROVIDER_IDS[$service][$serviceId] ?? null;
    }

    public function plans(string $service, string $serviceId): array
    {
        $providerId = $this->providerId($service, $serviceId);
        if ($providerId === null) {
            return ['ok' => false, 'variations' => [], 'message' => 'VTU.ng does not sell this provider.'];
        }

        return $this->client->variations($service, $providerId, $this->educationServiceType($service, $serviceId));
    }

    /** VTU.ng `service_type` for education ids, null for every other service. */
    public function educationServiceType(string $service, string $serviceId): ?string
    {
        return $service === 'education' ? (self::EDUCATION_SERVICE_TYPES[$serviceId] ?? null) : null;
    }

    public function verify(string $service, string $serviceId, string $customerId, ?string $type = null): array
    {
        $providerId = $this->providerId($service, $serviceId);
        if ($providerId === null) {
            return ['ok' => false, 'customer_name' => null, 'message' => 'VTU.ng cannot verify this provider.'];
        }

        return $this->client->verify($service, $providerId, $customerId, $type);
    }

    public function purchase(VtuOrder $order, array $context): array
    {
        $providerId = $this->providerId($order->service, $order->service_id);
        if ($providerId === null) {
            return [
                'reached' => true,
                'status' => 'failed',
                'external_id' => null,
                'token' => null,
                'code' => 'unsupported_provider',
                'message' => 'VTU.ng does not sell this provider.',
            ];
        }

        return $this->client->purchase(
            $order->service,
            $this->payload($order, $context, $providerId),
            $this->idempotencyKey($order),
        );
    }

    public function requery(VtuOrder $order): array
    {
        return $this->client->transaction($this->idempotencyKey($order));
    }

    /**
     * The Idempotency-Key sent with the purchase, stored on the order so a
     * reconciliation always looks up the transaction that was actually created.
     */
    private function idempotencyKey(VtuOrder $order): string
    {
        $stored = data_get((array) $order->meta, 'provider_request_key');

        return filled($stored) ? (string) $stored : (string) $order->request_id;
    }

    /** @param array<string,mixed> $context @return array<string,mixed> */
    private function payload(VtuOrder $order, array $context, string $providerId): array
    {
        $amount = CurrencyMinorUnits::fromMinor((int) $order->amount_ngn_minor, 'NGN');
        $variationCode = $context['variation_code'] ?? null;
        $planField = (string) config('services.vtu_ng.plan_field', 'variation_code');
        $phone = $order->phone ?: $order->customer_id;

        return match ($order->service) {
            'airtime' => array_filter([
                'network' => $providerId,
                'phone' => $phone,
                'amount' => $amount,
            ], static fn ($value): bool => $value !== null && $value !== ''),
            'data' => array_filter([
                'network' => $providerId,
                'phone' => $phone,
                $planField => $variationCode,
            ], static fn ($value): bool => $value !== null && $value !== ''),
            'tv' => array_filter([
                'provider' => $providerId,
                'smartcard_number' => $order->customer_id,
                $planField => $variationCode,
                'subscription_type' => $context['subscription_action'] ?? 'change',
                'amount' => $amount,
                'quantity' => max(1, min(3, (int) ($context['quantity'] ?? 1))),
            ], static fn ($value): bool => $value !== null && $value !== ''),
            'electricity' => array_filter([
                'disco_slug' => $providerId,
                'meter_number' => $order->customer_id,
                'meter_type' => $context['meter_type'] ?? 'prepaid',
                'amount' => $amount,
            ], static fn ($value): bool => $value !== null && $value !== ''),
            'education' => array_filter([
                'provider' => $providerId,
                'service_type' => $this->educationServiceType($order->service, (string) $order->service_id),
                // JAMB is bought against the candidate's profile id; WAEC pins
                // are delivered to the buyer's phone number.
                ($order->service_id === 'jamb' ? 'profile_id' : 'phone') => $order->service_id === 'jamb'
                    ? $order->customer_id
                    : ($order->customer_id ?: $phone),
                $planField => $variationCode,
                'amount' => $amount,
            ], static fn ($value): bool => $value !== null && $value !== ''),
            default => [],
        };
    }
}
