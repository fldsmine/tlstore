<?php

namespace App\Application\Actions\PackageAddons;

use App\Models\Notification;
use App\Models\PackageAddon;
use App\Models\User;
use App\Models\UserPackageAddon;
use App\Models\UserPackageAddonCredit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Turns a member's free-trial voucher into a live entitlement.
 *
 * The result is an ordinary `user_package_addons` row — `status = active`, a
 * start and an end — so the review rules keep working unchanged; `is_trial`
 * and `trial_credit_id` are what let the app and the admins tell it apart from a
 * paid term. Nothing is charged and no payment intent is written.
 */
final class RedeemPackageAddonTrialCredit
{
    public function __construct(private readonly PurchasePackageAddon $purchase) {}

    public function handle(User $user, PackageAddon $addon): UserPackageAddon
    {
        return DB::transaction(function () use ($user, $addon): UserPackageAddon {
            $addon = PackageAddon::query()->with('plan')
                ->where('is_active', true)
                ->lockForUpdate()
                ->findOrFail($addon->id);

            // Same rule as buying one: the matching package must be active.
            $this->purchase->assertEligible($user, $addon);

            $credit = UserPackageAddonCredit::query()
                ->where('user_id', $user->id)
                ->where('package_addon_id', $addon->id)
                ->lockForUpdate()
                ->first();

            $now = now();

            if ($credit === null) {
                throw ValidationException::withMessages(['trial' => $this->unavailableMessage(null)]);
            }

            // A repeated tap on the same voucher is not an error: the trial is
            // already running, so hand back the entitlement it created. Once it
            // has lapsed the voucher stays spent and the message says so.
            if ($credit->status === UserPackageAddonCredit::STATUS_USED) {
                $existing = UserPackageAddon::query()->find($credit->user_package_addon_id);

                if ($existing !== null
                    && $existing->status === 'active'
                    && $existing->starts_at?->lessThanOrEqualTo($now)
                    && $existing->ends_at?->greaterThan($now)) {
                    return $existing->load('addon.plan');
                }

                throw ValidationException::withMessages(['trial' => $this->unavailableMessage($credit)]);
            }

            if (! $credit->isAvailable()) {
                throw ValidationException::withMessages(['trial' => $this->unavailableMessage($credit)]);
            }

            $active = UserPackageAddon::query()
                ->where('user_id', $user->id)
                ->where('package_addon_id', $addon->id)
                ->where('status', 'active')
                ->where('starts_at', '<=', $now)
                ->where('ends_at', '>', $now)
                ->latest('ends_at')
                ->first();

            if ($active !== null) {
                // The add-on is already live (a paid term, or a trial of its
                // own), so a second entitlement would only overlap it.
                throw ValidationException::withMessages([
                    'trial' => 'This add-on is already active on your account, so the free trial was not started.',
                ]);
            }

            $entitlement = UserPackageAddon::query()->create([
                'user_id' => $user->id,
                'package_addon_id' => $addon->id,
                'payment_intent_id' => null,
                'trial_credit_id' => $credit->id,
                'status' => 'active',
                'is_trial' => true,
                'price_minor' => 0,
                'currency' => strtoupper((string) ($credit->currency ?: $addon->currency)),
                'starts_at' => $now,
                'ends_at' => $now->copy()->addDays(max(1, (int) $credit->trial_days)),
            ]);

            $credit->update([
                'status' => UserPackageAddonCredit::STATUS_USED,
                'used_at' => $now,
                'user_package_addon_id' => $entitlement->id,
            ]);

            Notification::query()->firstOrCreate(
                ['notification_key' => 'package-addon-trial-started-'.$entitlement->id],
                [
                    'user_id' => $user->id,
                    'type' => 'package_addon_trial_started',
                    'title' => 'Free trial started: '.$addon->name,
                    'body' => 'Your '.$credit->trial_days.'-day '.$addon->name.' trial runs until '
                        .$entitlement->ends_at?->toDateString()
                        .'. When it ends, buy or renew the proxy to keep submitting app reviews.',
                    'data' => [
                        'package_addon_id' => $addon->id,
                        'package_addon_name' => $addon->name,
                        'entitlement_id' => $entitlement->id,
                        'trial_credit_id' => $credit->id,
                        'trial_days' => (int) $credit->trial_days,
                        'ends_at' => $entitlement->ends_at?->toIso8601String(),
                        'ends_on' => $entitlement->ends_at?->toFormattedDateString(),
                    ],
                ],
            );

            return $entitlement->load('addon.plan');
        });
    }

    private function unavailableMessage(?UserPackageAddonCredit $credit): string
    {
        return match ($credit?->status) {
            UserPackageAddonCredit::STATUS_USED => 'Your free trial for this add-on has already been used. Buy or renew the add-on to keep going.',
            UserPackageAddonCredit::STATUS_CLEARED => 'This free trial was cleared when the add-on was purchased, so it cannot be used now.',
            default => 'You do not have a free trial credit for this add-on. It is granted once when you join its package.',
        };
    }
}
