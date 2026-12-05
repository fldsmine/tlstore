<?php

namespace App\Application\Actions\Vas;

use App\Features\Vas\Application\VasProviderRegistry;
use App\Models\VtuOrder;

final class ReconcileVasOrder
{
    public function __construct(
        private readonly VasProviderRegistry $providers,
        private readonly SettleVasOrder $settle,
    ) {}

    public function handle(VtuOrder $order): VtuOrder
    {
        if (! $order->status->isPending()) {
            return $order;
        }

        // Orders are pinned to the provider they were sent to. Never query an
        // order through another driver, even when the admin has switched the
        // active provider since.
        $provider = $this->providers->find($order->provider);
        if ($provider === null || ! $provider->configured()) {
            return $order;
        }

        return $this->settle->handle($order, $provider->requery($order));
    }
}
