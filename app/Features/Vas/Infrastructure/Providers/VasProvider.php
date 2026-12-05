<?php

namespace App\Features\Vas\Infrastructure\Providers;

use App\Models\VtuOrder;

/**
 * Contract every value-added-services upstream implements.
 *
 * The app's catalog (service keys `airtime|data|tv|electricity|education` and
 * the provider ids the app already ships, e.g. `mtn-data`, `ikeja-electric`)
 * is the canonical vocabulary. A provider translates that vocabulary to its
 * own bill types, ids and payload shapes, so a purchase that was routed to it
 * can be reconciled through it later even when the admin has switched the
 * active provider in the meantime.
 */
interface VasProvider
{
    /** Stable key stored on `vtu_orders.provider` (e.g. `vtpass`). */
    public function key(): string;

    public function label(): string;

    /** True when the credentials this provider needs are present. */
    public function configured(): bool;

    /**
     * The provider's own id for a catalog provider, or null when this provider
     * does not sell it (the app then hides it while this provider is active).
     */
    public function providerId(string $service, string $serviceId): ?string;

    /**
     * @return array{ok:bool,variations:list<array{code:string,name:string,amount_minor:int,fixed_price:bool}>,message:string}
     */
    public function plans(string $service, string $serviceId): array;

    /** @return array{ok:bool,customer_name:?string,message:string} */
    public function verify(string $service, string $serviceId, string $customerId, ?string $type = null): array;

    /**
     * Send the purchase. `$context` carries the request inputs the provider
     * needs to shape its payload (variation code, meter type, subscription
     * action, which idempotency handle to reuse).
     *
     * @param  array<string,mixed>  $context
     * @return array{reached:bool,status:string,external_id:?string,token:?string,code:?string,message:string}
     */
    public function purchase(VtuOrder $order, array $context): array;

    /**
     * Ask the provider for the authoritative outcome of an earlier purchase.
     *
     * @return array{reached:bool,status:string,external_id:?string,token:?string,code:?string,message:string}
     */
    public function requery(VtuOrder $order): array;
}
