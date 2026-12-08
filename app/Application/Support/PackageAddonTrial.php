<?php

namespace App\Application\Support;

use App\Application\Money\CurrencyMinorUnits;
use App\Models\PackageAddon;
use App\Models\UserPackageAddon;

/**
 * The arithmetic behind a package add-on's free trial.
 *
 * The credit a member receives is derived, never configured as an amount:
 *
 *     credit = discounted payable price ÷ term in days × trial days
 *
 * with the term read from the add-on's billing interval (`weekly` 7, `monthly`
 * 30, `quarterly` 90, `yearly` 365 days, times `duration_count`). The credit is
 * rounded to the add-on's minor units, never exceeds the price, and is at least
 * one minor unit so a very short trial still reads as an offer.
 *
 * Examples with the shipped proxies (discounted, monthly, 7/10/10 days):
 *   Playstore 750 ×0.98 = 735 → 735 ÷ 30 × 7  = 172  ($1.72)
 *   Galaxy    850 ×0.95 = 808 → 808 ÷ 30 × 10 = 269  ($2.69)
 *   Apple    1150 ×0.90 = 1035 → 1035 ÷ 30 × 10 = 345 ($3.45)
 */
final class PackageAddonTrial
{
    /** Days in one billing term of the add-on. */
    public static function termDays(PackageAddon $addon): int
    {
        $unit = match (strtolower((string) $addon->billing_interval)) {
            'weekly' => 7,
            'quarterly' => 90,
            'yearly', 'annual' => 365,
            default => 30,
        };

        return max(1, $unit * max(1, (int) $addon->duration_count));
    }

    /** Is this add-on offering a free trial at all? */
    public static function offered(PackageAddon $addon): bool
    {
        return (bool) $addon->is_active && (int) $addon->trial_days > 0;
    }

    /**
     * The trial length actually granted: the configured days, never longer
     * than one paid term (a trial that outlasts a purchase would be odd), and
     * zero when the add-on offers no trial.
     */
    public static function days(PackageAddon $addon): int
    {
        if (! self::offered($addon)) {
            return 0;
        }

        return min(max(1, (int) $addon->trial_days), self::termDays($addon));
    }

    /** What the trial is worth, in the add-on's own currency. */
    public static function creditMinor(PackageAddon $addon): int
    {
        $days = self::days($addon);

        if ($days === 0) {
            return 0;
        }

        $payable = app(PackageAddonPriceQuote::class)->payableMinor($addon);

        if ($payable <= 0) {
            return 0;
        }

        $credit = (int) round($payable * $days / self::termDays($addon));

        return min($payable, max(1, $credit));
    }

    /** The credit as money, e.g. "$1.72" — null when no trial is offered. */
    public static function label(PackageAddon $addon): ?string
    {
        $minor = self::creditMinor($addon);

        if ($minor === 0) {
            return null;
        }

        $currency = strtoupper((string) ($addon->currency ?: 'USD'));
        $amount = CurrencyMinorUnits::fromMinor($minor, $currency);

        return number_format($amount, CurrencyMinorUnits::precision($currency)).' '.$currency;
    }

    /**
     * The rejection sentence for a member whose latest entitlement for this
     * add-on was a trial that has since lapsed.
     *
     * It lives here rather than in the auto-approval command so the wording is
     * a pure function that can be asserted without running the whole command.
     */
    public static function lapsedRejection(PackageAddon $addon, UserPackageAddon $entitlement): string
    {
        return 'Your free '.$addon->name.' proxy trial ended on '
            .($entitlement->ends_at?->toDateString() ?? 'schedule')
            .' and no active add-on was found. Buy or renew the proxy to have your reviews approved.';
    }

    /** "7-day free trial worth $1.72", or null when no trial is offered. */
    public static function description(PackageAddon $addon): ?string
    {
        $days = self::days($addon);

        if ($days === 0) {
            return null;
        }

        $label = self::label($addon);

        return $days.'-day free trial'.($label === null ? '' : ' worth '.$label);
    }
}
