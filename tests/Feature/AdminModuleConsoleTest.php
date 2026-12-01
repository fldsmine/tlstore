<?php

namespace Tests\Feature;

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
        'apps', 'ads', 'subscription-plans', 'package-addons',
        'review-templates', 'review-questions', 'app-versions', 'rank-levels',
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

    public function test_review_questions_round_trip_options_and_json_settings(): void
    {
        $admin = $this->admin('content_admin');

        $payload = [
            'question_key' => 'match',
            'step_name' => 'First impressions',
            'step_order' => 1,
            'question_order' => 1,
            'prompt' => 'Do the store screenshots match the app?',
            'hint' => 'Compare with the pictures on the left.',
            'type' => 'single_choice',
            'options' => "Yes, they match\nMostly\nNo, not at all",
            'settings' => '{"risk_option_indexes":[2]}',
            'is_attention_check' => false,
        ];

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.store', 'review-questions'), $payload)
            ->assertCreated();

        $question = ReviewQuestion::query()->where('question_key', 'match')->firstOrFail();
        $this->assertSame(['Yes, they match', 'Mostly', 'No, not at all'], $question->options);
        $this->assertSame(['risk_option_indexes' => [2]], $question->settings);

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.console.data', 'review-questions'))
            ->assertOk()
            ->assertJsonPath('items.0.values.options', "Yes, they match\nMostly\nNo, not at all")
            ->assertJsonPath('items.0.facts.2.value', '3');

        $this->actingAs($admin, 'admin')
            ->patchJson(route('admin.console.update', ['review-questions', $question->id]), array_merge($payload, [
                'options' => "Yes\nNo",
                'is_attention_check' => true,
            ]))
            ->assertOk()
            ->assertJsonPath('row.toggles.0.on', true);

        $question->refresh();
        $this->assertSame(['Yes', 'No'], $question->options);
        $this->assertTrue((bool) $question->is_attention_check);

        $this->actingAs($admin, 'admin')
            ->patchJson(route('admin.console.update', ['review-questions', $question->id]), array_merge($payload, [
                'settings' => 'not json',
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['settings']);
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
