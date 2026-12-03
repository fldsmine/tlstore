<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Country;
use App\Models\ExchangeRateSnapshot;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Admin console → Users: the directory and the account workspace are rendered
 * and posted to with AJAX. The directory is a shell fed by /admin/users/data,
 * the workspace swaps tabs from /admin/users/{user}/panel/{tab}, and every
 * account action answers JSON (header + panel) when the request asks for it —
 * while plain form posts keep redirecting.
 */
class AdminUsersAjaxTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([['NG', 'Nigeria', 'NGN'], ['GH', 'Ghana', 'GHS']] as [$code, $name, $currency]) {
            Country::query()->firstOrCreate(['code' => $code], [
                'name' => $name,
                'default_currency' => $currency,
                'is_available' => true,
            ]);
        }
    }

    public function test_the_directory_data_endpoint_is_gated_by_the_users_area(): void
    {
        $this->getJson(route('admin.users.data'))->assertRedirect(route('admin.login'));

        foreach (['super_admin', 'admin', 'moderator', 'finance'] as $role) {
            $this->actingAs($this->admin($role), 'admin')
                ->getJson(route('admin.users.data'))
                ->assertOk()
                ->assertJsonStructure(['rows', 'stats', 'counts', 'meta' => ['current_page', 'last_page', 'total', 'from', 'to']]);
        }

        $this->actingAs($this->admin('content_admin'), 'admin')
            ->getJson(route('admin.users.data'))
            ->assertForbidden();
    }

    public function test_the_directory_counts_ignore_the_state_filter(): void
    {
        User::factory()->count(3)->create(['status' => 'active']);
        User::factory()->count(2)->create(['is_banned' => true, 'status' => 'banned']);
        User::factory()->create(['status' => 'suspended']);
        User::factory()->unverified()->create();
        User::factory()->create()->delete();

        $admin = $this->admin('admin');

        $all = $this->actingAs($admin, 'admin')->getJson(route('admin.users.data'))->assertOk();
        $this->assertSame(7, $all->json('meta.total'));
        $this->assertSame(7, $all->json('counts.all'));
        $this->assertSame(2, $all->json('counts.banned'));
        $this->assertSame(1, $all->json('counts.deleted'));

        $filtered = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.users.data', ['state' => 'banned']))
            ->assertOk();

        $this->assertSame(2, $filtered->json('meta.total'));
        // The facet counts stay whole so each chip still shows its own total.
        $this->assertSame(7, $filtered->json('counts.all'));
        $this->assertSame(2, $filtered->json('counts.banned'));
        $this->assertSame(1, $filtered->json('counts.deleted'));
    }

    public function test_the_directory_returns_a_usable_avatar_url_for_every_stored_shape(): void
    {
        $relative = User::factory()->create(['full_name' => 'Rel Photo', 'avatar' => 'avatar/user02.jpg']);
        $rootRelative = User::factory()->create(['full_name' => 'Root Photo', 'avatar' => '/storage/avatar/user01.avif']);
        $absolute = User::factory()->create(['full_name' => 'Abs Photo', 'avatar' => 'https://cdn.example.test/avatar/user03.png']);
        $none = User::factory()->create(['full_name' => 'No Photo', 'avatar' => null]);

        $rows = collect($this->actingAs($this->admin('admin'), 'admin')
            ->getJson(route('admin.users.data', ['per_page' => 100]))
            ->assertOk()
            ->json('rows'))->keyBy('id');

        // A disk-relative path used to be rendered as-is and the browser asked
        // for /admin/users/avatar/… — it has to come back as a full URL.
        $this->assertStringEndsWith('/storage/avatar/user02.jpg', (string) $rows[$relative->id]['avatar']);
        $this->assertNotSame('avatar/user02.jpg', $rows[$relative->id]['avatar']);

        // Rows that already stored /storage/… must not double the segment.
        $this->assertStringEndsWith('/storage/avatar/user01.avif', (string) $rows[$rootRelative->id]['avatar']);
        $this->assertStringNotContainsString('/storage/storage/', (string) $rows[$rootRelative->id]['avatar']);

        // Absolute URLs (social logins) pass through untouched.
        $this->assertSame('https://cdn.example.test/avatar/user03.png', $rows[$absolute->id]['avatar']);

        // No photo: the console draws the initials instead.
        $this->assertNull($rows[$none->id]['avatar']);
    }

    public function test_the_directory_sorts_pages_and_escapes_search_wildcards(): void
    {
        User::factory()->create(['full_name' => 'Zulu Last', 'status' => 'active']);
        User::factory()->create(['full_name' => 'Alpha First', 'status' => 'active']);
        User::factory()->create(['full_name' => '100% Real', 'status' => 'active']);
        User::factory()->count(27)->create(['status' => 'active']);

        $admin = $this->admin('admin');

        $sorted = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.users.data', ['sort' => 'name', 'per_page' => 100]))
            ->assertOk();
        $this->assertSame('100% Real', $sorted->json('rows.0.name'));

        $paged = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.users.data', ['per_page' => 25]))
            ->assertOk();
        $this->assertSame(30, $paged->json('meta.total'));
        $this->assertSame(2, $paged->json('meta.last_page'));
        $this->assertCount(25, $paged->json('rows'));

        $second = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.users.data', ['per_page' => 25, 'page' => 2]))
            ->assertOk();
        $this->assertSame(2, $second->json('meta.current_page'));
        $this->assertCount(5, $second->json('rows'));

        $wildcard = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.users.data', ['q' => '%']))
            ->assertOk();
        $this->assertSame(1, $wildcard->json('meta.total'));
        $this->assertSame('100% Real', $wildcard->json('rows.0.name'));
    }

    public function test_every_workspace_tab_can_be_fetched_as_a_fragment(): void
    {
        $user = User::factory()->unverified()->create(['full_name' => 'Ada Lovelace']);
        Wallet::query()->create(['user_id' => $user->id, 'wallet_type' => 'share', 'currency' => 'NGN', 'status' => 'active']);

        $admin = $this->admin('super_admin');

        $expectations = [
            'overview' => ['Account snapshot', 'Profile details'],
            'wallet' => ['Manual adjustment', 'Ledger entries'],
            'tasks' => ['Review submissions', 'VAS orders'],
            'withdrawals' => ['Withdrawal summary', 'Payout method'],
            'referrals' => ['Referred by', 'Users referred by this account'],
            'notifications' => ['Notification preferences', 'Notification history'],
            'activity' => ['API sessions', 'Audit trail'],
        ];

        foreach ($expectations as $tab => $markers) {
            $response = $this->actingAs($admin, 'admin')
                ->getJson(route('admin.users.panel', [$user->id, $tab]))
                ->assertOk()
                ->assertJsonPath('tab', $tab);

            $this->assertStringContainsString($markers[0], $response->json('html'), $tab.' panel');
            $this->assertStringContainsString($markers[1], $response->json('html'), $tab.' panel');
            $this->assertStringContainsString('data-uw-tab="'.$tab.'"', $response->json('header'));
            $this->assertStringContainsString('Ada Lovelace', $response->json('header'));
        }

        // The tab is a route constraint, so anything else is a 404 before the controller runs.
        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.users.panel', [$user->id, 'overview']).'?tab=x')
            ->assertOk();
        $this->actingAs($admin, 'admin')
            ->getJson('/admin/users/'.$user->id.'/panel/secrets')
            ->assertNotFound();
    }

    public function test_the_panel_returns_the_requested_page_of_the_ledger(): void
    {
        $user = User::factory()->create(['wallet_currency' => 'NGN']);
        $wallet = Wallet::query()->create([
            'user_id' => $user->id,
            'wallet_type' => 'share',
            'currency' => 'NGN',
            'status' => 'active',
        ]);

        for ($i = 0; $i < 31; $i++) {
            \App\Models\LedgerEntry::query()->create([
                'wallet_id' => $wallet->id,
                'entry_type' => 'admin_adjustment',
                'direction' => 'credit',
                'amount_minor' => 100 + $i,
                'status' => 'posted',
                'idempotency_key' => 'test-'.$i.'-'.Str::random(6),
                'description' => 'Entry '.$i,
                'available_at' => now(),
                'posted_at' => now(),
            ]);
        }

        $admin = $this->admin('admin');

        $first = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.users.panel', [$user->id, 'wallet']))
            ->assertOk();
        $this->assertStringContainsString('Showing 1–30 of 31', $first->json('html'));

        $second = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.users.panel', [$user->id, 'wallet']).'?ledger_page=2')
            ->assertOk();
        $this->assertStringContainsString('Showing 31–31 of 31', $second->json('html'));
    }

    public function test_saving_the_profile_over_ajax_returns_the_refreshed_workspace(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($this->admin('admin'), 'admin')
            ->patchJson(route('admin.users.profile.update', $user->id), [
                'full_name' => 'Renamed Account',
                'username' => $user->username,
                'email' => $user->email,
                'phone' => '+2348000000000',
                'country_code' => 'GH',
                'preferred_currency' => 'GHS',
                'is_member' => '1',
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Profile details saved.')
            ->assertJsonPath('tab', 'overview');

        $this->assertSame('Renamed Account', $user->refresh()->full_name);
        $this->assertStringContainsString('Renamed Account', $response->json('header'));
        $this->assertStringContainsString('Renamed Account', $response->json('panel'));
        $this->assertStringContainsString('Profile details', $response->json('panel'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.profile_updated']);
    }

    public function test_banning_over_ajax_refreshes_the_header_panel_and_audit(): void
    {
        $user = User::factory()->create();
        $user->createToken('mobile');

        $response = $this->actingAs($this->admin('moderator'), 'admin')
            ->postJson(route('admin.users.action', [$user->id, 'ban']), ['reason' => 'Chargeback abuse'])
            ->assertOk()
            ->assertJsonPath('message', 'User banned and API sessions revoked.')
            ->assertJsonPath('level', 'success');

        $this->assertTrue($user->refresh()->is_banned);
        $this->assertSame(0, $user->tokens()->count());

        // The header carries the new badge and the panel swaps ban for unban.
        $this->assertStringContainsString('Banned', $response->json('header'));
        $this->assertStringContainsString('Unban user', $response->json('panel'));
        $this->assertStringNotContainsString('Ban user', $response->json('panel'));
        $this->assertStringNotContainsString('<form method="POST" action="'.route('admin.users.impersonate', $user->id).'"', $response->json('panel'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.ban']);
    }

    public function test_a_wallet_adjustment_over_ajax_answers_with_the_wallet_panel(): void
    {
        $user = User::factory()->create(['wallet_currency' => 'NGN']);

        $response = $this->actingAs($this->admin('finance'), 'admin')
            ->postJson(route('admin.users.action', [$user->id, 'wallet-adjustment']), [
                'wallet_type' => 'share',
                'direction' => 'credit',
                'amount' => 255,
                'reason' => 'Goodwill credit',
            ])
            ->assertOk()
            ->assertJsonPath('tab', 'wallet');

        $this->assertStringContainsString('Ledger entries', $response->json('panel'));
        $this->assertStringContainsString('255.00 NGN', $response->json('panel'));
        // The refreshed panel is what the console swaps in, so the ledger row
        // below the form has to be part of it.
        $this->assertStringContainsString('Goodwill credit', $response->json('panel'));

        $wallet = Wallet::query()->where('user_id', $user->id)->where('wallet_type', 'share')->firstOrFail();
        $this->assertSame(25500, (int) $wallet->balance_minor);
    }

    public function test_the_manual_adjustment_takes_a_real_amount_and_shows_the_counterpart_value(): void
    {
        ExchangeRateSnapshot::query()->create([
            'base_currency' => 'USD',
            'quote_currency' => 'NGN',
            'rate' => 1600,
            'source' => 'manual_admin',
            'fetched_at' => now(),
        ]);
        $user = User::factory()->create(['wallet_currency' => 'NGN']);

        $html = $this->actingAs($this->admin('finance'), 'admin')
            ->getJson(route('admin.users.panel', [$user->id, 'wallet']))
            ->assertOk()
            ->json('html');

        // The field takes 200 rather than 20000, and the calculator publishes
        // the Naira wallet's dollar equivalent next to it.
        $this->assertStringContainsString('name="amount"', $html);
        $this->assertStringNotContainsString('minor units, NGN', $html);
        $this->assertStringContainsString('data-wallet-calc', $html);
        $this->assertStringContainsString('data-target="USD"', $html);
        $this->assertStringContainsString('Equivalent in USD', $html);
        $this->assertStringContainsString('1 USD = 1,600.00 NGN', $html);

        // A dollar wallet converts the other way.
        $dollarUser = User::factory()->create(['wallet_currency' => 'USD']);
        $dollarHtml = $this->actingAs($this->admin('finance'), 'admin')
            ->getJson(route('admin.users.panel', [$dollarUser->id, 'wallet']))
            ->assertOk()
            ->json('html');

        $this->assertStringContainsString('data-target="NGN"', $dollarHtml);
        $this->assertStringContainsString('Equivalent in NGN', $dollarHtml);
    }

    public function test_notifying_over_ajax_returns_the_notifications_panel_with_the_new_message(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($this->admin('moderator'), 'admin')
            ->postJson(route('admin.users.action', [$user->id, 'notify']), [
                'title' => 'Payout needs a new bank account',
                'body' => 'Please add a payout method so we can settle your request.',
            ])
            ->assertOk()
            ->assertJsonPath('tab', 'notifications');

        $panel = $response->json('panel');
        $this->assertStringContainsString('Notification history', $panel);
        $this->assertStringContainsString('Payout needs a new bank account', $panel);
        $this->assertStringContainsString('Send an in-app notification', $panel);
        $this->assertStringContainsString('data-uw-action', $panel);
        $this->assertStringContainsString('Notification', $response->json('header'));

        $this->assertDatabaseHas('notifications', [
            'user_id' => $user->id,
            'title' => 'Payout needs a new bank account',
        ]);
    }

    public function test_ajax_validation_errors_come_back_as_json(): void
    {
        $user = User::factory()->create();

        $this->actingAs($this->admin('moderator'), 'admin')
            ->postJson(route('admin.users.action', [$user->id, 'ban']), ['reason' => 'x'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason');

        $user = User::factory()->create(['wallet_currency' => 'NGN']);

        $this->actingAs($this->admin('finance'), 'admin')
            ->postJson(route('admin.users.action', [$user->id, 'wallet-adjustment']), [
                'wallet_type' => 'share',
                'direction' => 'debit',
                'amount' => 9,
                'reason' => 'Clawback',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');

        $this->assertFalse($user->refresh()->is_banned);
    }

    public function test_reset_password_sets_the_password_the_admin_typed_and_revokes_sessions(): void
    {
        $user = User::factory()->create();
        $user->createToken('app');

        $response = $this->actingAs($this->admin('admin'), 'admin')
            ->postJson(route('admin.users.action', [$user->id, 'reset-password']), [
                'password' => 'ChosenByTheAdmin1',
                'password_confirmation' => 'ChosenByTheAdmin1',
            ])
            ->assertOk();

        $this->assertTrue(Hash::check('ChosenByTheAdmin1', (string) $user->refresh()->password));
        $this->assertSame(0, $user->tokens()->count(), 'Every API session is revoked with the reset.');
        $this->assertNull($response->json('temporary_password'), 'Nothing is generated for the admin any more.');
        $this->assertStringContainsString('Password updated', (string) $response->json('message'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.password_reset_by_admin']);
    }

    public function test_reset_password_requires_a_confirmed_password_of_at_least_eight_characters(): void
    {
        $user = User::factory()->create();
        $original = (string) $user->password;

        $this->actingAs($this->admin('admin'), 'admin')
            ->postJson(route('admin.users.action', [$user->id, 'reset-password']), [
                'password' => 'short77',
                'password_confirmation' => 'short77',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->actingAs($this->admin('admin'), 'admin')
            ->postJson(route('admin.users.action', [$user->id, 'reset-password']), [
                'password' => 'LongEnough1',
                'password_confirmation' => 'Different11',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->actingAs($this->admin('admin'), 'admin')
            ->postJson(route('admin.users.action', [$user->id, 'reset-password']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->assertSame($original, (string) $user->refresh()->password, 'A rejected reset leaves the password alone.');
    }

    public function test_deleting_over_ajax_returns_the_overview_with_a_restore_action(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($this->admin('admin'), 'admin')
            ->postJson(route('admin.users.action', [$user->id, 'delete']))
            ->assertOk()
            ->assertJsonPath('tab', 'overview');

        $this->assertTrue($user->refresh()->trashed());
        $this->assertStringContainsString('Deleted', $response->json('header'));
        $this->assertStringContainsString('Restore account', $response->json('panel'));
        $this->assertStringNotContainsString('Soft delete', $response->json('panel'));

        $restored = $this->actingAs($this->admin('admin'), 'admin')
            ->postJson(route('admin.users.action', [$user->id, 'restore']))
            ->assertOk();

        $this->assertFalse($user->refresh()->trashed());
        $this->assertStringContainsString('Soft delete', $restored->json('panel'));
    }

    public function test_plain_form_posts_still_redirect_with_a_flash_message(): void
    {
        $user = User::factory()->create();

        $this->actingAs($this->admin('moderator'), 'admin')
            ->post(route('admin.users.action', [$user->id, 'unban']))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertFalse($user->refresh()->is_banned);
    }

    public function test_the_workspace_styles_never_cover_the_tab_with_an_invisible_overlay(): void
    {
        $user = User::factory()->create();
        $admin = $this->admin('admin');

        $html = $this->actingAs($admin, 'admin')
            ->get(route('admin.users.show', $user->id))
            ->assertOk()
            ->getContent();

        // An always-on, transparent `::after` stretched over the tab body sits
        // above every form control and link and eats the clicks. The overlay may
        // only exist while the panel is loading, and it must not hit-test.
        $this->assertStringNotContainsString('.uw-panel::after{', $html);
        $this->assertMatchesRegularExpression(
            '/\.uw-panel\.is-loading::after\{[^}]*pointer-events:none/',
            $html,
        );

        // The toasts use `display:flex`, so the `hidden` attribute needs to win.
        $this->assertStringContainsString('[hidden]{display:none !important}', $html);
        $this->assertStringContainsString('.uw-toast{', $html);
        $this->assertStringContainsString('.uw-panel.is-loading{opacity:.45;pointer-events:none}', $html);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.users.index'))
            ->assertOk()
            ->assertSee('[hidden]{display:none !important}', false);
    }

    public function test_the_panel_endpoint_is_gated_by_the_users_area(): void
    {
        $user = User::factory()->create();

        $this->actingAs($this->admin('content_admin'), 'admin')
            ->getJson(route('admin.users.panel', [$user->id, 'wallet']))
            ->assertForbidden();
    }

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
}
