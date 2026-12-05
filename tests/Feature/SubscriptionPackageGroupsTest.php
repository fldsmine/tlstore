<?php

namespace Tests\Feature;

use Database\Seeders\SubscriptionPlanSeeder;
use App\Application\Actions\Marketplace\ListingEligibility;
use App\Enums\SubscriptionPlanStatus;
use App\Models\PaymentIntent;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\UserSubscription;
use App\Application\Actions\Subscriptions\PurchaseSubscription;
use Illuminate\Support\Facades\DB;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SubscriptionPackageGroupsTest extends TestCase
{
    use RefreshDatabase;

    public function test_subscription_catalog_returns_the_three_groups_and_their_packages(): void
    {
        $this->seed(SubscriptionPlanSeeder::class);

        $response = $this->getJson('/api/v1/subscription-plans');

        $response->assertOk()->assertJsonCount(3, 'groups');
        $groups = collect($response->json('groups'))->keyBy('group_key');
        $this->assertSame(['Lite', 'Premium', 'Gold'], collect($groups['group_a']['plans'])->pluck('name')->all());
        $this->assertSame(['Playstore review', 'Samsung store'], collect($groups['group_b']['plans'])->pluck('name')->all());
        $this->assertSame(['Apple store'], collect($groups['group_c']['plans'])->pluck('name')->all());
    }

    public function test_seeded_packages_match_task_store_and_withdrawal_rules(): void
    {
        $this->seed(SubscriptionPlanSeeder::class);

        $plans = \App\Models\SubscriptionPlan::query()->with('group')->get()->keyBy('plan_key');
        foreach (['market-lite', 'market-premium', 'market-gold'] as $key) {
            $this->assertSame('group_a', $plans[$key]->group->group_key);
            $this->assertSame(0, $plans[$key]->max_review_tasks);
            $this->assertSame(['Monthly 28th'], $plans[$key]->withdrawal_days);
            $this->assertArrayNotHasKey('global_listing_access', $plans[$key]->getAttributes());
        }

        $this->assertSame(600000, $plans['market-lite']->minimum_withdrawal_minor);
        $this->assertSame(1150000, $plans['market-premium']->minimum_withdrawal_minor);
        $this->assertSame(1850000, $plans['market-gold']->minimum_withdrawal_minor);
        foreach (['market-lite', 'market-premium', 'market-gold'] as $key) {
            $this->assertNull($plans[$key]->task_reward_minor);
            $this->assertNull($plans[$key]->daily_task_limit);
            $this->assertNotNull($plans[$key]->daily_revenue_minor);
            $this->assertArrayNotHasKey('task_reward', $plans[$key]->features);
        }

        $this->assertSame('Google Play', $plans['review-google-play-4m']->eligible_app_store);
        $this->assertSame('Samsung Galaxy Store', $plans['review-samsung-store-4m']->eligible_app_store);
        $this->assertSame('Apple App Store', $plans['review-apple-store-4m']->eligible_app_store);
        $this->assertNull($plans['review-apple-store-4m']->eligible_app_category);
        $this->assertSame(0, $plans['review-google-play-4m']->max_ad_shares);
    }

    public function test_a_sold_out_package_is_still_listed_but_cannot_be_purchased(): void
    {
        $this->seed(SubscriptionPlanSeeder::class);

        $plan = SubscriptionPlan::query()->where('plan_key', 'market-gold')->firstOrFail();
        $plan->forceFill(['status' => SubscriptionPlanStatus::SoldOut])->save();

        // The catalog keeps advertising the package — the app paints the
        // sold-out tag and tells the member to pick another one — so it must
        // not disappear from the payload.
        $listed = collect($this->getJson('/api/v1/subscription-plans')->assertOk()->json('data'))
            ->firstWhere('id', $plan->id);
        $this->assertNotNull($listed);
        $this->assertSame('sold_out', $listed['status']);

        $user = User::query()->create([
            'full_name' => 'Sold Out Package User',
            'username' => 'sold-out-package-user',
            'email' => 'sold-out-package@example.test',
            'country_code' => null,
            'preferred_currency' => 'NGN',
            'wallet_currency' => 'NGN',
            'role' => 'reviewer',
            'status' => 'active',
        ]);
        DB::table('wallets')->insert([
            'user_id' => $user->id,
            'wallet_type' => 'topup_fund',
            'currency' => 'NGN',
            'balance_minor' => 20000000,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Paying from top-up funds is refused before anything is debited.
        try {
            app(PurchaseSubscription::class)->handle($user, $plan, 'sold-out-wallet-purchase');
            $this->fail('A sold-out package must not be purchasable with wallet funds.');
        } catch (ValidationException $error) {
            $this->assertSame(
                'This package is sold out and cannot be purchased. Please choose another package.',
                $error->errors()['subscription_plan_id'][0] ?? null,
            );
        }

        // The card checkout refuses it too, before a payment intent exists.
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/subscriptions/checkout', [
                'subscription_plan_id' => $plan->id,
                'gateway' => 'paystack',
                'currency' => 'NGN',
                'idempotency_key' => 'sold-out-gateway-checkout',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'subscription_plan_sold_out')
            ->assertJsonPath('message', 'This package is sold out and cannot be purchased. Please choose another package.');

        $this->assertSame(0, UserSubscription::query()->where('user_id', $user->id)->count());
        $this->assertSame(0, PaymentIntent::query()->count());
        $this->assertSame(20000000, (int) DB::table('wallets')->where('user_id', $user->id)->value('balance_minor'));

        // A limited package only warns the buyer: it still sells.
        $plan->forceFill(['status' => SubscriptionPlanStatus::Limited])->save();

        $subscription = app(PurchaseSubscription::class)->handle($user, $plan, 'limited-wallet-purchase');
        $this->assertSame('active', $subscription->status->value);
        $this->assertSame($plan->id, $subscription->subscription_plan_id);
        $this->assertDatabaseHas('user_subscriptions', [
            'user_id' => $user->id,
            'subscription_plan_id' => $plan->id,
            'status' => 'active',
        ]);
    }

    public function test_user_can_keep_packages_active_across_groups_and_switch_within_a_group(): void
    {
        $this->seed(SubscriptionPlanSeeder::class);
        $user = User::query()->create([
            'full_name' => 'Switching Package User',
            'username' => 'switching-package-user',
            'email' => 'switching-package@example.test',
            'country_code' => null,
            'preferred_currency' => 'NGN',
            'wallet_currency' => 'NGN',
            'role' => 'reviewer',
            'status' => 'active',
        ]);
        DB::table('wallets')->insert([
            'user_id' => $user->id,
            'wallet_type' => 'topup_fund',
            'currency' => 'NGN',
            'balance_minor' => 20000000,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $plans = SubscriptionPlan::query()->with('group')->orderBy('price_minor')->get();
        $purchasedGroups = [];
        foreach ($plans as $plan) {
            $subscription = app(PurchaseSubscription::class)->handle(
                $user,
                $plan,
                'switch-'.str_replace('_', '-', $plan->group->group_key).'-'.$plan->plan_key,
            );
            $this->assertSame('active', $subscription->status->value);
            $this->assertSame('marketplace_access', $subscription->product_type->value);
            $this->assertSame($plan->id, $subscription->subscription_plan_id);
            $purchasedGroups[] = $plan->group->group_key;
        }

        $this->assertSame(['group_a', 'group_a', 'group_a', 'group_b', 'group_b', 'group_c'], $purchasedGroups);
        $activeSubscriptions = UserSubscription::query()
            ->where('user_id', $user->id)
            ->where('product_type', 'marketplace_access')
            ->where('status', 'active')
            ->with('plan.group')
            ->get();
        $this->assertCount(3, $activeSubscriptions);
        $this->assertSame(['group_a', 'group_b', 'group_c'], $activeSubscriptions
            ->pluck('plan.group.group_key')->sort()->values()->all());

        $user->forceFill(['subscription_questionnaire_completed_groups' => ['group_b', 'group_c']])->save();
        $eligibility = app(ListingEligibility::class);
        $this->assertSame('eligible', $eligibility->taskAccessStatus($user, null, taskType: 'ad'));
        $this->assertSame('eligible', $eligibility->taskAccessStatus($user, null, 'Apple App Store', 'Finance', 'review'));

        $lite = SubscriptionPlan::query()->where('plan_key', 'market-lite')->firstOrFail();
        $replacement = app(PurchaseSubscription::class)->handle($user, $lite, 'switch-back-to-lite');
        $this->assertSame('active', $replacement->status->value);
        $this->assertSame(3, UserSubscription::query()
            ->where('user_id', $user->id)
            ->where('product_type', 'marketplace_access')
            ->where('status', 'active')
            ->count());
        $this->assertDatabaseHas('user_subscriptions', [
            'user_id' => $user->id,
            'subscription_plan_id' => SubscriptionPlan::query()->where('plan_key', 'review-samsung-store-4m')->value('id'),
            'status' => 'active',
        ]);
    }

    public function test_active_package_restricts_task_types_and_store_scope(): void
    {
        $this->seed(SubscriptionPlanSeeder::class);
        $user = User::query()->create([
            'full_name' => 'Package Test User',
            'username' => 'package-test-user',
            'email' => 'package-test@example.test',
            'country_code' => null,
            'preferred_currency' => 'USD',
            'wallet_currency' => 'USD',
            'role' => 'reviewer',
            'status' => 'active',
        ]);
        $lite = SubscriptionPlan::query()->where('plan_key', 'market-lite')->firstOrFail();
        UserSubscription::query()->create([
            'user_id' => $user->id,
            'subscription_plan_id' => $lite->id,
            'product_type' => 'marketplace_access',
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
            'plan_snapshot' => [],
        ]);

        $eligibility = app(ListingEligibility::class);
        $this->assertSame('eligible', $eligibility->taskAccessStatus($user, null, taskType: 'ad'));
        $this->assertSame('review_package_required', $eligibility->taskAccessStatus($user, null, 'Google Play', null, 'review'));

        $reviewer = User::query()->create([
            'full_name' => 'Review Package User',
            'username' => 'review-package-user',
            'email' => 'review-package@example.test',
            'country_code' => null,
            'preferred_currency' => 'NGN',
            'wallet_currency' => 'NGN',
            'subscription_questionnaire_completed_groups' => ['group_b'],
            'role' => 'reviewer',
            'status' => 'active',
        ]);
        $playStore = SubscriptionPlan::query()->where('plan_key', 'review-google-play-4m')->firstOrFail();
        UserSubscription::query()->create([
            'user_id' => $reviewer->id,
            'subscription_plan_id' => $playStore->id,
            'product_type' => 'marketplace_access',
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonths(4),
            'plan_snapshot' => [],
        ]);

        $this->assertTrue($eligibility->appAllowed($reviewer, null, 'Google Play', 'Finance'));
        $this->assertFalse($eligibility->appAllowed($reviewer, null, 'Samsung Galaxy Store', 'Finance'));
        $this->assertSame('share_package_required', $eligibility->taskAccessStatus($reviewer, null, taskType: 'ad'));
    }

    public function test_user_with_android_and_apple_packages_can_see_and_claim_both_store_tasks(): void
    {
        $this->seed(\Database\Seeders\DatabaseSeeder::class);
        $user = User::query()->create([
            'full_name' => 'Dual Store Reviewer',
            'username' => 'dual-store-reviewer',
            'email' => 'dual-store-reviewer@example.test',
            'country_code' => null,
            'preferred_currency' => 'USD',
            'wallet_currency' => 'USD',
            'role' => 'reviewer',
            'status' => 'active',
            'subscription_questionnaire_completed_groups' => ['group_b', 'group_c'],
        ]);
        $plans = SubscriptionPlan::query()->whereIn('plan_key', [
            'review-google-play-4m',
            'review-apple-store-4m',
        ])->get()->keyBy('plan_key');
        foreach ($plans as $plan) {
            UserSubscription::query()->create([
                'user_id' => $user->id,
                'subscription_plan_id' => $plan->id,
                'product_type' => 'marketplace_access',
                'status' => 'active',
                'starts_at' => now()->subDay(),
                'ends_at' => now()->addMonths(4),
                'plan_snapshot' => [],
            ]);
        }
        $token = $user->createToken('dual-store-review-test')->plainTextToken;

        $listings = $this->withToken($token)->getJson('/api/v1/listings/apps?per_page=50');
        $listings->assertOk();
        $listedStores = collect($listings->json('data'))
            ->filter(fn (array $campaign): bool => $campaign['task_access_status'] === 'eligible')
            ->pluck('app.store')->unique()->sort()->values()->all();
        $this->assertContains('Google Play', $listedStores);
        $this->assertContains('Apple App Store', $listedStores);
        $this->assertNotContains('Samsung Galaxy Store', $listedStores);

        $dailyTasks = $this->withToken($token)->getJson('/api/v1/me/daily-tasks/apps');
        $dailyTasks->assertOk();
        $dailyStores = collect($dailyTasks->json('data'))->pluck('app.store')->unique()->all();
        $this->assertContains('Google Play', $dailyStores);
        $this->assertContains('Apple App Store', $dailyStores);

        foreach (['Google Play', 'Apple App Store'] as $store) {
            $campaign = \App\Models\AppReviewCampaign::query()
                ->where('status', 'active')
                ->whereHas('app', fn ($query) => $query->where('store', $store))
                ->firstOrFail();
            $this->withToken($token)->postJson('/api/v1/review-campaigns/'.$campaign->id.'/claim', [
                'idempotency_key' => 'dual-store-claim-'.strtolower(str_replace(' ', '-', $store)),
            ])->assertCreated();
        }

        $myTasks = $this->withToken($token)->getJson('/api/v1/me/review-tasks');
        $myTasks->assertOk()->assertJsonCount(2, 'data.data');
        $this->assertSame(
            ['reserved', 'reserved'],
            collect($myTasks->json('data.data'))->pluck('status')->sort()->values()->all(),
        );
    }
}
