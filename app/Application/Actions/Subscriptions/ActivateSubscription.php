<?php

namespace App\Application\Actions\Subscriptions;

use App\Application\Actions\PackageAddons\GrantPackageAddonTrialCredit;
use App\Application\Actions\Referrals\CreditReferralReward;
use App\Application\Actions\Wallets\CreditUserWallet;
use App\Application\Money\CurrencyMinorUnits;
use App\Enums\WalletType;
use App\Models\PaymentIntent;
use App\Models\Notification;
use App\Models\SubscriptionPlan;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\UserSubscription;
use Illuminate\Support\Facades\DB;

final class ActivateSubscription
{
    public function handle(User $user, SubscriptionPlan $plan, PaymentIntent $intent): UserSubscription
    {
        return DB::transaction(function () use ($user, $plan, $intent): UserSubscription {
            $existing = UserSubscription::query()->where('payment_intent_id', $intent->id)->first();
            if ($existing) {
                return $existing->load(['plan.group', 'plan.features']);
            }

            $plan = SubscriptionPlan::query()->with(['features', 'group'])->lockForUpdate()->findOrFail($plan->id);
            if ($plan->product_type->value !== 'marketplace_access') {
                throw new \RuntimeException('Location coverage packages are no longer offered.');
            }
            $now = $intent->paid_at ?? now();
            $startsAt = $now;
            $endsAt = match ($plan->billing_interval->value) {
                'weekly' => $startsAt->copy()->addWeeks($plan->duration_count),
                'monthly' => $startsAt->copy()->addMonthsNoOverflow($plan->duration_count),
                'quarterly' => $startsAt->copy()->addMonthsNoOverflow(3 * $plan->duration_count),
                default => throw new \RuntimeException('Unsupported subscription duration.'),
            };
            // A user may keep one active package in each subscription group.
            // Switching packages replaces only the active package in this plan's group.
            $groupKey = $plan->group?->group_key;
            if ($groupKey !== null) {
                UserSubscription::query()
                    ->where('user_id', $user->id)->where('product_type', 'marketplace_access')
                    ->where('status', 'active')->where('ends_at', '>', $now)
                    ->whereHas('plan.group', fn ($query) => $query->where('group_key', $groupKey))
                    ->update(['status' => 'cancelled', 'cancelled_at' => $now, 'updated_at' => $now]);
            }

            $discountPercent = min(max((float) $plan->discount, 0), 100);
            $subscription = UserSubscription::query()->create([
                'user_id' => $user->id,
                'subscription_plan_id' => $plan->id,
                'payment_intent_id' => $intent->id,
                'product_type' => $plan->product_type->value,
                'status' => 'active',
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'plan_snapshot' => [
                    'plan_key' => $plan->plan_key,
                    'name' => $plan->name,
                    'currency' => $plan->currency,
                    'listed_price_minor' => $plan->price_minor,
                    'discount_percent' => $discountPercent,
                    'paid_amount_minor' => $intent->amount_minor,
                    'paid_currency' => $intent->currency,
                    'bonus' => $plan->bonus,
                    'max_review_tasks' => $plan->max_review_tasks,
                    'max_ad_shares' => $plan->max_ad_shares,
                    'group_key' => $plan->group?->group_key,
                    'eligible_app_store' => $plan->eligible_app_store,
                    'eligible_app_category' => $plan->eligible_app_category,
                    'minimum_withdrawal_minor' => $plan->minimum_withdrawal_minor,
                    'withdrawal_days' => $plan->withdrawal_days,
                    'daily_revenue_minor' => $plan->daily_revenue_minor,
                    'task_reward_minor' => $plan->task_reward_minor,
                    'daily_task_limit' => $plan->daily_task_limit,
                ],
            ]);


            $bonusMinor = CurrencyMinorUnits::toMinor($plan->bonus, $plan->currency);
            if ($bonusMinor > 0 && $this->rewardSettingEnabled('rewards.subscription_bonus_active')) {
                app(CreditUserWallet::class)->handle(
                    $user,
                    WalletType::Bonus,
                    $bonusMinor,
                    $plan->currency,
                    'subscription_bonus',
                    'user_subscription',
                    $subscription->id,
                    'subscription-bonus:'.$intent->id,
                    'Plan welcome bonus',
                    $now,
                );
            }

            // A plan that carries a package add-on comes with a one-time free
            // trial for it. The grant is idempotent per (member, add-on), so a
            // renewal or a re-subscribe never adds a second voucher.
            app(GrantPackageAddonTrialCredit::class)->handle($user, $plan, $subscription);

            app(CreditReferralReward::class)->handle(
                $user,
                $intent->amount_minor,
                $intent->currency,
                'subscription',
                'user_subscription',
                $subscription->id,
                'referral-subscription:'.$intent->id,
                'Referral subscription reward: '.$plan->name,
                $plan,
            );

            $activationBody = match ($plan->group?->group_key) {
                'group_b', 'group_c' => "🎉 You're Officially Cleared to Start Reviewing Apps!\n\n"
                    ."Your {$plan->name} Product Tester package is now active on TLstore!\n\n"
                    .'You now have access to eligible app-testing and review assignments, where you can explore applications, share genuine feedback, complete assigned tasks and earn rewards for your contributions.' . "\n\n"
                    .'Your next opportunity could be just one review away!' . "\n\n"
                    ."Welcome aboard. Let's get to work!",
                'group_a' => "🎉 You're Officially Cleared to Start Sharing Ads!\n\n"
                    ."Your {$plan->name} Ads Sharing package is now active on TLstore!\n\n"
                    .'You now have access to eligible sponsored ads and sharing assignments, where you can discover campaigns, share them publicly, complete assigned tasks and earn rewards for your contributions.' . "\n\n"
                    .'Your next opportunity could be just one share away!' . "\n\n"
                    ."Welcome aboard. Let's get to work!",
                default => 'Your '.$plan->name.' package is active. Welcome aboard. Let\'s get to work!',
            };

            Notification::query()->firstOrCreate(
                ['notification_key' => 'subscription-activated-'.$subscription->id],
                [
                    'user_id' => $user->id,
                    'type' => 'subscription_activated',
                    'title' => $plan->name . ' is activated',
                    'body' => $activationBody,
                    'data' => ['user_subscription_id' => $subscription->id, 'subscription_plan_id' => $plan->id, 'plan_name' => $plan->name, 'group_key' => $plan->group?->group_key, 'ends_at' => $endsAt->toDateString()],
                ],
            );

            return $subscription->load(['plan.group', 'plan.features']);
        });
    }

    private function rewardSettingEnabled(string $key): bool
    {
        $value = SystemSetting::query()->where('setting_key', $key)->value('value');
        if ($value === null) return true;

        return filter_var(is_array($value) ? ($value['enabled'] ?? true) : $value, FILTER_VALIDATE_BOOLEAN);
    }
}
