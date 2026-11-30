<?php

namespace App\Application\Campaigns;

use App\Models\UserCampaignOrder;

/**
 * Rejection maths for user campaign orders.
 *
 * Rejecting an order returns the task budget (quantity × unit price) to the
 * requester's top-up wallet. The service fee is the platform's charge for
 * reviewing and preparing the campaign, so it is never refunded.
 *
 * The split is taken proportionally out of what was actually debited: an order
 * priced in a different currency than the wallet was converted once at
 * checkout, and converting again at refund time would move money with the FX
 * rate. Refund + retained always equals the original debit.
 */
final class CampaignOrderRefund
{
    /**
     * @return array{refund_minor: int, retained_minor: int, currency: string, fee_percent: float}
     */
    public static function quote(UserCampaignOrder $order): array
    {
        $debited = max(0, (int) $order->debited_amount_minor);
        $total = max(0, (int) $order->total_minor);
        $subtotal = max(0, (int) $order->subtotal_minor);

        $refund = $total > 0 ? (int) round($debited * $subtotal / $total) : $debited;
        $refund = max(0, min($debited, $refund));

        return [
            'refund_minor' => $refund,
            'retained_minor' => $debited - $refund,
            'currency' => strtoupper((string) ($order->debited_currency ?: $order->currency)),
            'fee_percent' => (float) $order->service_fee_percent,
        ];
    }
}
