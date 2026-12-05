<?php

namespace App\Features\Vas\Infrastructure\Providers;

use App\Application\Money\CurrencyMinorUnits;
use App\Features\Vas\Infrastructure\VtpassClient;
use App\Models\VtuOrder;

/** VTpass (https://vtpass.com/documentation) behind the shared VAS contract. */
final class VtpassProvider implements VasProvider
{
    public function __construct(private readonly VtpassClient $client) {}

    public function key(): string
    {
        return 'vtpass';
    }

    public function label(): string
    {
        return 'VTpass';
    }

    public function configured(): bool
    {
        return $this->client->configured();
    }

    /** VTpass uses the app's canonical ids as its own service ids. */
    public function providerId(string $service, string $serviceId): ?string
    {
        return $serviceId;
    }

    public function plans(string $service, string $serviceId): array
    {
        return $this->client->variations($this->providerId($service, $serviceId) ?? $serviceId);
    }

    public function verify(string $service, string $serviceId, string $customerId, ?string $type = null): array
    {
        // VTpass expects the meter type for electricity and the JAMB item for
        // education. Cable TV is verified with the smartcard number alone.
        $vtpassType = in_array($service, ['electricity', 'education'], true) ? $type : null;

        return $this->client->verify($serviceId, $customerId, $vtpassType);
    }

    public function purchase(VtuOrder $order, array $context): array
    {
        return $this->client->purchase($this->payload($order, $context));
    }

    public function requery(VtuOrder $order): array
    {
        return $this->client->requery($order->request_id);
    }

    /** @param array<string,mixed> $context @return array<string,mixed> */
    private function payload(VtuOrder $order, array $context): array
    {
        $variationCode = $context['variation_code'] ?? null;
        $meterType = $context['meter_type'] ?? null;
        $subscriptionAction = $context['subscription_action'] ?? null;

        $payload = [
            'request_id' => $order->request_id,
            'serviceID' => $order->service_id,
            'phone' => $order->phone,
            'amount' => CurrencyMinorUnits::fromMinor((int) $order->amount_ngn_minor, 'NGN'),
        ];

        if (in_array($order->service, ['data', 'tv', 'education', 'electricity'], true)) {
            $payload['billersCode'] = $order->customer_id;
        }
        if ($variationCode !== null) {
            $payload['variation_code'] = $variationCode;
        }
        if ($order->service === 'electricity') {
            $payload['variation_code'] = $meterType;
        }
        if ($order->service === 'tv') {
            $payload['subscription_type'] = $subscriptionAction;
        }

        return $payload;
    }
}
