<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\App as StoreApp;
use App\Models\AppReviewCampaign;
use App\Models\AuditLog;
use App\Models\Country;
use App\Models\ModerationDecision;
use App\Models\Region;
use App\Models\ReviewAnswer;
use App\Models\ReviewQuestion;
use App\Models\ReviewSubmission;
use App\Models\ReviewTask;
use App\Models\ReviewTemplate;
use App\Models\ReviewTemplateVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Admin console → review campaigns: the standalone workspace that replaced the
 * generic `/admin/modules/review-campaigns` CRUD, its report dialogs and the
 * create/edit pages that load real pickers instead of raw ids.
 */
class AdminReviewCampaignsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Country::query()->firstOrCreate(['code' => 'NG'], [
            'name' => 'Nigeria',
            'default_currency' => 'NGN',
            'is_available' => true,
        ]);
        Country::query()->firstOrCreate(['code' => 'GH'], [
            'name' => 'Ghana',
            'default_currency' => 'GHS',
            'is_available' => true,
        ]);
    }

    // -----------------------------------------------------------------------
    // Removal of the generic module
    // -----------------------------------------------------------------------

    public function test_the_review_campaign_module_is_gone_and_legacy_urls_forward(): void
    {
        $this->assertNull(config('admin.modules.review-campaigns'));

        $campaign = $this->campaign();
        $admin = $this->admin('super_admin');

        $this->actingAs($admin, 'admin')
            ->get('/admin/modules/review-campaigns')
            ->assertRedirect(route('admin.review-campaigns.index'));

        $this->actingAs($admin, 'admin')
            ->get('/admin/modules/review-campaigns/create')
            ->assertRedirect(route('admin.review-campaigns.create'));

        $this->actingAs($admin, 'admin')
            ->get('/admin/modules/review-campaigns/'.$campaign->id.'/edit')
            ->assertRedirect(route('admin.review-campaigns.edit', ['campaign' => $campaign->id]));
    }

    public function test_the_sidebar_links_to_the_new_page_instead_of_the_module(): void
    {
        $this->actingAs($this->admin('content_admin'), 'admin')
            ->get('/admin')
            ->assertOk()
            ->assertSee('/admin/review-campaigns', false)
            ->assertDontSee('/admin/modules/review-campaigns', false);

        $this->actingAs($this->admin('moderator'), 'admin')
            ->get('/admin')
            ->assertOk()
            ->assertDontSee('/admin/review-campaigns', false);
    }

    // -----------------------------------------------------------------------
    // Page + access
    // -----------------------------------------------------------------------

    public function test_the_workspace_renders_for_the_roles_that_run_reviews(): void
    {
        foreach (['super_admin', 'admin', 'content_admin'] as $role) {
            $this->actingAs($this->admin($role), 'admin')
                ->get('/admin/review-campaigns')
                ->assertOk()
                ->assertSee('Review campaigns')
                ->assertSee('window.TL_REVIEW_CAMPAIGNS', false)
                ->assertSee('js/admin/review-campaigns.js', false);
        }

        foreach (['moderator', 'finance'] as $role) {
            $this->actingAs($this->admin($role), 'admin')
                ->get('/admin/review-campaigns')
                ->assertForbidden();

            $this->actingAs($this->admin($role), 'admin')
                ->getJson('/admin/review-campaigns/data')
                ->assertForbidden();
        }
    }

    public function test_guests_are_sent_to_the_console_login(): void
    {
        $campaign = $this->campaign();

        $this->get('/admin/review-campaigns')->assertRedirect();
        $this->getJson('/admin/review-campaigns/data')->assertRedirect();
        $this->get('/admin/review-campaigns/'.$campaign->id.'/report')->assertRedirect();
        $this->get('/admin/review-campaigns/create')->assertRedirect();
    }

    // -----------------------------------------------------------------------
    // Read
    // -----------------------------------------------------------------------

    public function test_the_data_endpoint_returns_rows_stats_and_filters(): void
    {
        $admin = $this->admin('super_admin');
        $app = $this->app('Piggy Bank');
        $owner = $this->user('Grace Bello');
        $version = $this->publishedVersion();

        $campaign = $this->campaign([
            'app_id' => $app->id,
            'owner_id' => $owner->id,
            'review_template_version_id' => $version->id,
            'paid_amount_minor' => 250000,
            'currency' => 'NGN',
            'review_reward_minor' => 25000,
            'maximum_review' => 10,
            'completed_reviews' => 2,
            'reserved_reviews' => 1,
            'status' => 'active',
            'location' => 'NG',
        ]);

        $payload = $this->actingAs($admin, 'admin')
            ->getJson('/admin/review-campaigns/data')
            ->assertOk()
            ->json();

        $this->assertCount(1, $payload['rows']);
        $row = $payload['rows'][0];

        $this->assertSame($campaign->id, $row['id']);
        $this->assertSame('Piggy Bank', $row['app_name']);
        $this->assertSame('Grace Bello', $row['owner']['name']);
        $this->assertSame('Simple Review · v1', $row['template']['label']);
        $this->assertSame('NGN', $row['currency']);
        $this->assertSame('2,500.00', $row['budget']);
        $this->assertSame('250.00', $row['reward']);
        $this->assertSame(10, $row['maximum_review']);
        $this->assertSame(3, (int) $row['completed_reviews'] + (int) $row['reserved_reviews']);
        $this->assertSame(7, $row['slots_left']);
        $this->assertSame(30, $row['progress_pct'] === 30 ? 30 : $row['progress_pct']);
        $this->assertSame('3 / 10 claimed', $row['progress_label']);
        $this->assertSame('Nigeria (NG)', $row['location_label']);
        $this->assertTrue($row['live']);
        $this->assertTrue($row['can_toggle']);
        $this->assertSame('all', $payload['filters']['status']);

        $this->assertSame(4, count($payload['stats']));
        $this->assertSame('Campaigns', $payload['stats'][0]['label']);
        $this->assertSame('Live campaigns', $payload['stats'][1]['label']);
        $this->assertSame('Slots filled', $payload['stats'][2]['label']);
        $this->assertSame('2 / 10', $payload['stats'][2]['value']);
        $this->assertSame(1, $payload['status_counts']['active']);
        $this->assertArrayHasKey('draft', $payload['status_counts']);
        $this->assertNotEmpty($payload['currencies']);
        $this->assertSame(1, $payload['meta']['total']);
    }

    public function test_filters_narrow_by_status_currency_app_and_search_term(): void
    {
        $admin = $this->admin('super_admin');
        $piggy = $this->app('Piggy Bank');
        $lean = $this->app('Lean Ledger');
        $owner = $this->user('Grace Bello');

        $this->campaign(['app_id' => $piggy->id, 'owner_id' => $owner->id, 'status' => 'active', 'currency' => 'NGN']);
        $this->campaign(['app_id' => $lean->id, 'status' => 'paused', 'currency' => 'USD']);

        $paused = $this->actingAs($admin, 'admin')
            ->getJson('/admin/review-campaigns/data?status=paused')
            ->json('rows');
        $this->assertSame(['Lean Ledger'], array_column($paused, 'app_name'));

        $naira = $this->actingAs($admin, 'admin')
            ->getJson('/admin/review-campaigns/data?currency=ngn')
            ->json('rows');
        $this->assertSame(['Piggy Bank'], array_column($naira, 'app_name'));

        $byApp = $this->actingAs($admin, 'admin')
            ->getJson('/admin/review-campaigns/data?app_id='.$lean->id)
            ->json('rows');
        $this->assertSame(['Lean Ledger'], array_column($byApp, 'app_name'));

        $byOwner = $this->actingAs($admin, 'admin')
            ->getJson('/admin/review-campaigns/data?q=grace')
            ->json('rows');
        $this->assertSame(['Piggy Bank'], array_column($byOwner, 'app_name'));

        $unknown = $this->actingAs($admin, 'admin')
            ->getJson('/admin/review-campaigns/data?status=woops&sort=sideways&per_page=999')
            ->json();
        $this->assertSame('all', $unknown['filters']['status']);
        $this->assertSame('newest', $unknown['filters']['sort']);
        $this->assertSame(12, $unknown['filters']['per_page']);
        $this->assertCount(2, $unknown['rows']);
    }

    public function test_sorting_and_pagination(): void
    {
        $admin = $this->admin('super_admin');
        $small = $this->campaign(['paid_amount_minor' => 10000, 'review_reward_minor' => 100, 'app_id' => $this->app('Alpha App')->id]);
        $big = $this->campaign(['paid_amount_minor' => 900000, 'review_reward_minor' => 900, 'app_id' => $this->app('Zeta App')->id]);

        $byBudget = $this->actingAs($admin, 'admin')
            ->getJson('/admin/review-campaigns/data?sort=budget')
            ->json('rows');
        $this->assertSame([$big->id, $small->id], array_column($byBudget, 'id'));

        $byApp = $this->actingAs($admin, 'admin')
            ->getJson('/admin/review-campaigns/data?sort=app')
            ->json('rows');
        $this->assertSame(['Alpha App', 'Zeta App'], array_column($byApp, 'app_name'));

        $page = $this->actingAs($admin, 'admin')
            ->getJson('/admin/review-campaigns/data?per_page=12&page=2')
            ->json('meta');
        $this->assertSame(2, $page['total']);
        $this->assertSame(1, $page['current_page']);
        $this->assertSame(1, $page['last_page']);
    }

    // -----------------------------------------------------------------------
    // Report dialogs
    // -----------------------------------------------------------------------

    public function test_the_campaign_report_renders_as_a_dialog_fragment(): void
    {
        $admin = $this->admin('super_admin');
        $campaign = $this->campaign([
            'paid_amount_minor' => 250000,
            'currency' => 'NGN',
            'review_reward_minor' => 25000,
            'maximum_review' => 10,
            'completed_reviews' => 1,
            'reserved_reviews' => 1,
        ]);
        $reviewer = $this->user('Ada Nwosu');

        $this->review($campaign, $reviewer, 'pending_review');
        $this->review($campaign, $this->user('Chidi Okeke'), 'approved', 'approved');

        $response = $this->actingAs($admin, 'admin')
            ->get('/admin/review-campaigns/'.$campaign->id.'/report')
            ->assertOk();

        $response->assertSee('Piggy Bank')
            ->assertSee('2,500.00')
            ->assertSee('Approval rate')
            ->assertSee('Reviews (2)')
            ->assertSee('Ada Nwosu')
            ->assertSee('Chidi Okeke')
            ->assertSee('data-rc-review', false)
            ->assertSee('Newest published')
            ->assertDontSee('<!doctype html>', false);
    }

    public function test_the_campaign_report_only_lists_its_own_reviews(): void
    {
        $admin = $this->admin('super_admin');
        $mine = $this->campaign(['app_id' => $this->app('Piggy Bank')->id]);
        $other = $this->campaign(['app_id' => $this->app('Lean Ledger')->id]);

        $this->review($mine, $this->user('Ada Nwosu'), 'pending_review');
        $this->review($other, $this->user('Chidi Okeke'), 'pending_review');

        $this->actingAs($admin, 'admin')
            ->get('/admin/review-campaigns/'.$mine->id.'/report')
            ->assertOk()
            ->assertSee('Ada Nwosu')
            ->assertDontSee('Chidi Okeke');
    }

    public function test_a_single_review_report_shows_answers_and_flags(): void
    {
        $admin = $this->admin('super_admin');
        $campaign = $this->campaign();
        $reviewer = $this->user('Ada Nwosu');
        $submission = $this->review($campaign, $reviewer, 'rejected', 'rejected', [
            'answers' => [
                ['question' => 'risk', 'value' => 'Not really'],
                ['question' => 'attention', 'value' => 'Not at all'],
            ],
        ]);

        $response = $this->actingAs($admin, 'admin')
            ->get('/admin/review-campaigns/'.$campaign->id.'/reviews/'.$submission->id)
            ->assertOk();

        $response->assertSee('Ada Nwosu')
            ->assertSee('Do the screenshots match the app?')
            ->assertSee('Not really')
            ->assertSee('flagged option')
            ->assertSee('attention check failed')
            ->assertSee('Quality check: select “Somewhat”.')
            ->assertSee('Attention checks')
            ->assertSee('Reject notes')
            ->assertSee('Rejected');
    }

    public function test_a_review_from_another_campaign_is_not_found(): void
    {
        $admin = $this->admin('super_admin');
        $mine = $this->campaign(['app_id' => $this->app('Piggy Bank')->id]);
        $other = $this->campaign(['app_id' => $this->app('Lean Ledger')->id]);
        $submission = $this->review($other, $this->user('Chidi Okeke'), 'pending_review');

        $this->actingAs($admin, 'admin')
            ->get('/admin/review-campaigns/'.$mine->id.'/reviews/'.$submission->id)
            ->assertNotFound();
    }

    // -----------------------------------------------------------------------
    // Availability
    // -----------------------------------------------------------------------

    public function test_toggling_pauses_and_resumes_a_campaign(): void
    {
        $admin = $this->admin('super_admin');
        $campaign = $this->campaign([
            'status' => 'active',
            'maximum_review' => 10,
            'completed_reviews' => 1,
            'review_template_version_id' => $this->publishedVersion()->id,
        ]);

        $this->actingAs($admin, 'admin')
            ->postJson('/admin/review-campaigns/'.$campaign->id.'/toggle')
            ->assertOk()
            ->assertJsonPath('record.status', 'paused');

        $this->assertSame('paused', $campaign->refresh()->status->value);

        $this->actingAs($admin, 'admin')
            ->postJson('/admin/review-campaigns/'.$campaign->id.'/toggle')
            ->assertOk()
            ->assertJsonPath('record.status', 'active')
            ->assertJsonPath('record.live', true);

        $this->assertSame('active', $campaign->refresh()->status->value);
        $this->assertSame(2, AuditLog::query()->where('action', 'app_review_campaign.toggled')->count());
    }

    public function test_a_finished_campaign_cannot_be_toggled(): void
    {
        $admin = $this->admin('super_admin');
        $campaign = $this->campaign(['status' => 'ended']);

        $this->actingAs($admin, 'admin')
            ->postJson('/admin/review-campaigns/'.$campaign->id.'/toggle')
            ->assertStatus(422)
            ->assertJsonPath('message', function (string $message): bool {
                return str_contains($message, 'Only draft, active or paused');
            });

        $this->assertSame('ended', $campaign->refresh()->status->value);
    }

    public function test_a_campaign_without_slots_or_budget_cannot_go_live(): void
    {
        $admin = $this->admin('super_admin');

        $full = $this->campaign([
            'status' => 'paused',
            'maximum_review' => 2,
            'completed_reviews' => 1,
            'reserved_reviews' => 1,
        ]);

        $this->actingAs($admin, 'admin')
            ->postJson('/admin/review-campaigns/'.$full->id.'/toggle')
            ->assertStatus(422)
            ->assertJsonPath('message', 'Every review slot has been claimed. Raise the maximum before making this campaign live.');

        $poor = $this->campaign([
            'status' => 'paused',
            'paid_amount_minor' => 1000,
            'review_reward_minor' => 900,
            'maximum_review' => 5,
            'completed_reviews' => 1,
        ]);

        $this->actingAs($admin, 'admin')
            ->postJson('/admin/review-campaigns/'.$poor->id.'/toggle')
            ->assertStatus(422)
            ->assertJsonPath('message', 'The budget cannot cover another review. Top it up before making this campaign live.');
    }

    public function test_a_past_end_date_blocks_going_live(): void
    {
        $admin = $this->admin('super_admin');
        $campaign = $this->campaign(['status' => 'paused', 'ends_at' => now()->subDay()]);

        $this->actingAs($admin, 'admin')
            ->postJson('/admin/review-campaigns/'.$campaign->id.'/toggle')
            ->assertStatus(422)
            ->assertJsonPath('message', 'The end date has already passed. Move it forward before making this campaign live.');
    }

    // -----------------------------------------------------------------------
    // Create / edit pages
    // -----------------------------------------------------------------------

    public function test_the_create_page_loads_real_pickers(): void
    {
        $this->actingAs($this->admin('super_admin'), 'admin');
        $this->publishedVersion();
        Region::query()->create(['code' => 'west-africa', 'name' => 'West Africa', 'is_available' => true]);
        $this->app('Piggy Bank');

        $response = $this->actingAs($this->admin('super_admin'), 'admin')
            ->get('/admin/review-campaigns/create')
            ->assertOk();

        $response->assertSee('window.TL_REVIEW_CAMPAIGN_FORM', false)
            ->assertSee('js/admin/review-campaign-form.js', false)
            ->assertSee('id="rfCurrency"', false)
            ->assertSee('id="rfTemplateVersion"', false)
            ->assertSee('id="rfLocation"', false)
            ->assertSee('Simple Review · v')
            ->assertSee('(2 questions)')
            ->assertSee('Nigerian Naira')
            ->assertSee('Nigeria (NG)')
            ->assertSee('Ghana (GH)')
            ->assertSee('West Africa · region')
            ->assertSee('Piggy Bank')
            ->assertSee('Global — every supported country');
    }

    public function test_the_edit_page_preloads_the_stored_values(): void
    {
        $admin = $this->admin('super_admin');
        $version = $this->publishedVersion();
        $owner = $this->user('Grace Bello');
        $campaign = $this->campaign([
            'owner_id' => $owner->id,
            'review_template_version_id' => $version->id,
            'paid_amount_minor' => 250000,
            'review_reward_minor' => 25000,
            'currency' => 'NGN',
            'maximum_review' => 10,
            'location' => 'NG',
            'completed_reviews' => 2,
            'reserved_reviews' => 1,
        ]);

        $response = $this->actingAs($admin, 'admin')
            ->get('/admin/review-campaigns/'.$campaign->id.'/edit')
            ->assertOk();

        $response->assertSee('id="rfAppSelected"', false)
            ->assertSee('Piggy Bank')
            ->assertSee('Grace Bello')
            ->assertSee('admin-review-'.$campaign->id)
            ->assertSee('claimed: 3', false)
            ->assertSee('mode: "edit"', false);
    }

    // -----------------------------------------------------------------------
    // Store / update
    // -----------------------------------------------------------------------

    public function test_creating_a_campaign_converts_major_units_and_syncs_the_listing(): void
    {
        $admin = $this->admin('super_admin');
        $app = $this->app('Piggy Bank');
        $owner = $this->user('Grace Bello');
        $version = $this->publishedVersion();

        $response = $this->actingAs($admin, 'admin')
            ->postJson('/admin/review-campaigns', [
                'app_id' => $app->id,
                'owner_id' => $owner->id,
                'review_template_version_id' => $version->id,
                'currency' => 'ngn',
                'location' => 'ng',
                'paid_amount' => 2500,
                'review_reward' => 250,
                'maximum_review' => 10,
                'starts_at' => '2026-12-01T09:00',
                'ends_at' => '2026-12-15T09:00',
                'status' => 'active',
            ])
            ->assertCreated()
            ->json();

        $this->assertSame('Piggy Bank review campaign created.', $response['message']);
        $this->assertSame(route('admin.review-campaigns.index'), $response['redirect']);

        $campaign = AppReviewCampaign::query()->firstOrFail();
        $this->assertSame(250000, (int) $campaign->paid_amount_minor);
        $this->assertSame(25000, (int) $campaign->review_reward_minor);
        $this->assertSame('NGN', $campaign->currency);
        $this->assertSame('NG', $campaign->location);
        $this->assertSame('active', $campaign->status->value);
        $this->assertStringStartsWith('admin-review-', $campaign->campaign_key);
        $this->assertSame($version->id, (int) $campaign->review_template_version_id);

        $app->refresh();
        $this->assertSame(2500.00, (float) $app->paid_amount);
        $this->assertSame(250.00, (float) $app->review_reward);
        $this->assertSame(10, (int) $app->maximum_review);
        $this->assertSame('NG', $app->location);
        $this->assertSame('NGN', $app->currency);

        $audit = AuditLog::query()->where('action', 'app_review_campaign.created')->firstOrFail();
        $this->assertSame('app_review_campaign', $audit->entity_type);
        $this->assertSame((string) $campaign->id, (string) $audit->entity_id);
        $this->assertSame($admin->id, $audit->actor_admin_id);
        $this->assertSame(250000, $audit->after_values['paid_amount_minor']);
    }

    public function test_creation_validation_rejects_unusable_input(): void
    {
        $admin = $this->admin('super_admin');
        $app = $this->app('Piggy Bank');
        $draft = $this->publishedVersion('draft');

        $base = [
            'app_id' => $app->id,
            'currency' => 'USD',
            'paid_amount' => 100,
            'review_reward' => 50,
            'maximum_review' => 10,
            'status' => 'active',
        ];

        // An unsupported currency never reaches the second stage of validation.
        $this->actingAs($admin, 'admin')
            ->postJson('/admin/review-campaigns', array_merge($base, ['currency' => 'XYZ']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('currency');

        // Only published questionnaire versions may be attached.
        $this->actingAs($admin, 'admin')
            ->postJson('/admin/review-campaigns', array_merge($base, ['review_template_version_id' => $draft->id]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('review_template_version_id');

        // The location must be a supported country, a region, or global.
        $this->actingAs($admin, 'admin')
            ->postJson('/admin/review-campaigns', array_merge($base, ['location' => 'atlantis']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('location');

        // The budget has to cover every slot at the configured reward.
        $this->actingAs($admin, 'admin')
            ->postJson('/admin/review-campaigns', $base)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('paid_amount');

        $this->assertSame(0, AppReviewCampaign::query()->count());
    }

    public function test_an_unknown_app_is_rejected(): void
    {
        $admin = $this->admin('super_admin');

        $this->actingAs($admin, 'admin')
            ->postJson('/admin/review-campaigns', [
                'app_id' => 999,
                'currency' => 'USD',
                'paid_amount' => 100,
                'review_reward' => 10,
                'maximum_review' => 2,
                'status' => 'draft',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('app_id');
    }

    public function test_updating_a_campaign_recomputes_money_and_audits(): void
    {
        $admin = $this->admin('super_admin');
        $campaign = $this->campaign([
            'paid_amount_minor' => 100000,
            'review_reward_minor' => 10000,
            'currency' => 'USD',
            'maximum_review' => 10,
        ]);

        $this->actingAs($admin, 'admin')
            ->patchJson('/admin/review-campaigns/'.$campaign->id, [
                'app_id' => $campaign->app_id,
                'currency' => 'NGN',
                'paid_amount' => 5000,
                'review_reward' => 200,
                'maximum_review' => 20,
                'location' => 'GH',
                'status' => 'paused',
            ])
            ->assertOk()
            ->assertJsonPath('record.currency', 'NGN')
            ->assertJsonPath('record.status', 'paused');

        $campaign->refresh();
        $this->assertSame(500000, (int) $campaign->paid_amount_minor);
        $this->assertSame(20000, (int) $campaign->review_reward_minor);
        $this->assertSame(20, (int) $campaign->maximum_review);
        $this->assertSame('GH', $campaign->location);
        $this->assertSame('NGN', $campaign->currency);

        $audit = AuditLog::query()->where('action', 'app_review_campaign.updated')->firstOrFail();
        $this->assertSame('USD', $audit->before_values['currency']);
        $this->assertSame('NGN', $audit->after_values['currency']);
    }

    public function test_money_cannot_change_after_slots_are_claimed(): void
    {
        $admin = $this->admin('super_admin');
        $campaign = $this->campaign([
            'paid_amount_minor' => 100000,
            'review_reward_minor' => 10000,
            'currency' => 'USD',
            'maximum_review' => 10,
            'completed_reviews' => 1,
        ]);

        $this->actingAs($admin, 'admin')
            ->patchJson('/admin/review-campaigns/'.$campaign->id, [
                'app_id' => $campaign->app_id,
                'currency' => 'NGN',
                'paid_amount' => 5000,
                'review_reward' => 200,
                'maximum_review' => 10,
                'status' => 'active',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('review_reward');

        $campaign->refresh();
        $this->assertSame('USD', $campaign->currency);
        $this->assertSame(10000, (int) $campaign->review_reward_minor);
    }

    public function test_the_maximum_cannot_drop_below_claimed_slots(): void
    {
        $admin = $this->admin('super_admin');
        $campaign = $this->campaign([
            'paid_amount_minor' => 100000,
            'review_reward_minor' => 10000,
            'currency' => 'USD',
            'maximum_review' => 10,
            'completed_reviews' => 3,
            'reserved_reviews' => 2,
        ]);

        $this->actingAs($admin, 'admin')
            ->patchJson('/admin/review-campaigns/'.$campaign->id, [
                'app_id' => $campaign->app_id,
                'currency' => 'USD',
                'paid_amount' => 1000,
                'review_reward' => 100,
                'maximum_review' => 4,
                'status' => 'active',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('maximum_review');

        $this->assertSame(10, (int) $campaign->refresh()->maximum_review);
    }

    // -----------------------------------------------------------------------
    // Lookups
    // -----------------------------------------------------------------------

    public function test_the_app_lookup_only_offers_live_listings(): void
    {
        $admin = $this->admin('super_admin');
        $this->app('Piggy Bank');
        $this->app('Archived App', 'archived');

        $payload = $this->actingAs($admin, 'admin')
            ->getJson('/admin/review-campaigns/lookups/apps')
            ->assertOk()
            ->json();

        $this->assertSame(['Piggy Bank'], array_column($payload['apps'], 'name'));

        $filtered = $this->actingAs($admin, 'admin')
            ->getJson('/admin/review-campaigns/lookups/apps?q=piggy')
            ->json();

        $this->assertCount(1, $filtered['apps']);
        $this->assertStringContainsString('piggy', $filtered['message']);
    }

    public function test_the_owner_lookup_waits_for_a_search_term(): void
    {
        $admin = $this->admin('super_admin');
        $this->user('Grace Bello', 'grace');

        $empty = $this->actingAs($admin, 'admin')
            ->getJson('/admin/review-campaigns/lookups/owners')
            ->assertOk()
            ->json();

        $this->assertSame([], $empty['users']);
        $this->assertStringContainsString('press Search', $empty['message']);

        $found = $this->actingAs($admin, 'admin')
            ->getJson('/admin/review-campaigns/lookups/owners?q=grace')
            ->json();

        $this->assertCount(1, $found['users']);
        $this->assertSame('Grace Bello', $found['users'][0]['name']);
        $this->assertSame('grace', $found['users'][0]['username']);

        $missing = $this->actingAs($admin, 'admin')
            ->getJson('/admin/review-campaigns/lookups/owners?q=nobody-here')
            ->json();
        $this->assertSame([], $missing['users']);
    }

    public function test_lookups_are_role_gated(): void
    {
        $this->actingAs($this->admin('moderator'), 'admin')
            ->getJson('/admin/review-campaigns/lookups/apps')
            ->assertForbidden();

        $this->actingAs($this->admin('finance'), 'admin')
            ->getJson('/admin/review-campaigns/lookups/owners?q=ada')
            ->assertForbidden();
    }

    // -----------------------------------------------------------------------
    // Builders
    // -----------------------------------------------------------------------

    private function admin(string $role): Admin
    {
        return Admin::query()->create([
            'full_name' => ucfirst(str_replace('_', ' ', $role)).' Admin',
            'email' => $role.'-'.Str::lower(Str::random(6)).'@tlstore.test',
            'password' => 'StrongPassword!2345',
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function user(string $name, ?string $username = null): User
    {
        return User::query()->create([
            'full_name' => $name,
            'username' => $username ?? Str::lower(Str::slug($name)).'-'.Str::lower(Str::random(4)),
            'email' => Str::lower(Str::random(8)).'@example.test',
            'country_code' => 'NG',
            'preferred_currency' => 'NGN',
            'wallet_currency' => 'NGN',
            'role' => 'reviewer',
            'status' => 'active',
        ]);
    }

    private function app(string $name, string $status = 'active'): StoreApp
    {
        return StoreApp::query()->create([
            'name' => $name,
            'short_code' => Str::lower(Str::slug($name, '_')).'_'.Str::lower(Str::random(3)),
            'store' => 'Google Play',
            'brand_color' => '#0a8659',
            'developer' => $name.' Labs',
            'category' => 'Finance',
            'description' => 'A listing used by the tests.',
            'status' => $status,
            'currency' => 'NGN',
            'review_reward' => 0,
            'maximum_review' => 0,
        ]);
    }

    /**
     * Two questions on one published version: a risky choice and an attention check.
     */
    private function publishedVersion(string $status = 'published'): ReviewTemplateVersion
    {
        static $counter = 0;
        $counter++;

        $template = ReviewTemplate::query()->create([
            'template_key' => 'simple_'.$counter,
            'name' => 'Simple Review',
            'status' => 'published',
        ]);

        $version = ReviewTemplateVersion::query()->create([
            'review_template_id' => $template->id,
            'version' => $counter,
            'status' => $status,
            'published_at' => $status === 'published' ? now() : null,
        ]);

        $risk = ReviewQuestion::query()->create([
            'question_key' => 'risk_'.$counter,
            'step_name' => 'First look',
            'step_order' => 1,
            'question_order' => 1,
            'prompt' => 'Do the screenshots match the app?',
            'type' => 'single_choice',
            'options' => ['Yes, they match', 'Not really'],
            'settings' => ['risk_option_indexes' => [1]],
        ]);

        $attention = ReviewQuestion::query()->create([
            'question_key' => 'attention_'.$counter,
            'step_name' => 'First look',
            'step_order' => 1,
            'question_order' => 2,
            'prompt' => 'Quality check: select “Somewhat”.',
            'type' => 'single_choice',
            'options' => ['Not at all', 'Somewhat', 'Very much'],
            'is_attention_check' => true,
            'attention_check_answer' => json_encode('Somewhat'),
        ]);

        foreach ([$risk, $attention] as $position => $question) {
            DB::table('review_template_version_questions')->insert([
                'review_template_version_id' => $version->id,
                'review_question_id' => $question->id,
                'step_order' => 1,
                'step_name' => 'First look',
                'question_order' => $position + 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $version;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function campaign(array $overrides = []): AppReviewCampaign
    {
        static $counter = 0;
        $counter++;

        $app = $overrides['app_id'] ?? null;
        if ($app === null) {
            $app = $this->app('Piggy Bank '.$counter)->id;
        }

        return AppReviewCampaign::query()->create(array_merge([
            'campaign_key' => 'admin-review-'.$counter,
            'app_id' => $app,
            'owner_id' => null,
            'paid_amount_minor' => 250000,
            'currency' => 'NGN',
            'location' => 'NG',
            'review_reward_minor' => 25000,
            'maximum_review' => 10,
            'completed_reviews' => 0,
            'reserved_reviews' => 0,
            'status' => 'draft',
            'review_template_version_id' => null,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function review(AppReviewCampaign $campaign, User $reviewer, string $status, ?string $decision = null, array $options = []): ReviewSubmission
    {
        static $counter = 0;
        $counter++;

        $version = $campaign->review_template_version_id
            ? ReviewTemplateVersion::query()->findOrFail($campaign->review_template_version_id)
            : $this->publishedVersion();

        $task = ReviewTask::query()->create([
            'app_review_campaign_id' => $campaign->id,
            'reviewer_id' => $reviewer->id,
            'review_template_version_id' => $version->id,
            'status' => $decision === null ? 'submitted' : ($decision === 'approved' ? 'completed' : 'cancelled'),
            'idempotency_key' => 'review-'.$counter.'-'.Str::lower(Str::random(6)),
            'reserved_reward_minor' => (int) $campaign->review_reward_minor,
            'reward_currency' => (string) $campaign->currency,
            'claimed_at' => now()->subHours(6),
        ]);

        $submission = ReviewSubmission::query()->create([
            'review_task_id' => $task->id,
            'reviewer_id' => $reviewer->id,
            'review_template_version_id' => $version->id,
            'status' => $status,
            'duration_seconds' => 420,
            'submitted_at' => now()->subHours(4),
        ]);

        $answers = $options['answers'] ?? [
            ['question' => 'risk', 'value' => 'Not really'],
            ['question' => 'attention', 'value' => 'Not at all'],
        ];

        foreach ($answers as $answer) {
            $question = ReviewQuestion::query()->where('question_key', $answer['question'].'_'.$version->version)->first()
                ?? ReviewQuestion::query()->where('question_key', 'like', $answer['question'].'_%')->first();

            if (! $question) {
                continue;
            }

            ReviewAnswer::query()->create([
                'review_submission_id' => $submission->id,
                'review_question_id' => $question->id,
                'answer_value' => ['value' => $answer['value']],
            ]);
        }

        if ($decision !== null) {
            ModerationDecision::query()->create([
                'decision_key' => 'review-'.$submission->id.'-'.Str::lower(Str::random(6)),
                'review_submission_id' => $submission->id,
                'decision' => $decision,
                'reason_code' => $decision === 'rejected' ? 'attention_check_failed' : 'quality_pass',
                'reason' => $decision === 'rejected' ? 'Reject notes' : 'Approved notes',
                'decided_at' => now(),
            ]);

            $submission->update(['status' => $decision, 'decided_at' => now()]);
        }

        return $submission;
    }
}
