<?php

namespace Tests\Feature;

use App\Application\Actions\PackageAddons\ActivatePackageAddon;
use App\Application\Actions\PackageAddons\GrantPackageAddonTrialCredit;
use App\Application\Actions\PackageAddons\RedeemPackageAddonTrialCredit;
use App\Application\Support\PackageAddonTrial;
use App\Models\Notification;
use App\Models\PackageAddon;
use App\Models\PaymentIntent;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\UserPackageAddon;
use App\Models\UserPackageAddonCredit;
use App\Models\UserSubscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * The one-time free trial that comes with a plan's package add-on.
 *
 * The rules pinned here are the ones the member can feel:
 *   1. the credit is the discounted price pro-rated to the trial, nothing more;
 *   2. it is granted once per (member, add-on) and renewals grant nothing;
 *   3. redeeming it starts a real entitlement, and only while the plan is live;
 *   4. buying the add-on outright clears an unused voucher;
 *   5. the scheduler warns before the end, closes the trial after it and never
 *      repeats a notice;
 *   6. a lapsed trial is named in the auto-approval rejection.
 */
class PackageAddonTrialTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_credit_is_the_discounted_price_pro_rated_to_the_trial(): void
    {
        $this->travelTo(Carbon::parse('2026-12-07 09:00:00'));

        $playstore = $this->addon(['addon_key' => 'playstore', 'name' => 'Playstore', 'price_minor' => 750, 'discount' => 2, 'trial_days' => 7]);
        $galaxy = $this->addon(['addon_key' => 'galaxy', 'name' => 'Galaxy', 'price_minor' => 850, 'discount' => 5, 'trial_days' => 10]);
        $apple = $this->addon(['addon_key' => 'apple', 'name' => 'Apple', 'price_minor' => 1150, 'discount' => 10, 'trial_days' => 10]);

        // 735 × 7/30 = 171.5 → 172, 808 × 10/30 = 269.3 → 269, 1035 × 10/30 = 345.
        $this->assertSame(7, PackageAddonTrial::days($playstore));
        $this->assertSame(172, PackageAddonTrial::creditMinor($playstore));
        $this->assertSame('1.72 USD', PackageAddonTrial::label($playstore));

        $this->assertSame(10, PackageAddonTrial::days($galaxy));
        $this->assertSame(269, PackageAddonTrial::creditMinor($galaxy));

        $this->assertSame(10, PackageAddonTrial::days($apple));
        $this->assertSame(345, PackageAddonTrial::creditMinor($apple));
    }

    public function test_an_add_on_without_trial_days_offers_nothing(): void
    {
        $addon = $this->addon(['trial_days' => 0]);

        $this->assertFalse(PackageAddonTrial::offered($addon));
        $this->assertSame(0, PackageAddonTrial::days($addon));
        $this->assertSame(0, PackageAddonTrial::creditMinor($addon));
        $this->assertNull(PackageAddonTrial::label($addon));
        $this->assertNull(PackageAddonTrial::description($addon));
    }

    public function test_activating_a_plan_grants_the_voucher_once_and_renewals_grant_nothing(): void
    {
        $user = User::factory()->create();
        $plan = $this->plan();
        $addon = $this->addon(['plan_id' => $plan->id, 'trial_days' => 10]);
        $subscription = $this->subscription($user, $plan);

        $grant = app(GrantPackageAddonTrialCredit::class);

        $first = $grant->handle($user, $plan->fresh(), $subscription);
        $second = $grant->handle($user, $plan->fresh(), $subscription);

        $this->assertNotNull($first);
        $this->assertSame($first->id, $second?->id);
        $this->assertSame(1, UserPackageAddonCredit::query()->where('user_id', $user->id)
            ->where('package_addon_id', $addon->id)->count());

        $credit = $first->fresh();
        $this->assertSame(UserPackageAddonCredit::STATUS_AVAILABLE, $credit->status);
        $this->assertSame(10, $credit->trial_days);
        $this->assertSame(1, Notification::query()
            ->where('user_id', $user->id)
            ->where('type', 'package_addon_trial_credit')
            ->count());

        // A voucher that has been spent is not handed back by a later renewal.
        $credit->update(['status' => UserPackageAddonCredit::STATUS_USED, 'used_at' => now()]);
        $grant->handle($user, $plan->fresh(), $subscription);

        $this->assertSame(UserPackageAddonCredit::STATUS_USED, $credit->fresh()->status);
    }

    public function test_redeeming_the_voucher_starts_a_trial_entitlement(): void
    {
        $this->travelTo(Carbon::parse('2026-12-07 09:00:00'));

        $user = User::factory()->create();
        $plan = $this->plan();
        $addon = $this->addon(['plan_id' => $plan->id, 'trial_days' => 10]);
        $subscription = $this->subscription($user, $plan);
        app(GrantPackageAddonTrialCredit::class)->handle($user, $plan, $subscription);

        $response = $this->withToken($this->token($user))
            ->postJson(route('api.v1.package-addons.trial', $addon))
            ->assertCreated()
            ->assertJsonPath('data.is_trial', true)
            ->assertJsonPath('data.status', 'active');

        $entitlement = UserPackageAddon::query()->findOrFail($response->json('data.id'));

        $this->assertSame($user->id, $entitlement->user_id);
        $this->assertTrue((bool) $entitlement->is_trial);
        $this->assertSame(0, (int) $entitlement->price_minor);
        $this->assertSame('2026-12-17 09:00:00', $entitlement->ends_at->toDateTimeString());

        $credit = UserPackageAddonCredit::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame(UserPackageAddonCredit::STATUS_USED, $credit->status);
        $this->assertSame($entitlement->id, (int) $credit->user_package_addon_id);

        $this->assertSame(1, Notification::query()->where('user_id', $user->id)
            ->where('type', 'package_addon_trial_started')->count());

        // Tapping the button again while the trial runs returns the same
        // entitlement instead of refusing or stacking a second one.
        $this->withToken($this->token($user))
            ->postJson(route('api.v1.package-addons.trial', $addon))
            ->assertCreated()
            ->assertJsonPath('data.id', $entitlement->id);

        $this->assertSame(1, UserPackageAddon::query()->where('user_id', $user->id)
            ->where('package_addon_id', $addon->id)->count());
    }

    public function test_the_trial_is_refused_without_a_live_plan(): void
    {
        $user = User::factory()->create();
        $plan = $this->plan();
        $addon = $this->addon(['plan_id' => $plan->id, 'trial_days' => 7]);

        // A voucher exists, but the plan has lapsed: the voucher cannot be spent
        // until the member renews.
        UserPackageAddonCredit::query()->create([
            'user_id' => $user->id,
            'package_addon_id' => $addon->id,
            'amount_minor' => 172,
            'currency' => 'USD',
            'trial_days' => 7,
            'status' => UserPackageAddonCredit::STATUS_AVAILABLE,
            'granted_at' => now(),
        ]);
        $this->subscription($user, $plan, ['ends_at' => now()->subDay()]);

        $this->withToken($this->token($user))
            ->postJson(route('api.v1.package-addons.trial', $addon))
            ->assertStatus(422);

        $this->assertSame(UserPackageAddonCredit::STATUS_AVAILABLE,
            UserPackageAddonCredit::query()->where('user_id', $user->id)->firstOrFail()->status);
        $this->assertSame(0, UserPackageAddon::query()->where('user_id', $user->id)->count());
    }

    public function test_a_member_without_a_voucher_is_told_how_trials_are_granted(): void
    {
        $user = User::factory()->create();
        $plan = $this->plan();
        $addon = $this->addon(['plan_id' => $plan->id, 'trial_days' => 7]);
        $this->subscription($user, $plan);

        try {
            app(RedeemPackageAddonTrialCredit::class)->handle($user, $addon);
            $this->fail('A member with no voucher should not be able to start a trial.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('granted once', $exception->errors()['trial'][0]);
        }
    }

    public function test_buying_the_add_on_clears_an_unused_voucher(): void
    {
        $this->travelTo(Carbon::parse('2026-12-07 09:00:00'));

        $user = User::factory()->create();
        $plan = $this->plan();
        $addon = $this->addon(['plan_id' => $plan->id, 'trial_days' => 7]);
        $this->subscription($user, $plan);
        $credit = UserPackageAddonCredit::query()->create([
            'user_id' => $user->id,
            'package_addon_id' => $addon->id,
            'amount_minor' => 172,
            'currency' => 'USD',
            'trial_days' => 7,
            'status' => UserPackageAddonCredit::STATUS_AVAILABLE,
            'granted_at' => now(),
        ]);

        $intent = PaymentIntent::query()->create([
            'user_id' => $user->id,
            'purpose' => 'package_addon',
            'source_type' => 'package_addon',
            'source_id' => $addon->id,
            'amount_minor' => 735,
            'currency' => 'USD',
            'provider' => 'wallet',
            'idempotency_key' => 'addon-'.Str::random(8),
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        $entitlement = app(ActivatePackageAddon::class)->handle($intent);

        $this->assertFalse((bool) $entitlement->is_trial);
        $this->assertSame(UserPackageAddonCredit::STATUS_CLEARED, $credit->fresh()->status);

        // Having bought it, the member is told the trial is gone rather than
        // being able to claim one on top of a paid term.
        try {
            app(RedeemPackageAddonTrialCredit::class)->handle($user, $addon->fresh());
            $this->fail('A cleared voucher must not be redeemable.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('purchased', $exception->errors()['trial'][0]);
        }
    }

    public function test_the_add_on_payload_carries_the_trial_state(): void
    {
        $user = User::factory()->create();
        $plan = $this->plan();
        $addon = $this->addon(['plan_id' => $plan->id, 'trial_days' => 7, 'price_minor' => 750, 'discount' => 2]);
        $subscription = $this->subscription($user, $plan);
        app(GrantPackageAddonTrialCredit::class)->handle($user, $plan, $subscription);

        $this->withToken($this->token($user))
            ->getJson('/api/v1/package-addons')
            ->assertOk()
            ->assertJsonPath('data.0.trial.offered', true)
            ->assertJsonPath('data.0.trial.days', 7)
            ->assertJsonPath('data.0.trial.credit_minor', 172)
            ->assertJsonPath('data.0.trial.available', true)
            ->assertJsonPath('data.0.trial.status', UserPackageAddonCredit::STATUS_AVAILABLE);

        app(RedeemPackageAddonTrialCredit::class)->handle($user, $addon);

        $this->withToken($this->token($user))
            ->getJson('/api/v1/package-addons')
            ->assertOk()
            ->assertJsonPath('data.0.trial.available', false)
            ->assertJsonPath('data.0.trial.status', UserPackageAddonCredit::STATUS_USED)
            ->assertJsonPath('data.0.active_entitlement.is_trial', true);
    }

    public function test_the_scheduler_warns_before_the_end_and_closes_lapsed_trials_once(): void
    {
        $this->travelTo(Carbon::parse('2026-12-07 09:00:00'));

        $user = User::factory()->create();
        $plan = $this->plan();
        $addon = $this->addon(['plan_id' => $plan->id, 'trial_days' => 7]);
        $this->subscription($user, $plan);

        $ending = $this->trial($user, $addon, now()->addDay());
        $lapsed = $this->trial($user, $addon, now()->subHour());
        $later = $this->trial($user, $addon, now()->addDays(5));

        $this->artisan('app:notify-package-addon-trials')->assertSuccessful();

        $this->assertSame(1, Notification::query()->where('user_id', $user->id)
            ->where('type', 'package_addon_trial_ending')->count());
        $this->assertSame(1, Notification::query()->where('user_id', $user->id)
            ->where('type', 'package_addon_trial_ended')->count());

        $this->assertSame('expired', $lapsed->fresh()->status);
        $this->assertSame('active', $ending->fresh()->status);
        $this->assertSame('active', $later->fresh()->status);

        // A second run an hour later adds nothing: every notice is keyed by the
        // entitlement it is about.
        $this->travel(1)->hours();
        $this->artisan('app:notify-package-addon-trials')->assertSuccessful();

        $this->assertSame(1, Notification::query()->where('user_id', $user->id)
            ->where('type', 'package_addon_trial_ending')->count());
        $this->assertSame(1, Notification::query()->where('user_id', $user->id)
            ->where('type', 'package_addon_trial_ended')->count());
    }

    public function test_a_lapsed_trial_is_named_in_the_rejection_sentence(): void
    {
        $addon = $this->addon(['name' => 'Playstore']);
        $entitlement = new UserPackageAddon([
            'is_trial' => true,
            'ends_at' => Carbon::parse('2026-12-17 09:00:00'),
        ]);

        $reason = PackageAddonTrial::lapsedRejection($addon, $entitlement);

        $this->assertStringContainsString('Your free Playstore proxy trial ended on 2026-12-17', $reason);
        $this->assertStringContainsString('Buy or renew the proxy', $reason);
    }

    private function token(User $user): string
    {
        return $user->createToken('addon-trial-test')->plainTextToken;
    }

    private function plan(array $overrides = []): SubscriptionPlan
    {
        static $counter = 0;
        $counter++;

        return SubscriptionPlan::query()->create(array_merge([
            'plan_key' => 'trial-plan-'.$counter.'-'.Str::lower(Str::random(5)),
            'product_type' => 'marketplace_access',
            'name' => 'Trial plan '.$counter,
            'billing_interval' => 'monthly',
            'duration_count' => 1,
            'price_minor' => 150000,
            'currency' => 'USD',
            'addons' => true,
            'is_active' => true,
        ], $overrides));
    }

    private function addon(array $overrides = []): PackageAddon
    {
        static $counter = 0;
        $counter++;

        $planId = $overrides['plan_id'] ?? $this->plan()->id;
        unset($overrides['plan_id']);

        return PackageAddon::query()->create(array_merge([
            'subscription_plan_id' => $planId,
            'addon_key' => 'proxy-'.$counter.'-'.Str::lower(Str::random(5)),
            'name' => 'Proxy add-on '.$counter,
            'price_minor' => 500,
            'discount' => 0,
            'currency' => 'USD',
            'billing_interval' => 'monthly',
            'duration_count' => 1,
            'trial_days' => 7,
            'is_active' => true,
        ], $overrides));
    }

    private function subscription(User $user, SubscriptionPlan $plan, array $overrides = []): UserSubscription
    {
        return UserSubscription::query()->create(array_merge([
            'user_id' => $user->id,
            'subscription_plan_id' => $plan->id,
            'product_type' => 'marketplace_access',
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
            'plan_snapshot' => [],
        ], $overrides));
    }

    /** A trial entitlement that is already running (or already over). */
    private function trial(User $user, PackageAddon $addon, Carbon $endsAt): UserPackageAddon
    {
        return UserPackageAddon::query()->create([
            'user_id' => $user->id,
            'package_addon_id' => $addon->id,
            'status' => 'active',
            'is_trial' => true,
            'price_minor' => 0,
            'currency' => 'USD',
            'starts_at' => $endsAt->copy()->subDays(7),
            'ends_at' => $endsAt,
        ]);
    }
}
