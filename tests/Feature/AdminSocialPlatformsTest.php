<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Country;
use App\Models\SocialHandle;
use App\Models\User;
use App\Models\UserSocialFollow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Admin console → social platforms: the standalone reward-platform page that
 * replaced the generic `/admin/modules/social-handles` CRUD screen.
 */
class AdminSocialPlatformsTest extends TestCase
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
    }

    // -----------------------------------------------------------------------
    // Removal of the generic module
    // -----------------------------------------------------------------------

    public function test_the_social_handle_module_is_gone_and_legacy_urls_forward(): void
    {
        $this->assertNull(config('admin.modules.social-handles'));

        $platform = $this->platform(['handle_key' => 'tiktok']);
        $admin = $this->admin('content_admin');

        $this->actingAs($admin, 'admin')
            ->get('/admin/modules/social-handles')
            ->assertRedirect(route('admin.social-platforms.index'));

        $this->actingAs($admin, 'admin')
            ->get('/admin/modules/social-handles/create')
            ->assertRedirect(route('admin.social-platforms.index'));

        $this->actingAs($admin, 'admin')
            ->get('/admin/modules/social-handles/'.$platform->id.'/edit')
            ->assertRedirect(route('admin.social-platforms.index', ['edit' => $platform->id]));
    }

    public function test_the_sidebar_links_to_the_new_page_instead_of_the_module(): void
    {
        $super = $this->admin('super_admin');

        $this->actingAs($super, 'admin')
            ->get('/admin')
            ->assertOk()
            ->assertDontSee('/admin/modules/social-handles', false)
            ->assertSee('/admin/social-platforms', false);

        // Content administrators also reach the standalone page, never the module.
        $this->actingAs($this->admin('content_admin'), 'admin')
            ->get('/admin')
            ->assertOk()
            ->assertSee('/admin/social-platforms', false)
            ->assertDontSee('/admin/modules/social-handles', false);

        // Finance staff never saw either.
        $this->actingAs($this->admin('finance'), 'admin')
            ->get('/admin')
            ->assertOk()
            ->assertDontSee('/admin/social-platforms', false);
    }

    // -----------------------------------------------------------------------
    // Page + access
    // -----------------------------------------------------------------------

    public function test_the_page_renders_for_the_roles_that_run_the_reward_programme(): void
    {
        foreach (['super_admin', 'admin', 'content_admin'] as $role) {
            $this->actingAs($this->admin($role), 'admin')
                ->get('/admin/social-platforms')
                ->assertOk()
                ->assertSee('Social platforms')
                ->assertSee('optRewardCurrency', false)
                ->assertSee('js/admin/social-platforms.js', false);
        }

        foreach (['finance', 'moderator'] as $role) {
            $this->actingAs($this->admin($role), 'admin')
                ->get('/admin/social-platforms')
                ->assertForbidden();
        }
    }

    public function test_guests_are_sent_to_the_console_login(): void
    {
        $this->get('/admin/social-platforms')->assertRedirect();
        $this->getJson('/admin/social-platforms/data')->assertRedirect();
        $this->getJson('/admin/admins/data')->assertRedirect();
    }

    public function test_the_page_ships_a_currency_picker_built_from_known_currencies(): void
    {
        $response = $this->actingAs($this->admin('super_admin'), 'admin')->get('/admin/social-platforms');

        $response->assertOk()
            ->assertSee('id="optRewardCurrency"', false)
            ->assertSee('Nigerian Naira')
            ->assertSee('USD · US Dollar ($)');
    }

    // -----------------------------------------------------------------------
    // Read
    // -----------------------------------------------------------------------

    public function test_the_data_endpoint_returns_rows_stats_and_filters(): void
    {
        $admin = $this->admin('super_admin');
        $live = $this->platform([
            'handle_key' => 'tiktok',
            'name' => 'TikTok',
            'channel_url' => 'https://tiktok.com/@tlstore',
            'reward_amount_minor' => 50,
            'currency' => 'USD',
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $paused = $this->platform([
            'handle_key' => 'instagram',
            'name' => 'Instagram',
            'channel_url' => 'https://instagram.com/tlstore',
            'reward_amount_minor' => 12000,
            'currency' => 'NGN',
            'is_active' => false,
            'sort_order' => 2,
        ]);

        $payload = $this->actingAs($admin, 'admin')
            ->getJson('/admin/social-platforms/data')
            ->assertOk()
            ->json();

        $this->assertCount(2, $payload['rows']);
        $this->assertSame(['tiktok', 'instagram'], array_column($payload['rows'], 'key'));
        $this->assertSame('0.50', $payload['rows'][0]['reward']);
        $this->assertSame('120.00', $payload['rows'][1]['reward']);
        $this->assertSame('USD · 2 decimal(s)', $payload['rows'][0]['currency_label']);
        $this->assertTrue($payload['rows'][0]['active']);
        $this->assertSame('Live', $payload['rows'][0]['status_label']);
        $this->assertSame('Paused', $payload['rows'][1]['status_label']);
        $this->assertTrue($payload['rows'][0]['can_delete']);

        $this->assertSame(['all' => 2, 'active' => 1, 'paused' => 1], $payload['status_counts']);
        $this->assertSame(4, count($payload['stats']));
        $this->assertSame('Platforms', $payload['stats'][0]['label']);
        $this->assertSame('2', $payload['stats'][0]['value']);
        $this->assertSame('1 paused', $payload['stats'][0]['hint']);
        $this->assertSame('Live rewards', $payload['stats'][1]['label']);
        $this->assertSame('1', $payload['stats'][1]['value']);
        $this->assertStringContainsString('USD 0.50', $payload['stats'][1]['hint']);

        $codes = array_column($payload['currencies'], 'code');
        $this->assertContains('USD', $codes);
        $this->assertContains('NGN', $codes);
        $this->assertContains('JPY', $codes);

        $this->assertNotNull($live->id);
        $this->assertNotNull($paused->id);
    }

    public function test_filters_narrow_by_status_currency_and_search_term(): void
    {
        $admin = $this->admin('super_admin');
        $this->platform(['handle_key' => 'tiktok', 'name' => 'TikTok', 'currency' => 'USD', 'is_active' => true]);
        $this->platform(['handle_key' => 'instagram', 'name' => 'Instagram', 'currency' => 'NGN', 'is_active' => false]);
        $this->platform(['handle_key' => 'x', 'name' => 'X (Twitter)', 'currency' => 'USD', 'is_active' => true]);

        $paused = $this->actingAs($admin, 'admin')
            ->getJson('/admin/social-platforms/data?status=paused')
            ->json('rows');
        $this->assertSame(['instagram'], array_column($paused, 'key'));

        $naira = $this->actingAs($admin, 'admin')
            ->getJson('/admin/social-platforms/data?currency=ngn')
            ->json('rows');
        $this->assertSame(['instagram'], array_column($naira, 'key'));

        $search = $this->actingAs($admin, 'admin')
            ->getJson('/admin/social-platforms/data?q=twit')
            ->json('rows');
        $this->assertSame(['x'], array_column($search, 'key'));

        $unknown = $this->actingAs($admin, 'admin')
            ->getJson('/admin/social-platforms/data?status=deleted&sort=sideways')
            ->json();
        $this->assertSame('all', $unknown['filters']['status']);
        $this->assertSame('order', $unknown['filters']['sort']);
        $this->assertCount(3, $unknown['rows']);
    }

    public function test_sorting_by_reward_name_and_followers(): void
    {
        $admin = $this->admin('super_admin');
        $cheap = $this->platform(['handle_key' => 'cheap', 'name' => 'Zeta', 'reward_amount_minor' => 10]);
        $rich = $this->platform(['handle_key' => 'rich', 'name' => 'Alpha', 'reward_amount_minor' => 900]);
        $followed = $this->platform(['handle_key' => 'followed', 'name' => 'Mike', 'reward_amount_minor' => 30]);

        $user = $this->user();
        UserSocialFollow::query()->create([
            'user_id' => $user->id,
            'social_handle_id' => $followed->id,
            'status' => 'completed',
            'reward_amount_minor' => 30,
            'currency' => 'USD',
            'followed_at' => now(),
        ]);

        $byReward = $this->actingAs($admin, 'admin')
            ->getJson('/admin/social-platforms/data?sort=reward')
            ->json('rows');
        $this->assertSame(['rich', 'followed', 'cheap'], array_column($byReward, 'key'));

        $byName = $this->actingAs($admin, 'admin')
            ->getJson('/admin/social-platforms/data?sort=name')
            ->json('rows');
        $this->assertSame(['rich', 'followed', 'cheap'], array_column($byName, 'key'));

        $byFollowers = $this->actingAs($admin, 'admin')
            ->getJson('/admin/social-platforms/data?sort=followers')
            ->json('rows');
        $this->assertSame('followed', $byFollowers[0]['key']);
        $this->assertSame(1, $byFollowers[0]['followers']);

        $this->assertNotNull($cheap->id);
    }

    public function test_the_show_endpoint_returns_the_reward_in_major_units(): void
    {
        $admin = $this->admin('super_admin');
        $platform = $this->platform(['reward_amount_minor' => 1250, 'currency' => 'NGN']);

        $payload = $this->actingAs($admin, 'admin')
            ->getJson('/admin/social-platforms/'.$platform->id)
            ->assertOk()
            ->json('record');

        $this->assertSame(1250, $payload['reward_minor']);
        $this->assertEqualsWithDelta(12.5, $payload['reward_amount'], 0.0001);
        $this->assertSame('NGN', $payload['currency']);
        $this->assertSame($platform->handle_key, $payload['key']);
    }

    // -----------------------------------------------------------------------
    // Create
    // -----------------------------------------------------------------------

    public function test_creating_a_platform_stores_minor_units_and_audits(): void
    {
        $admin = $this->admin('super_admin');

        $response = $this->actingAs($admin, 'admin')
            ->postJson('/admin/social-platforms', [
                'name' => 'TikTok',
                'handle_key' => 'TikTok',
                'channel_url' => 'https://tiktok.com/@tlstore',
                'icon' => '🎵',
                'reward_amount' => 1.25,
                'currency' => 'ngn',
                'sort_order' => 3,
            ])
            ->assertCreated()
            ->json();

        $this->assertSame('TikTok added as a reward platform.', $response['message']);
        $this->assertSame('tiktok', $response['record']['key']);
        $this->assertSame('NGN', $response['record']['currency']);
        $this->assertSame(125, $response['record']['reward_minor']);

        $stored = SocialHandle::query()->firstOrFail();
        $this->assertSame(125, (int) $stored->reward_amount_minor);
        $this->assertSame('NGN', $stored->currency);
        $this->assertSame('https://tiktok.com/@tlstore', $stored->channel_url);
        $this->assertTrue((bool) $stored->is_active);
        $this->assertSame(3, (int) $stored->sort_order);

        $audit = AuditLog::query()->where('action', 'social_handle.created')->firstOrFail();
        $this->assertSame('social_handle', $audit->entity_type);
        $this->assertSame((string) $stored->id, (string) $audit->entity_id);
        $this->assertSame($admin->id, $audit->actor_admin_id);
        $this->assertSame(125, $audit->after_values['reward_amount_minor']);
    }

    public function test_creating_a_platform_respects_the_currency_precision(): void
    {
        $admin = $this->admin('super_admin');

        $response = $this->actingAs($admin, 'admin')
            ->postJson('/admin/social-platforms', [
                'name' => 'Yen channel',
                'handle_key' => 'yen-channel',
                'channel_url' => 'https://example.test/yen',
                'reward_amount' => 15.4,
                'currency' => 'JPY',
            ])
            ->assertCreated()
            ->json();

        // JPY has no minor units, so 15.4 rounds to 15.
        $this->assertSame(15, $response['record']['reward_minor']);
    }

    public function test_creation_validation_rejects_bad_input(): void
    {
        $admin = $this->admin('super_admin');
        $this->platform(['handle_key' => 'tiktok']);

        $this->actingAs($admin, 'admin')
            ->postJson('/admin/social-platforms', [
                'name' => '',
                'handle_key' => 'tiktok',
                'channel_url' => 'not-a-url',
                'reward_amount' => -5,
                'currency' => 'Naira',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'handle_key', 'channel_url', 'reward_amount', 'currency']);

        $this->assertSame(1, SocialHandle::query()->count());
    }

    // -----------------------------------------------------------------------
    // Update / toggle
    // -----------------------------------------------------------------------

    public function test_updating_a_platform_recomputes_minor_units_and_audits(): void
    {
        $admin = $this->admin('super_admin');
        $platform = $this->platform(['handle_key' => 'tiktok', 'reward_amount_minor' => 50, 'currency' => 'USD']);

        $this->actingAs($admin, 'admin')
            ->patchJson('/admin/social-platforms/'.$platform->id, [
                'name' => 'TikTok Global',
                'handle_key' => 'tiktok',
                'channel_url' => 'https://tiktok.com/@tlstore_global',
                'reward_amount' => 2,
                'currency' => 'NGN',
                'is_active' => false,
            ])
            ->assertOk()
            ->assertJsonPath('record.name', 'TikTok Global')
            ->assertJsonPath('record.reward_minor', 200)
            ->assertJsonPath('record.currency', 'NGN');

        $platform->refresh();
        $this->assertSame('TikTok Global', $platform->name);
        $this->assertSame(200, (int) $platform->reward_amount_minor);
        $this->assertFalse((bool) $platform->is_active);

        $audit = AuditLog::query()->where('action', 'social_handle.updated')->firstOrFail();
        $this->assertSame('tiktok', $audit->before_values['handle_key']);
        $this->assertSame('NGN', $audit->after_values['currency']);
    }

    public function test_the_platform_key_is_unique_but_may_repeat_its_own_value(): void
    {
        $admin = $this->admin('super_admin');
        $platform = $this->platform(['handle_key' => 'tiktok']);
        $this->platform(['handle_key' => 'instagram']);

        $base = [
            'name' => 'TikTok',
            'channel_url' => 'https://tiktok.com/@tlstore',
            'reward_amount' => 0.5,
            'currency' => 'USD',
        ];

        $this->actingAs($admin, 'admin')
            ->patchJson('/admin/social-platforms/'.$platform->id, $base + ['handle_key' => 'tiktok'])
            ->assertOk();

        $this->actingAs($admin, 'admin')
            ->patchJson('/admin/social-platforms/'.$platform->id, $base + ['handle_key' => 'instagram'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('handle_key');
    }

    public function test_toggling_pauses_and_resumes_a_platform(): void
    {
        $admin = $this->admin('super_admin');
        $platform = $this->platform(['handle_key' => 'tiktok', 'is_active' => true]);

        $this->actingAs($admin, 'admin')
            ->postJson('/admin/social-platforms/'.$platform->id.'/toggle')
            ->assertOk()
            ->assertJsonPath('record.active', false)
            ->assertJsonPath('record.status_label', 'Paused');

        $this->assertFalse((bool) $platform->refresh()->is_active);

        $this->actingAs($admin, 'admin')
            ->postJson('/admin/social-platforms/'.$platform->id.'/toggle')
            ->assertOk()
            ->assertJsonPath('record.active', true);

        $this->assertTrue((bool) $platform->refresh()->is_active);
        $this->assertSame(2, AuditLog::query()->where('action', 'social_handle.toggled')->count());
    }

    // -----------------------------------------------------------------------
    // Delete
    // -----------------------------------------------------------------------

    public function test_a_platform_with_claimed_rewards_cannot_be_deleted(): void
    {
        $admin = $this->admin('super_admin');
        $platform = $this->platform(['handle_key' => 'tiktok']);

        UserSocialFollow::query()->create([
            'user_id' => $this->user()->id,
            'social_handle_id' => $platform->id,
            'status' => 'completed',
            'reward_amount_minor' => 50,
            'currency' => 'USD',
            'followed_at' => now(),
        ]);

        $this->actingAs($admin, 'admin')
            ->deleteJson('/admin/social-platforms/'.$platform->id)
            ->assertStatus(409)
            ->assertJsonPath('message', function (string $message): bool {
                return str_contains($message, 'cannot be deleted') && str_contains($message, 'Pause it instead');
            });

        $this->assertNotNull($platform->fresh());
        $this->assertSame(0, AuditLog::query()->where('action', 'social_handle.deleted')->count());
    }

    public function test_the_row_reports_can_delete_only_while_no_reward_is_claimed(): void
    {
        $admin = $this->admin('super_admin');
        $platform = $this->platform(['handle_key' => 'tiktok']);

        UserSocialFollow::query()->create([
            'user_id' => $this->user()->id,
            'social_handle_id' => $platform->id,
            'status' => 'completed',
            'reward_amount_minor' => 50,
            'currency' => 'USD',
            'followed_at' => now(),
        ]);

        $row = $this->actingAs($admin, 'admin')
            ->getJson('/admin/social-platforms/data')
            ->json('rows.0');

        $this->assertFalse($row['can_delete']);
        $this->assertSame(1, $row['followers']);
    }

    public function test_deleting_an_unclaimed_platform_removes_it_and_audits(): void
    {
        $admin = $this->admin('super_admin');
        $platform = $this->platform(['handle_key' => 'tiktok', 'name' => 'TikTok']);
        $id = $platform->id;

        $this->actingAs($admin, 'admin')
            ->deleteJson('/admin/social-platforms/'.$id)
            ->assertOk()
            ->assertJsonPath('message', 'TikTok removed from the reward platforms.');

        $this->assertNull(SocialHandle::query()->find($id));

        $audit = AuditLog::query()->where('action', 'social_handle.deleted')->firstOrFail();
        $this->assertSame('social_handle', $audit->entity_type);
        $this->assertSame((string) $id, (string) $audit->entity_id);
        $this->assertSame('tiktok', $audit->before_values['handle_key']);
    }

    public function test_a_missing_platform_returns_not_found(): void
    {
        $admin = $this->admin('super_admin');

        $this->actingAs($admin, 'admin')->getJson('/admin/social-platforms/999')->assertNotFound();
        $this->actingAs($admin, 'admin')->patchJson('/admin/social-platforms/999', [])->assertNotFound();
        $this->actingAs($admin, 'admin')->deleteJson('/admin/social-platforms/999')->assertNotFound();
    }

    // -----------------------------------------------------------------------
    // Helpers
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

    private function user(): User
    {
        return User::query()->create([
            'full_name' => 'Social Tester',
            'username' => 'social-'.Str::lower(Str::random(8)),
            'email' => Str::lower(Str::random(8)).'@example.test',
            'country_code' => 'NG',
            'preferred_currency' => 'NGN',
            'wallet_currency' => 'NGN',
            'role' => 'reviewer',
            'status' => 'active',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function platform(array $overrides = []): SocialHandle
    {
        static $counter = 0;
        $counter++;

        return SocialHandle::query()->create(array_merge([
            'handle_key' => 'platform-'.$counter,
            'name' => 'Platform '.$counter,
            'channel_url' => 'https://example.test/platform-'.$counter,
            'icon' => '◈',
            'reward_amount_minor' => 50,
            'currency' => 'USD',
            'is_active' => true,
            'sort_order' => $counter,
        ], $overrides));
    }
}
