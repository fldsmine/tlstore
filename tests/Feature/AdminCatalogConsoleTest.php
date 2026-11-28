<?php

namespace Tests\Feature;

use App\Models\Ad;
use App\Models\Admin;
use App\Models\App as StoreApp;
use App\Models\AuditLog;
use App\Models\PackageAddon;
use App\Models\SubscriptionPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Admin console → the four dedicated catalog screens that replaced the generic
 * `/admin/modules/{module}` CRUD for apps, ads, subscription plans and add-ons.
 */
class AdminCatalogConsoleTest extends TestCase
{
    use RefreshDatabase;

    private const RESOURCES = ['apps', 'ads', 'subscription-plans', 'package-addons'];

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
            $this->get(route('admin.catalog.index', $resource))->assertRedirect(route('admin.login'));
            $this->getJson(route('admin.catalog.data', $resource))->assertRedirect(route('admin.login'));
        }
    }

    public function test_only_super_admin_admin_and_content_admin_roles_may_open_them(): void
    {
        foreach (['super_admin', 'admin', 'content_admin'] as $role) {
            $this->actingAs($this->admin($role), 'admin')
                ->get(route('admin.catalog.index', 'apps'))
                ->assertOk();
        }

        foreach (['moderator', 'finance'] as $role) {
            $this->actingAs($this->admin($role), 'admin')
                ->get(route('admin.catalog.index', 'apps'))
                ->assertForbidden();

            $this->actingAs($this->admin($role), 'admin')
                ->getJson(route('admin.catalog.data', 'ads'))
                ->assertForbidden();
        }
    }

    public function test_the_legacy_module_urls_forward_to_the_new_consoles(): void
    {
        $app = $this->app_();

        foreach (self::RESOURCES as $resource) {
            $this->actingAs($this->admin('super_admin'), 'admin')
                ->get('/admin/modules/'.$resource)
                ->assertRedirect(route('admin.catalog.index', $resource));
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
                ->get(route('admin.catalog.index', $resource))
                ->assertOk()
                ->assertSee('window.TL_CATALOG', false)
                ->assertSee('vendor/jquery/jquery-3.7.1.min.js', false)
                ->assertSee('js/admin/catalog.js', false);
        }

        $this->actingAs($admin, 'admin')
            ->get(route('admin.catalog.index', 'nope'))
            ->assertNotFound();
    }

    public function test_the_apps_endpoint_returns_cards_stats_and_applies_filters(): void
    {
        $this->app_(['name' => 'WhatsApp Messenger', 'store' => 'Google Play', 'featured' => true]);
        $this->app_(['name' => 'Threads', 'store' => 'Apple App Store', 'featured' => false]);

        $this->actingAs($this->admin('content_admin'), 'admin')
            ->getJson(route('admin.catalog.data', 'apps'))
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
            ->getJson(route('admin.catalog.data', 'apps').'?q=whatsapp')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('items.0.title', 'WhatsApp Messenger');

        $this->actingAs($this->admin('content_admin'), 'admin')
            ->getJson(route('admin.catalog.data', 'apps').'?store='.urlencode('Apple App Store'))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('items.0.title', 'Threads');

        $this->actingAs($this->admin('content_admin'), 'admin')
            ->getJson(route('admin.catalog.data', 'apps').'?featured=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('items.0.title', 'WhatsApp Messenger');

        // Unknown filter values are ignored rather than trusted.
        $this->actingAs($this->admin('content_admin'), 'admin')
            ->getJson(route('admin.catalog.data', 'apps').'?store=Nowhere&sort=bogus')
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
            ->getJson(route('admin.catalog.data', 'apps'))
            ->assertOk()
            ->assertJsonPath('meta.per_page', 12)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonCount(12, 'items');

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.catalog.data', 'apps').'?page=2&per_page=48')
            ->assertOk()
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.per_page', 48);

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.catalog.data', 'apps').'?focus='.$apps[0]->id)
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
            ->postJson(route('admin.catalog.store', 'subscription-plans'), $payload)
            ->assertCreated()
            ->assertJsonPath('row.title', 'Marketplace Pro');

        $plan = SubscriptionPlan::query()->where('plan_key', 'marketplace-pro')->firstOrFail();

        $this->assertSame(500000, (int) $plan->price_minor);
        $this->assertSame(1, AuditLog::query()->where('action', 'catalog.subscription-plans.created')->count());

        $this->actingAs($admin, 'admin')
            ->patchJson(route('admin.catalog.update', ['subscription-plans', $plan->id]), array_merge($payload, [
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
        $this->assertSame(1, AuditLog::query()->where('action', 'catalog.subscription-plans.updated')->count());
        $this->assertSame($plan->id, $response->json('row.id'));

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.catalog.toggle', ['subscription-plans', $plan->id]), [
                'attribute' => 'is_active',
                'value' => false,
            ])
            ->assertOk()
            ->assertJsonPath('row.badge.label', 'Inactive');

        $this->assertFalse((bool) $plan->refresh()->is_active);
        $this->assertSame(1, AuditLog::query()->where('action', 'catalog.subscription-plans.toggled')->count());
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
            ->deleteJson(route('admin.catalog.destroy', ['package-addons', $addon->id]))
            ->assertStatus(409)
            ->assertJsonPath('message', 'This add-on has recorded entitlements. Disable it instead — deleting it would break purchased access.');

        $this->assertNotNull($addon->fresh());
        $this->assertSame(0, AuditLog::query()->where('action', 'catalog.package-addons.deleted')->count());
    }

    public function test_an_addon_can_be_created_and_deleted(): void
    {
        $plan = $this->plan();
        $admin = $this->admin('content_admin');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.catalog.store', 'package-addons'), [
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
            ->deleteJson(route('admin.catalog.destroy', ['package-addons', $addon->id]))
            ->assertOk();

        $this->assertNull(PackageAddon::query()->find($addon->id));
        $this->assertSame(1, AuditLog::query()->where('action', 'catalog.package-addons.deleted')->count());
    }

    public function test_ads_can_be_toggled_and_soft_deleted_but_apps_cannot_be_deleted(): void
    {
        $ad = $this->ad();
        $app = $this->app_();
        $admin = $this->admin('admin');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.catalog.toggle', ['ads', $ad->id]), ['attribute' => 'featured', 'value' => true])
            ->assertOk()
            ->assertJsonPath('row.toggles.0.on', true);

        $this->assertTrue((bool) $ad->refresh()->featured);

        $this->actingAs($admin, 'admin')
            ->deleteJson(route('admin.catalog.destroy', ['ads', $ad->id]))
            ->assertOk();

        $this->assertSoftDeleted('ads', ['id' => $ad->id]);

        $this->actingAs($admin, 'admin')
            ->deleteJson(route('admin.catalog.destroy', ['apps', $app->id]))
            ->assertForbidden();

        $this->assertNotNull($app->fresh());
    }

    public function test_invalid_and_unknown_switches_are_rejected(): void
    {
        $admin = $this->admin('super_admin');
        $app = $this->app_();

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.catalog.store', 'apps'), ['name' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'short_code', 'developer', 'category', 'store', 'description']);

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.catalog.toggle', ['apps', $app->id]), ['attribute' => 'password', 'value' => true])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['attribute']);

        $this->actingAs($admin, 'admin')
            ->patchJson(route('admin.catalog.update', ['ads', 999999]), [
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
