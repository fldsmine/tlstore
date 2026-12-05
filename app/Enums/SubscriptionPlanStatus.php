<?php

namespace App\Enums;

/**
 * Availability state of a purchasable package, set from the admin console.
 *
 * `Restocked` is the everyday state and shows nothing extra in the app.
 * `Limited` marks the package as running short — it stays purchasable but the
 * app flags it. `SoldOut` is the only state that refuses a purchase: the card
 * stays in the catalog so members can compare tiers, but checkout answers with
 * "choose another package".
 */
enum SubscriptionPlanStatus: string
{
    case Restocked = 'restocked';
    case Limited = 'limited';
    case SoldOut = 'sold_out';

    public function label(): string
    {
        return match ($this) {
            self::Restocked => 'Restocked',
            self::Limited => 'Limited',
            self::SoldOut => 'Sold out',
        };
    }

    /** Only a sold-out package blocks the purchase flow. */
    public function isPurchasable(): bool
    {
        return $this !== self::SoldOut;
    }

    /** States the app has to announce on the package card. */
    public function isHighlighted(): bool
    {
        return $this !== self::Restocked;
    }
}
