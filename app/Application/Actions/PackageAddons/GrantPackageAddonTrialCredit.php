<?php

namespace App\Application\Actions\PackageAddons;

use App\Application\Support\PackageAddonTrial;
use App\Models\Notification;
use App\Models\PackageAddon;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\UserPackageAddonCredit;
use App\Models\UserSubscription;
use Illuminate\Database\QueryException;

/**
 * Hands a member their one-time free-trial voucher for the add-on attached to
 * the plan they just joined.
 *
 * Called from ActivateSubscription, so both the wallet and the gateway paths
 * grant it, and called exactly once per (member, add-on): the firstOrCreate sits
 * on the unique index, which is what makes renewals grant nothing new.
 */
final class GrantPackageAddonTrialCredit
{
    public function handle(User $user, SubscriptionPlan $plan, ?UserSubscription $subscription = null): ?UserPackageAddonCredit
    {
        $addon = $plan->packageAddon()->first();

        if (! $addon instanceof PackageAddon || ! PackageAddonTrial::offered($addon)) {
            return null;
        }

        try {
            $credit = UserPackageAddonCredit::query()->firstOrCreate(
                ['user_id' => $user->id, 'package_addon_id' => $addon->id],
                [
                    'user_subscription_id' => $subscription?->id,
                    'amount_minor' => PackageAddonTrial::creditMinor($addon),
                    'currency' => strtoupper((string) ($addon->currency ?: 'USD')),
                    'trial_days' => PackageAddonTrial::days($addon),
                    'status' => UserPackageAddonCredit::STATUS_AVAILABLE,
                    'granted_at' => now(),
                ],
            );
        } catch (QueryException) {
            // Two activations landed together: the unique index kept the
            // promise, and this call simply reports the voucher that won.
            return UserPackageAddonCredit::query()
                ->where('user_id', $user->id)
                ->where('package_addon_id', $addon->id)
                ->first();
        }

        if (! $credit->wasRecentlyCreated) {
            return $credit;
        }

        Notification::query()->firstOrCreate(
            ['notification_key' => 'package-addon-trial-credit-'.$credit->id],
            [
                'user_id' => $user->id,
                'type' => 'package_addon_trial_credit',
                'title' => 'Free trial unlocked: '.$addon->name,
                'body' => 'Your '.$plan->name.' package came with a one-time '.$credit->trial_days
                    .'-day free trial for the '.$addon->name.' proxy, worth '.$credit->valueLabel()
                    .'. Start it from the add-ons page. Once it ends, buy or renew the proxy to keep submitting reviews.',
                'data' => [
                    'package_addon_id' => $addon->id,
                    'package_addon_name' => $addon->name,
                    'trial_credit_id' => $credit->id,
                    'credit_label' => $credit->valueLabel(),
                    'trial_days' => (int) $credit->trial_days,
                    'credit_minor' => (int) $credit->amount_minor,
                    'credit_currency' => (string) $credit->currency,
                ],
            ],
        );

        return $credit;
    }
}
