<?php

namespace Tests\Feature;

use App\Enums\SubscriptionPlanStatus;
use App\Models\Ad;
use App\Models\Admin;
use App\Models\App as StoreApp;
use App\Models\AppVersion;
use App\Models\AuditLog;
use App\Models\PackageAddon;
use App\Models\ReviewQuestion;
use App\Models\ReviewTemplate;
use App\Models\ReviewTemplateVersion;
use App\Models\ReviewTemplateVersionQuestion;
use App\Models\SubscriptionPlan;
use App\Models\UserRankLevel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Admin console → the dedicated module screens that replaced the generic
 * `/admin/modules/{module}` CRUD: the marketplace catalog (apps, ads), packages
 * (plans, add-ons, ranking levels) and platform content (question templates,
 * the question bank, app releases).
 */
class AdminModuleConsoleTest extends TestCase
{
    use RefreshDatabase;

    private const RESOURCES = [
        'apps', 'ads', 'sponsored-tasks', 'sponsored-submissions', 'subscription-plans',
        'package-addons', 'review-templates', 'review-questions', 'app-versions', 'rank-levels',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // users.country_code is a foreign key to countries.code.
        \App\Models\Country::query()->firstOrCreate(['code' => 'NG'], [
            'name' => 'Nigeria',
            'default_currency' => 'NGN',
            'is_available' => true,
        ]);
    }

    public function test_the_consoles_require_an_admin_session(): void
    {
        foreach (self::RESOURCES as $resource) {
            $this->get(route('admin.console.index', $resource))->assertRedirect(route('admin.login'));
            $this->getJson(route('admin.console.data', $resource))->assertRedirect(route('admin.login'));
        }
    }

    public function test_only_super_admin_admin_and_content_admin_roles_may_open_them(): void
    {
        foreach (['super_admin', 'admin', 'content_admin'] as $role) {
            $this->actingAs($this->admin($role), 'admin')
                ->get(route('admin.console.index', 'apps'))
                ->assertOk();
        }

        foreach (['moderator', 'finance'] as $role) {
            $this->actingAs($this->admin($role), 'admin')
                ->get(route('admin.console.index', 'apps'))
                ->assertForbidden();

            $this->actingAs($this->admin($role), 'admin')
                ->getJson(route('admin.console.data', 'ads'))
                ->assertForbidden();
        }
    }

    public function test_the_legacy_module_urls_forward_to_the_new_consoles(): void
    {
        $app = $this->app_();

        foreach (self::RESOURCES as $resource) {
            $this->actingAs($this->admin('super_admin'), 'admin')
                ->get('/admin/modules/'.$resource)
                ->assertRedirect(route('admin.console.index', $resource));
        }

        // The generic editor stays reachable for uploads and JSON-only fields.
        $this->actingAs($this->admin('super_admin'), 'admin')
            ->get('/admin/modules/apps/'.$app->id.'/edit')
            ->assertOk();

        // Modules without a console still use the generic CRUD screen.
        $this->actingAs($this->admin('super_admin'), 'admin')
            ->get('/admin/modules/faqs')
            ->assertOk();
    }

    public function test_each_console_renders_its_shell(): void
    {
        $admin = $this->admin('super_admin');

        foreach (self::RESOURCES as $resource) {
            $this->actingAs($admin, 'admin')
                ->get(route('admin.console.index', $resource))
                ->assertOk()
                ->assertSee('window.TL_CONSOLE', false)
                ->assertSee('vendor/jquery/jquery-3.7.1.min.js', false)
                ->assertSee('js/admin/consoles.js', false);
        }

        $this->actingAs($admin, 'admin')
            ->get(route('admin.console.index', 'nope'))
            ->assertNotFound();
    }

    public function test_the_apps_endpoint_returns_cards_stats_and_applies_filters(): void
    {
        $this->app_(['name' => 'WhatsApp Messenger', 'store' => 'Google Play', 'featured' => true]);
        $this->app_(['name' => 'Threads', 'store' => 'Apple App Store', 'featured' => false]);

        $this->actingAs($this->admin('content_admin'), 'admin')
            ->getJson(route('admin.console.data', 'apps'))
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('items.0.title', 'Threads')
            ->assertJsonStructure([
                'items' => [['id', 'title', 'subtitle', 'badge' => ['label', 'tone'], 'facts', 'toggles', 'values']],
                'meta' => ['current_page', 'last_page', 'per_page', 'total', 'from', 'to'],
                'stats' => [['label', 'value', 'icon']],
                'filters' => ['q', 'sort'],
            ]);

        $this->actingAs($this->admin('content_admin'), 'admin')
            ->getJson(route('admin.console.data', 'apps').'?q=whatsapp')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('items.0.title', 'WhatsApp Messenger');

        $this->actingAs($this->admin('content_admin'), 'admin')
            ->getJson(route('admin.console.data', 'apps').'?store='.urlencode('Apple App Store'))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('items.0.title', 'Threads');

        $this->actingAs($this->admin('content_admin'), 'admin')
            ->getJson(route('admin.console.data', 'apps').'?featured=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('items.0.title', 'WhatsApp Messenger');

        // Unknown filter values are ignored rather than trusted.
        $this->actingAs($this->admin('content_admin'), 'admin')
            ->getJson(route('admin.console.data', 'apps').'?store=Nowhere&sort=bogus')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('filters.store', '')
            ->assertJsonPath('filters.sort', 'newest');
    }

    public function test_the_apps_endpoint_paginates_and_can_lookup_a_focused_record(): void
    {
        $apps = [];
        for ($index = 0; $index < 15; $index++) {
            $apps[] = $this->app_(['name' => 'Listing '.$index]);
        }

        $admin = $this->admin('admin');

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.console.data', 'apps'))
            ->assertOk()
            ->assertJsonPath('meta.per_page', 12)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonCount(12, 'items');

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.console.data', 'apps').'?page=2&per_page=48')
            ->assertOk()
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.per_page', 48);

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.console.data', 'apps').'?focus='.$apps[0]->id)
            ->assertOk()
            ->assertJsonPath('focus.id', $apps[0]->id)
            ->assertJsonPath('focus.values.name', 'Listing 0');
    }

    public function test_a_plan_can_be_created_updated_and_toggled_over_json(): void
    {
        $admin = $this->admin('super_admin');

        $payload = [
            'name' => 'Marketplace Pro',
            'plan_key' => 'marketplace-pro',
            'product_type' => 'marketplace_access',
            'billing_interval' => 'monthly',
            'duration_count' => 1,
            'price_minor' => 500000,
            'currency' => 'NGN',
            'is_active' => true,
            'is_special' => false,
            'addons' => false,
        ];

        $response = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.store', 'subscription-plans'), $payload)
            ->assertCreated()
            ->assertJsonPath('row.title', 'Marketplace Pro');

        $plan = SubscriptionPlan::query()->where('plan_key', 'marketplace-pro')->firstOrFail();

        $this->assertSame(500000, (int) $plan->price_minor);
        $this->assertSame(1, AuditLog::query()->where('action', 'console.subscription-plans.created')->count());

        $this->actingAs($admin, 'admin')
            ->patchJson(route('admin.console.update', ['subscription-plans', $plan->id]), array_merge($payload, [
                'name' => 'Marketplace Pro Max',
                'price_minor' => 750000,
                'max_review_tasks' => 25,
            ]))
            ->assertOk()
            ->assertJsonPath('row.title', 'Marketplace Pro Max');

        $plan->refresh();
        $this->assertSame('Marketplace Pro Max', $plan->name);
        $this->assertSame(750000, (int) $plan->price_minor);
        $this->assertSame(25, (int) $plan->max_review_tasks);
        $this->assertSame(1, AuditLog::query()->where('action', 'console.subscription-plans.updated')->count());
        $this->assertSame($plan->id, $response->json('row.id'));

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.toggle', ['subscription-plans', $plan->id]), [
                'attribute' => 'is_active',
                'value' => false,
            ])
            ->assertOk()
            ->assertJsonPath('row.badge.label', 'Inactive');

        $this->assertFalse((bool) $plan->refresh()->is_active);
        $this->assertSame(1, AuditLog::query()->where('action', 'console.subscription-plans.toggled')->count());
    }

    public function test_plans_store_withdrawal_days_and_referral_rates_by_generation(): void
    {
        $admin = $this->admin('super_admin');

        $base = [
            'plan_key' => 'tiered-plan',
            'name' => 'Tiered plan',
            'product_type' => 'marketplace_access',
            'billing_interval' => 'monthly',
            'duration_count' => 1,
            'price_minor' => 400000,
            'currency' => 'NGN',
            'is_active' => true,
            'is_special' => false,
            'addons' => false,
        ];

        // Same payload the drawer posts: weekday names and one value per level.
        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.store', 'subscription-plans'), $base + [
                'withdrawal_days' => ['Thursday', 'monday', 'Monday'],
                'subscription_referral_tiers' => ['1' => '12.5', '2' => '4', '3' => '1'],
                'task_referral_tiers' => ['1' => '10', '2' => '', '3' => '2'],
            ])
            ->assertCreated();

        $plan = SubscriptionPlan::query()->where('plan_key', 'tiered-plan')->firstOrFail();

        // Weekdays are canonicalised, de-duplicated and stored in week order.
        $this->assertSame(['Monday', 'Thursday'], $plan->withdrawal_days);

        // Levels are floats and the legacy single-rate column follows level 1.
        $this->assertSame(12.5, (float) $plan->subscription_referral_tiers[1]);
        $this->assertSame(4.0, (float) $plan->subscription_referral_tiers[2]);
        $this->assertSame(1.0, (float) $plan->subscription_referral_tiers[3]);
        $this->assertSame(12.5, (float) $plan->subscription_referral_percent);

        // A blank level keeps its default instead of dropping to zero.
        $this->assertSame(10.0, (float) $plan->task_referral_tiers[1]);
        $this->assertSame(5.0, (float) $plan->task_referral_tiers[2]);
        $this->assertSame(2.0, (float) $plan->task_referral_tiers[3]);
        $this->assertSame(10.0, (float) $plan->task_referral_percent);

        // The card summarises the schedule and the level-1 referral rates.
        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.console.data', 'subscription-plans'))
            ->assertOk()
            ->assertJsonPath('items.0.facts.4.label', 'Payout days')
            ->assertJsonPath('items.0.facts.4.value', 'Monday, Thursday')
            ->assertJsonPath('items.0.facts.5.label', 'Referral L1')
            ->assertJsonPath('items.0.facts.5.value', '12.5% / 10%');

        // The drawer reads them back in the shapes it renders.
        $values = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.console.data', 'subscription-plans'))
            ->assertOk()
            ->json('items.0.values');

        $this->assertSame(['Monday', 'Thursday'], $values['withdrawal_days']);
        $this->assertSame(12.5, (float) $values['subscription_referral_tiers'][1]);
        $this->assertSame(2.0, (float) $values['task_referral_tiers'][3]);
    }

    public function test_any_day_collapses_the_withdrawal_schedule_and_bad_rates_are_rejected(): void
    {
        $admin = $this->admin('super_admin');

        $base = [
            'plan_key' => 'daily-plan',
            'name' => 'Daily plan',
            'product_type' => 'marketplace_access',
            'billing_interval' => 'monthly',
            'duration_count' => 1,
            'price_minor' => 250000,
            'currency' => 'NGN',
        ];

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.store', 'subscription-plans'), $base + [
                'withdrawal_days' => ['daily', 'Monday'],
                'subscription_referral_tiers' => ['1' => '10', '2' => '4', '3' => '1'],
            ])
            ->assertCreated();

        $plan = SubscriptionPlan::query()->where('plan_key', 'daily-plan')->firstOrFail();
        $this->assertSame(['daily'], $plan->withdrawal_days);
        // An omitted schedule column keeps the definition defaults.
        $this->assertSame(5.0, (float) $plan->task_referral_tiers[2]);

        // Schedules written through the API keep their custom tokens.
        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.store', 'subscription-plans'), array_merge($base, [
                'plan_key' => 'monthly-plan',
                'withdrawal_days' => ['monthly 28th', 'Wednesday'],
            ]))
            ->assertCreated();

        $this->assertSame(
            ['Wednesday', 'monthly 28th'],
            SubscriptionPlan::query()->where('plan_key', 'monthly-plan')->firstOrFail()->withdrawal_days,
        );

        // Percentages outside 0–100 fail on the level that is wrong.
        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.store', 'subscription-plans'), array_merge($base, [
                'plan_key' => 'too-much',
                'subscription_referral_tiers' => ['1' => '150', '2' => '4', '3' => '1'],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['subscription_referral_tiers.1']);

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.store', 'subscription-plans'), array_merge($base, [
                'plan_key' => 'not-a-number',
                'task_referral_tiers' => ['1' => 'ten', '2' => '5', '3' => '2'],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['task_referral_tiers.1']);
    }

    public function test_editing_a_plan_leaves_untouched_schedules_alone(): void
    {
        $plan = $this->plan();
        $plan->withdrawal_days = ['Tuesday'];
        $plan->subscription_referral_tiers = ['1' => 30, '2' => 10, '3' => 5];
        $plan->save();

        $payload = [
            'name' => 'Renamed plan',
            'plan_key' => $plan->plan_key,
            'product_type' => 'marketplace_access',
            'billing_interval' => 'monthly',
            'duration_count' => 1,
            'price_minor' => 150000,
            'currency' => 'NGN',
        ];

        // A save that does not mention the schedules keeps them.
        $this->actingAs($this->admin('super_admin'), 'admin')
            ->patchJson(route('admin.console.update', ['subscription-plans', $plan->id]), $payload)
            ->assertOk();

        $plan->refresh();
        $this->assertSame('Renamed plan', $plan->name);
        $this->assertSame(['Tuesday'], $plan->withdrawal_days);
        $this->assertSame(30.0, (float) $plan->subscription_referral_tiers[1]);

        // Clearing the day picker stores null, which WithdrawalSchedule reads as
        // "any day".
        $this->actingAs($this->admin('super_admin'), 'admin')
            ->patchJson(route('admin.console.update', ['subscription-plans', $plan->id]), array_merge($payload, ['withdrawal_days' => []]))
            ->assertOk();

        $this->assertNull($plan->refresh()->withdrawal_days);
    }

    public function test_an_addon_with_entitlements_is_not_deleted(): void
    {
        $plan = $this->plan();
        $addon = PackageAddon::query()->create([
            'subscription_plan_id' => $plan->id,
            'addon_key' => 'proxy-'.Str::lower(Str::random(5)),
            'name' => 'Proxy add-on',
            'price_minor' => 500,
            'currency' => 'USD',
            'billing_interval' => 'monthly',
            'duration_count' => 1,
            'is_active' => true,
        ]);

        $user = \App\Models\User::factory()->create();
        \Illuminate\Support\Facades\DB::table('user_package_addons')->insert([
            'user_id' => $user->id,
            'package_addon_id' => $addon->id,
            'status' => 'active',
            'price_minor' => 500,
            'currency' => 'USD',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($this->admin('super_admin'), 'admin')
            ->deleteJson(route('admin.console.destroy', ['package-addons', $addon->id]))
            ->assertStatus(409)
            ->assertJsonPath('message', 'This add-on has recorded entitlements. Disable it instead — deleting it would break purchased access.');

        $this->assertNotNull($addon->fresh());
        $this->assertSame(0, AuditLog::query()->where('action', 'console.package-addons.deleted')->count());
    }

    public function test_an_addon_can_be_created_and_deleted(): void
    {
        $plan = $this->plan();
        $admin = $this->admin('content_admin');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.store', 'package-addons'), [
                'name' => 'Playstore proxy',
                'addon_key' => 'playstore',
                'subscription_plan_id' => $plan->id,
                'price_minor' => 1024,
                'currency' => 'USD',
                'billing_interval' => 'monthly',
                'duration_count' => 1,
                'discount' => 0,
                'is_active' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('row.title', 'Playstore proxy');

        $addon = PackageAddon::query()->where('addon_key', 'playstore')->firstOrFail();

        $this->actingAs($admin, 'admin')
            ->deleteJson(route('admin.console.destroy', ['package-addons', $addon->id]))
            ->assertOk();

        $this->assertNull(PackageAddon::query()->find($addon->id));
        $this->assertSame(1, AuditLog::query()->where('action', 'console.package-addons.deleted')->count());
    }

    public function test_ads_can_be_toggled_and_soft_deleted_but_apps_cannot_be_deleted(): void
    {
        $ad = $this->ad();
        $app = $this->app_();
        $admin = $this->admin('admin');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.toggle', ['ads', $ad->id]), ['attribute' => 'featured', 'value' => true])
            ->assertOk()
            ->assertJsonPath('row.toggles.0.on', true);

        $this->assertTrue((bool) $ad->refresh()->featured);

        $this->actingAs($admin, 'admin')
            ->deleteJson(route('admin.console.destroy', ['ads', $ad->id]))
            ->assertOk();

        $this->assertSoftDeleted('ads', ['id' => $ad->id]);

        $this->actingAs($admin, 'admin')
            ->deleteJson(route('admin.console.destroy', ['apps', $app->id]))
            ->assertForbidden();

        $this->assertNotNull($app->fresh());
    }

    public function test_the_ads_editor_saves_the_instruction_guide_toggle(): void
    {
        $fields = collect(\App\Features\Admin\Support\ModuleConsoles::get('ads')['fields'])->keyBy('name');
        $this->assertSame('toggle', $fields['use_info']['type'], 'The ads editor must expose use_info as a switch.');

        $ad = $this->ad();
        $admin = $this->admin('admin');

        $this->actingAs($admin, 'admin')
            ->patchJson(route('admin.console.update', ['ads', $ad->id]), [
                'campaign_key' => $ad->campaign_key,
                'title' => $ad->title,
                'type' => $ad->type,
                'description' => "Open the link and share it with five friends.\nReply to this post when done.",
                'use_info' => true,
                'paid_amount' => 5000,
                'share_reward' => 25,
                'currency' => 'USD',
                'status' => 'active',
            ])
            ->assertOk()
            ->assertJsonPath('row.values.use_info', true);

        $this->assertTrue((bool) $ad->refresh()->use_info);

        $this->actingAs($admin, 'admin')
            ->patchJson(route('admin.console.update', ['ads', $ad->id]), [
                'campaign_key' => $ad->campaign_key,
                'title' => $ad->title,
                'type' => $ad->type,
                'description' => 'Share to five friends.',
                'use_info' => false,
                'paid_amount' => 5000,
                'share_reward' => 25,
                'currency' => 'USD',
                'status' => 'active',
            ])
            ->assertOk()
            ->assertJsonPath('row.values.use_info', false);

        $this->assertFalse((bool) $ad->refresh()->use_info);
    }

    public function test_invalid_and_unknown_switches_are_rejected(): void
    {
        $admin = $this->admin('super_admin');
        $app = $this->app_();

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.store', 'apps'), ['name' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'short_code', 'developer', 'category', 'store', 'description']);

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.toggle', ['apps', $app->id]), ['attribute' => 'password', 'value' => true])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['attribute']);

        $this->actingAs($admin, 'admin')
            ->patchJson(route('admin.console.update', ['ads', 999999]), [
                'title' => 'Ghost',
                'campaign_key' => 'ghost',
                'type' => 'others',
                'paid_amount' => 10,
                'share_reward' => 1,
                'currency' => 'USD',
                'status' => 'draft',
            ])
            ->assertNotFound();
    }

    public function test_app_version_statuses_are_derived_and_filterable(): void
    {
        $this->release(['version_name' => '1.4.0', 'build_number' => 104, 'published_at' => now()->subDay()]);
        $this->release(['version_name' => '1.5.0', 'build_number' => 105, 'published_at' => now()->addWeek()]);
        $this->release(['version_name' => '1.6.0', 'build_number' => 106, 'published_at' => null]);
        $this->release(['version_name' => '1.3.0', 'build_number' => 103, 'is_active' => false, 'published_at' => now()->subWeek()]);

        $admin = $this->admin('super_admin');
        $base = route('admin.console.data', 'app-versions');

        $this->actingAs($admin, 'admin')->getJson($base)
            ->assertOk()
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('items.0.title', 'v1.6.0 · Android');

        foreach (['live' => '1.4.0', 'scheduled' => '1.5.0', 'draft' => '1.6.0', 'inactive' => '1.3.0'] as $status => $version) {
            $response = $this->actingAs($admin, 'admin')->getJson($base.'?status='.$status)->assertOk();

            $this->assertSame(1, $response->json('meta.total'), $status.' filter');
            $this->assertStringContainsString($version, (string) $response->json('items.0.title'));
            $this->assertSame(ucfirst($status), $response->json('items.0.badge.label'));
        }

        $this->actingAs($admin, 'admin')->getJson($base.'?platform=ios')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
    }

    public function test_a_release_can_be_created_updated_deleted_and_rejects_duplicate_builds(): void
    {
        $admin = $this->admin('super_admin');

        $payload = [
            'platform' => 'android',
            'version_name' => '1.4.0',
            'build_number' => 104,
            'minimum_supported_build' => 0,
            'title' => 'Performance fixes',
            'is_active' => true,
            'force_update' => false,
        ];

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.store', 'app-versions'), $payload)
            ->assertCreated()
            ->assertJsonPath('row.title', 'v1.4.0 · Android')
            ->assertJsonPath('row.badge.label', 'Draft');

        $release = AppVersion::query()->where('build_number', 104)->firstOrFail();

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.store', 'app-versions'), $payload)
            ->assertStatus(422)
            ->assertJsonPath('message', 'That key, level or build number is already in use. Pick a different value.');

        $this->actingAs($admin, 'admin')
            ->patchJson(route('admin.console.update', ['app-versions', $release->id]), array_merge($payload, [
                'force_update' => true,
                'published_at' => now()->toDateTimeString(),
            ]))
            ->assertOk()
            ->assertJsonPath('row.badge.label', 'Live');

        $this->assertTrue((bool) $release->refresh()->force_update);
        $this->assertSame(1, AuditLog::query()->where('action', 'console.app-versions.updated')->count());

        $this->actingAs($admin, 'admin')
            ->deleteJson(route('admin.console.destroy', ['app-versions', $release->id]))
            ->assertOk();

        $this->assertNull(AppVersion::query()->find($release->id));
    }

    public function test_a_release_apk_can_be_uploaded_replaced_and_removed(): void
    {
        Storage::fake('public');
        $admin = $this->admin('super_admin');

        // The shell hands the drawer the upload field (Android-only picker).
        $this->actingAs($admin, 'admin')
            ->get(route('admin.console.index', 'app-versions'))
            ->assertOk()
            ->assertSee('"type":"file"', false)
            ->assertSee('"showWhen"', false)
            ->assertSee('app-releases', false);

        $payload = [
            'platform' => 'android',
            'version_name' => '2.0.0',
            'build_number' => 200,
            'minimum_supported_build' => 0,
            'title' => 'Direct install',
            'is_active' => true,
            'force_update' => false,
            'published_at' => now()->subMinute()->toDateTimeString(),
            'apk' => UploadedFile::fake()->create('tlstore-200.apk', 4096, 'application/vnd.android.package-archive'),
        ];

        $created = $this->actingAs($admin, 'admin')
            ->post(route('admin.console.store', 'app-versions'), $payload)
            ->assertCreated();

        $release = AppVersion::query()->where('build_number', 200)->firstOrFail();
        $path = (string) $release->direct_download_path;

        $this->assertStringStartsWith('app-releases/', $path);
        $this->assertStringEndsWith('.apk', $path);
        Storage::disk('public')->assertExists($path);

        // The drawer gets the file back with its size and public URL, and the
        // card links straight at it.
        $created->assertJsonPath('row.values.apk.path', $path)
            ->assertJsonPath('row.values.apk.sizeLabel', '4.0 MB');
        $this->assertStringContainsString('app-releases', (string) $created->json('row.values.apk.url'));
        $this->assertContains('APK file', array_column((array) $created->json('row.links'), 'label'));

        // Replacing the build stores the new file and deletes the old one.
        $this->actingAs($admin, 'admin')
            ->post(route('admin.console.update', ['app-versions', $release->id]), [
                '_method' => 'PATCH',
                'platform' => 'android',
                'version_name' => '2.0.0',
                'build_number' => 200,
                'minimum_supported_build' => 0,
                'is_active' => true,
                'published_at' => $release->published_at?->toDateTimeString(),
                'apk' => UploadedFile::fake()->create('tlstore-201.apk', 2048, 'application/vnd.android.package-archive'),
            ])
            ->assertOk();

        $replacement = (string) $release->refresh()->direct_download_path;
        $this->assertNotSame($path, $replacement);
        Storage::disk('public')->assertExists($replacement);
        Storage::disk('public')->assertMissing($path);

        // POST without a file or the removal flag keeps the attached build.
        $this->actingAs($admin, 'admin')
            ->post(route('admin.console.update', ['app-versions', $release->id]), [
                '_method' => 'PATCH',
                'platform' => 'android',
                'version_name' => '2.0.0',
                'build_number' => 200,
                'minimum_supported_build' => 0,
                'is_active' => true,
                'remove_apk' => '0',
            ])
            ->assertOk();

        $this->assertSame($replacement, $release->refresh()->direct_download_path);

        // "Remove attached file" clears the column and deletes the build.
        $this->actingAs($admin, 'admin')
            ->post(route('admin.console.update', ['app-versions', $release->id]), [
                '_method' => 'PATCH',
                'platform' => 'android',
                'version_name' => '2.0.0',
                'build_number' => 200,
                'minimum_supported_build' => 0,
                'is_active' => true,
                'remove_apk' => '1',
            ])
            ->assertOk()
            ->assertJsonPath('row.values.apk', null);

        $this->assertNull($release->refresh()->direct_download_path);
        Storage::disk('public')->assertMissing($replacement);

        // Deleting a release takes its uploaded build with it.
        $this->actingAs($admin, 'admin')
            ->post(route('admin.console.update', ['app-versions', $release->id]), [
                '_method' => 'PATCH',
                'platform' => 'android',
                'version_name' => '2.0.0',
                'build_number' => 200,
                'minimum_supported_build' => 0,
                'is_active' => true,
                'apk' => UploadedFile::fake()->create('tlstore-202.apk', 1024, 'application/vnd.android.package-archive'),
            ])
            ->assertOk();

        $attached = (string) $release->refresh()->direct_download_path;
        Storage::disk('public')->assertExists($attached);

        $this->actingAs($admin, 'admin')
            ->deleteJson(route('admin.console.destroy', ['app-versions', $release->id]))
            ->assertOk();

        Storage::disk('public')->assertMissing($attached);
    }

    public function test_an_apk_upload_must_be_an_apk(): void
    {
        Storage::fake('public');
        $admin = $this->admin('super_admin');

        $this->actingAs($admin, 'admin')
            ->post(route('admin.console.store', 'app-versions'), [
                'platform' => 'android',
                'version_name' => '3.0.0',
                'build_number' => 300,
                'minimum_supported_build' => 0,
                'is_active' => true,
                'apk' => UploadedFile::fake()->create('notes.txt', 12, 'text/plain'),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('apk');

        $this->assertSame(0, AppVersion::query()->count());
    }

    public function test_a_plan_availability_is_chosen_from_the_console_listing(): void
    {
        $admin = $this->admin('content_admin');
        $plan = $this->plan();

        // A new plan opens on the everyday state, and the card offers the dialog
        // (three options) instead of a two-state switch.
        $row = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.console.data', 'subscription-plans'))
            ->assertOk()
            ->json('items.0');

        $this->assertSame('Restocked', $row['status']['value_label']);
        $this->assertSame('green', $row['status']['tone']);
        $this->assertSame(
            ['restocked', 'limited', 'sold_out'],
            array_column($row['status']['options'], 'value'),
        );
        $this->assertSame(['is_active', 'is_special'], array_column($row['toggles'], 'key'));

        // Sold out: the badge turns red and the toast spells out the consequence.
        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.action', ['subscription-plans', $plan->id]), [
                'action' => 'status',
                'value' => 'sold_out',
            ])
            ->assertOk()
            ->assertJsonPath('row.badge.label', 'Sold out')
            ->assertJsonPath('row.badge.tone', 'red')
            ->assertJsonPath('row.status.value_label', 'Sold out')
            ->assertJsonPath('row.status.tone', 'red')
            ->assertJsonPath('message', 'Plan marked sold out: members see the tag and cannot subscribe.');

        $this->assertSame(SubscriptionPlanStatus::SoldOut, $plan->refresh()->status);
        $this->assertSame(1, AuditLog::query()->where('action', 'console.subscription-plans.status')->count());

        // Limited: still on sale, flagged in gold.
        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.action', ['subscription-plans', $plan->id]), [
                'action' => 'status',
                'value' => 'limited',
            ])
            ->assertOk()
            ->assertJsonPath('row.badge.label', 'Limited')
            ->assertJsonPath('row.badge.tone', 'gold')
            ->assertJsonPath('message', 'Plan marked limited: the app flags it, but members can still subscribe.');

        $this->assertSame(SubscriptionPlanStatus::Limited, $plan->refresh()->status);

        // The filter chips read the same column.
        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.console.data', 'subscription-plans').'?status=limited')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('filters.status', 'limited');

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.console.data', 'subscription-plans').'?status=sold_out')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        // Back to the normal sale.
        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.action', ['subscription-plans', $plan->id]), [
                'action' => 'status',
                'value' => 'restocked',
            ])
            ->assertOk()
            ->assertJsonPath('row.badge.label', 'Active')
            ->assertJsonPath('message', 'Plan restocked: the app shows it normally again.');

        $this->assertSame(SubscriptionPlanStatus::Restocked, $plan->refresh()->status);

        // Only the three documented values (and the declared action) are accepted.
        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.action', ['subscription-plans', $plan->id]), [
                'action' => 'status',
                'value' => 'paused',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('value');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.action', ['subscription-plans', $plan->id]), [
                'action' => 'archive',
                'value' => 'sold_out',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('action');

        $this->assertSame(SubscriptionPlanStatus::Restocked, $plan->refresh()->status);
    }

    public function test_the_new_question_dialog_is_told_to_generate_a_fresh_key(): void
    {
        $admin = $this->admin('content_admin');

        // consoles.js reads `generate` off the field definition and fills the
        // input on every "New question" click, so the key is optional to type.
        $definition = $this->actingAs($admin, 'admin')
            ->get(route('admin.console.index', 'review-questions'))
            ->assertOk()
            ->viewData('definition');

        $fields = collect($definition['fields'])->keyBy('name');

        $this->assertSame('question-key', $fields['question_key']['generate']);
        $this->assertTrue($fields['question_key']['createOnly']);
        $this->assertTrue($fields['question_key']['required']);
        $this->assertArrayNotHasKey('generate', $fields['prompt']);

        // Only the question bank generates an identity; other keys stay typed.
        $templates = collect($this->actingAs($admin, 'admin')
            ->get(route('admin.console.index', 'review-templates'))
            ->assertOk()
            ->viewData('definition')['fields'])->keyBy('name');

        $this->assertArrayNotHasKey('generate', $templates['template_key']);
    }

    public function test_the_question_editor_payload_round_trips_through_the_console(): void
    {
        $admin = $this->admin('content_admin');

        // The Flutter editor and the web drawer now post the same shape: real
        // option rows and an answer typed for the chosen answer type.
        $payload = [
            'question_key' => 'match',
            'step_name' => 'First impressions',
            'step_order' => 1,
            'question_order' => 1,
            'prompt' => 'Do the store screenshots match the app?',
            'hint' => 'Compare with the pictures on the left.',
            'type' => 'single_choice',
            'options' => ['Yes, they match', 'Mostly', 'No, not at all', '   ', 'Mostly'],
            'is_attention_check' => true,
            'attention_check_answer' => 'Mostly',
        ];

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.store', 'review-questions'), $payload)
            ->assertCreated();

        $question = ReviewQuestion::query()->where('question_key', 'match')->firstOrFail();
        $this->assertSame(['Yes, they match', 'Mostly', 'No, not at all'], $question->options);
        $this->assertSame([], $question->settings);
        $this->assertTrue((bool) $question->is_attention_check);
        $this->assertSame('Mostly', $question->attention_check_answer);

        // The editor gets its rows back as an array, and the answer as text.
        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.console.data', 'review-questions'))
            ->assertOk()
            ->assertJsonPath('items.0.values.options.0', 'Yes, they match')
            ->assertJsonPath('items.0.values.type', 'single_choice')
            ->assertJsonPath('items.0.values.attention_check_answer', 'Mostly')
            ->assertJsonPath('items.0.values.question_key', 'match');
    }

    public function test_the_attention_answer_is_stored_in_the_shape_of_the_answer_type(): void
    {
        $admin = $this->admin('content_admin');
        $base = [
            'step_name' => 'App experience',
            'step_order' => 1,
            'question_order' => 1,
            'prompt' => 'How did the app feel?',
        ];

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.store', 'review-questions'), $base + [
                'question_key' => 'rating',
                'type' => 'rating',
                'is_attention_check' => true,
                'attention_check_answer' => '4',
            ])
            ->assertCreated();

        $rating = ReviewQuestion::query()->where('question_key', 'rating')->firstOrFail();
        $this->assertSame(['scale' => ['min' => 1, 'max' => 5]], $rating->settings);
        $this->assertNull($rating->options);
        $this->assertSame(4, $rating->attention_check_answer);

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.store', 'review-questions'), $base + [
                'question_key' => 'confirm',
                'type' => 'confirmation',
                'is_attention_check' => true,
                'attention_check_answer' => 'yes',
            ])
            ->assertCreated();
        $this->assertTrue(ReviewQuestion::query()->where('question_key', 'confirm')->firstOrFail()->attention_check_answer);

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.store', 'review-questions'), $base + [
                'question_key' => 'honest',
                'type' => 'long_text',
                'is_attention_check' => true,
                'attention_check_answer' => 'honest review',
            ])
            ->assertCreated();
        $this->assertSame(
            ['mode' => 'contains', 'phrase' => 'honest review', 'case_sensitive' => false],
            ReviewQuestion::query()->where('question_key', 'honest')->firstOrFail()->attention_check_answer,
        );

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.store', 'review-questions'), $base + [
                'question_key' => 'pick-two',
                'type' => 'multiple_choice',
                'options' => ['Fast', 'Clean', 'Slow'],
                'is_attention_check' => true,
                'attention_check_answer' => 'Fast, Clean',
            ])
            ->assertCreated();
        $this->assertSame(
            ['Fast', 'Clean'],
            ReviewQuestion::query()->where('question_key', 'pick-two')->firstOrFail()->attention_check_answer,
        );

        // Answers that cannot match the question are rejected with a field error.
        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.store', 'review-questions'), $base + [
                'question_key' => 'pick-missing',
                'type' => 'multiple_choice',
                'options' => ['Fast', 'Clean'],
                'is_attention_check' => true,
                'attention_check_answer' => 'Slow',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['attention_check_answer']);

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.store', 'review-questions'), $base + [
                'question_key' => 'one-option',
                'type' => 'single_choice',
                'options' => ['Only'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['options']);

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.store', 'review-questions'), $base + [
                'question_key' => 'blank-answer',
                'type' => 'single_choice',
                'options' => ['Yes', 'No'],
                'is_attention_check' => true,
                'attention_check_answer' => '',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['attention_check_answer']);

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.store', 'review-questions'), $base + [
                'question_key' => 'bad-rating',
                'type' => 'rating',
                'is_attention_check' => true,
                'attention_check_answer' => '9',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['attention_check_answer']);
    }

    public function test_editing_a_question_keeps_its_key_and_clears_a_disabled_attention_check(): void
    {
        $admin = $this->admin('content_admin');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.store', 'review-questions'), [
                'question_key' => 'looks',
                'step_name' => 'Look and feel',
                'step_order' => 1,
                'question_order' => 1,
                'prompt' => 'Does the app look polished?',
                'type' => 'single_choice',
                'options' => ['Yes', 'No'],
                'is_attention_check' => true,
                'attention_check_answer' => 'Yes',
            ])
            ->assertCreated();

        $question = ReviewQuestion::query()->where('question_key', 'looks')->firstOrFail();

        // An edit never carries the key; sending one is ignored, not applied.
        $this->actingAs($admin, 'admin')
            ->patchJson(route('admin.console.update', ['review-questions', $question->id]), [
                'question_key' => 'renamed',
                'step_name' => 'Look and feel',
                'step_order' => 1,
                'question_order' => 2,
                'prompt' => 'Does the app look polished and current?',
                'type' => 'single_choice',
                'options' => ['Yes', 'No'],
                'is_attention_check' => false,
            ])
            ->assertOk();

        $question->refresh();
        $this->assertSame('looks', $question->question_key);
        $this->assertSame(2, $question->question_order);
        $this->assertSame('Does the app look polished and current?', $question->prompt);
        $this->assertFalse((bool) $question->is_attention_check);
        $this->assertNull($question->attention_check_answer);

        // Switching to a non-choice type drops the stale options and scale.
        $this->actingAs($admin, 'admin')
            ->patchJson(route('admin.console.update', ['review-questions', $question->id]), [
                'step_name' => 'Look and feel',
                'step_order' => 1,
                'question_order' => 2,
                'prompt' => 'Describe the look of the app.',
                'type' => 'long_text',
                'options' => [],
                'is_attention_check' => true,
                'attention_check_answer' => 'polished',
            ])
            ->assertOk();

        $question->refresh();
        $this->assertNull($question->options);
        $this->assertSame([], $question->settings);
        $this->assertSame(['mode' => 'contains', 'phrase' => 'polished', 'case_sensitive' => false], $question->attention_check_answer);
    }

    public function test_editing_a_question_keeps_unrelated_settings(): void
    {
        $admin = $this->admin('content_admin');
        $question = $this->question();
        $question->settings = ['risk_option_indexes' => [0]];
        $question->save();

        $payload = [
            'step_name' => 'First impressions',
            'step_order' => 1,
            'question_order' => 1,
            'prompt' => 'Does the app match its screenshots?',
            'type' => 'single_choice',
            'options' => ['Yes', 'No'],
            'is_attention_check' => false,
        ];

        $this->actingAs($admin, 'admin')
            ->patchJson(route('admin.console.update', ['review-questions', $question->id]), $payload)
            ->assertOk();

        // The answer-type change only owns the scale, never the risk indexes.
        $this->assertSame(['risk_option_indexes' => [0]], $question->refresh()->settings);

        $this->actingAs($admin, 'admin')
            ->patchJson(route('admin.console.update', ['review-questions', $question->id]), array_merge($payload, [
                'type' => 'rating',
            ]))
            ->assertOk();

        $this->assertSame(
            ['risk_option_indexes' => [0], 'scale' => ['min' => 1, 'max' => 5]],
            $question->refresh()->settings,
        );
    }

    public function test_a_question_in_a_published_version_is_frozen(): void
    {
        $template = $this->template();
        $published = ReviewTemplateVersion::query()->create([
            'review_template_id' => $template->id,
            'version' => 1,
            'status' => 'published',
            'published_at' => now(),
        ]);
        $question = $this->question();
        $this->link($published, $question);

        $payload = [
            'question_key' => $question->question_key,
            'step_name' => 'First impressions',
            'step_order' => 1,
            'question_order' => 1,
            'prompt' => 'Changed prompt',
            'type' => 'single_choice',
        ];

        $this->actingAs($this->admin('super_admin'), 'admin')
            ->patchJson(route('admin.console.update', ['review-questions', $question->id]), $payload)
            ->assertStatus(409);

        $this->actingAs($this->admin('super_admin'), 'admin')
            ->postJson(route('admin.console.toggle', ['review-questions', $question->id]), ['attribute' => 'is_attention_check', 'value' => true])
            ->assertStatus(409);

        $this->actingAs($this->admin('super_admin'), 'admin')
            ->deleteJson(route('admin.console.destroy', ['review-questions', $question->id]))
            ->assertStatus(409);

        $this->assertSame('Does the app match its screenshots?', $question->refresh()->prompt);

        // The same question stays editable while the only version is a draft.
        $draft = ReviewTemplateVersion::query()->create([
            'review_template_id' => $this->template()->id,
            'version' => 1,
            'status' => 'draft',
        ]);
        $fresh = $this->question();
        $this->link($draft, $fresh);

        $this->actingAs($this->admin('super_admin'), 'admin')
            ->patchJson(route('admin.console.update', ['review-questions', $fresh->id]), array_merge($payload, [
                'question_key' => $fresh->question_key,
            ]))
            ->assertOk();

        $this->assertSame('Changed prompt', $fresh->refresh()->prompt);
    }

    public function test_question_templates_link_to_the_version_builder(): void
    {
        $template = $this->template(['name' => 'Deep dive', 'status' => 'published']);
        ReviewTemplateVersion::query()->create([
            'review_template_id' => $template->id,
            'version' => 1,
            'status' => 'published',
            'published_at' => now(),
        ]);

        $this->actingAs($this->admin('content_admin'), 'admin')
            ->getJson(route('admin.console.data', 'review-templates'))
            ->assertOk()
            ->assertJsonPath('items.0.title', 'Deep dive')
            ->assertJsonPath('items.0.badge.label', 'Published')
            ->assertJsonPath('items.0.facts.1.value', '1')
            ->assertJsonPath('items.0.links.0.href', route('admin.review-templates.versions', $template->id))
            ->assertJsonPath('stats.1.label', 'Published versions')
            ->assertJsonPath('stats.1.value', '1');
    }

    public function test_rank_levels_are_admin_only_and_editable(): void
    {
        $level = $this->level();

        $this->actingAs($this->admin('content_admin'), 'admin')
            ->get(route('admin.console.index', 'rank-levels'))
            ->assertForbidden();

        $admin = $this->admin('admin');

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.console.data', 'rank-levels'))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('items.0.title', 'Level 1 · Starter')
            ->assertJsonPath('items.0.facts.0.value', '$5.00');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.store', 'rank-levels'), [
                'level' => 2,
                'name' => 'Builder',
                'minimum_subscribed_referrals' => 10,
                'minimum_referral_cash_inflow_usd' => 200,
                'minimum_user_cash_inflow_usd' => 50,
                'monthly_reward_usd' => 20,
                'reward_duration_months' => 3,
                'sort_order' => 2,
                'is_active' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('row.title', 'Level 2 · Builder');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.store', 'rank-levels'), [
                'level' => 2,
                'name' => 'Duplicate',
                'minimum_subscribed_referrals' => 0,
                'minimum_referral_cash_inflow_usd' => 0,
                'minimum_user_cash_inflow_usd' => 0,
                'monthly_reward_usd' => 0,
                'reward_duration_months' => 1,
                'sort_order' => 0,
                'is_active' => true,
            ])
            ->assertStatus(422);

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.toggle', ['rank-levels', $level->id]), ['attribute' => 'is_active', 'value' => false])
            ->assertOk()
            ->assertJsonPath('row.badge.label', 'Paused');

        $this->assertFalse((bool) $level->refresh()->is_active);
    }

    // -----------------------------------------------------------------------
    // Fixtures
    // -----------------------------------------------------------------------

    private function admin(string $role): Admin
    {
        return Admin::query()->create([
            'full_name' => ucfirst($role).' Admin',
            'email' => $role.'-'.Str::lower(Str::random(6)).'@tlstore.test',
            'password' => 'StrongPassword!2345',
            'role' => $role,
            'status' => 'active',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function app_(array $overrides = []): StoreApp
    {
        static $counter = 0;
        $counter++;

        return StoreApp::query()->create(array_merge([
            'name' => 'App listing '.$counter,
            'short_code' => 'APP'.$counter,
            'store' => 'Google Play',
            'brand_color' => '#08734f',
            'developer' => 'Developer '.$counter,
            'category' => 'Social',
            'description' => 'A listing used by the admin console tests.',
            'status' => 'active',
            'featured' => false,
            'paid_amount' => 0,
            'currency' => 'USD',
            'rating' => 4.5,
            'total_reviews' => 1200,
            'review_reward' => 1.5,
            'maximum_review' => 100,
        ], $overrides));
    }

    private function ad(): Ad
    {
        static $counter = 0;
        $counter++;

        return Ad::query()->create([
            'campaign_key' => 'campaign-'.$counter.'-'.Str::lower(Str::random(5)),
            'title' => 'Share campaign '.$counter,
            'type' => 'whatsapp',
            'description' => 'Share to five friends.',
            'paid_amount' => 5000,
            'currency' => 'USD',
            'share_reward' => 25,
            'maximum_share' => 200,
            'total_share' => 20,
            'status' => 'active',
            'featured' => false,
        ]);
    }

    private function question(): ReviewQuestion
    {
        static $counter = 0;
        $counter++;

        return ReviewQuestion::query()->create([
            'question_key' => 'question-'.$counter.'-'.Str::lower(Str::random(4)),
            'step_name' => 'First impressions',
            'step_order' => 1,
            'question_order' => $counter,
            'prompt' => 'Does the app match its screenshots?',
            'type' => 'single_choice',
            'options' => ['Yes', 'No'],
            'is_attention_check' => false,
        ]);
    }

    private function template(array $overrides = []): ReviewTemplate
    {
        static $counter = 0;
        $counter++;

        return ReviewTemplate::query()->create(array_merge([
            'template_key' => 'template-'.$counter.'-'.Str::lower(Str::random(4)),
            'name' => 'Template '.$counter,
            'description' => 'Questionnaire used by the console tests.',
            'status' => 'draft',
        ], $overrides));
    }

    private function link(ReviewTemplateVersion $version, ReviewQuestion $question): ReviewTemplateVersionQuestion
    {
        return ReviewTemplateVersionQuestion::query()->create([
            'review_template_version_id' => $version->id,
            'review_question_id' => $question->id,
            'step_order' => 1,
            'step_name' => 'First impressions',
            'question_order' => 1,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function release(array $overrides = []): AppVersion
    {
        static $counter = 0;
        $counter++;

        return AppVersion::query()->create(array_merge([
            'platform' => 'android',
            'version_name' => '1.0.'.$counter,
            'build_number' => 100 + $counter,
            'minimum_supported_build' => 0,
            'title' => 'Release '.$counter,
            'release_notes' => 'Bug fixes and performance improvements.',
            'force_update' => false,
            'is_active' => true,
            'published_at' => now()->subHour(),
        ], $overrides));
    }

    private function level(array $overrides = []): UserRankLevel
    {
        static $counter = 0;
        $counter++;

        return UserRankLevel::query()->create(array_merge([
            'level' => $counter,
            'name' => $counter === 1 ? 'Starter' : 'Level '.$counter,
            'minimum_subscribed_referrals' => 5,
            'minimum_referral_cash_inflow_usd' => 100,
            'minimum_user_cash_inflow_usd' => 20,
            'monthly_reward_usd' => 5,
            'reward_duration_months' => 3,
            'is_active' => true,
            'sort_order' => $counter,
        ], $overrides));
    }

    private function plan(): SubscriptionPlan
    {
        static $counter = 0;
        $counter++;

        return SubscriptionPlan::query()->create([
            'plan_key' => 'plan-'.$counter.'-'.Str::lower(Str::random(5)),
            'product_type' => 'marketplace_access',
            'name' => 'Plan '.$counter,
            'billing_interval' => 'monthly',
            'duration_count' => 1,
            'price_minor' => 150000,
            'currency' => 'NGN',
            'is_active' => true,
        ]);
    }
}
