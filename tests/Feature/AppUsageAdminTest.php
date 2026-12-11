<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Country;
use App\Models\User;
use App\Models\UserAppDaily;
use App\Models\UserAppSession;
use App\Models\UserDevice;
use App\Models\UserLoginEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * App usage: the console page, and the telemetry behind it.
 *
 * The phone build and the web build speak the same API, so "how many members use
 * the mobile app?" can only be answered by recording which client each request
 * came from. The `app.usage` middleware does that (header first, user agent as
 * the fallback for older builds), sign-ins are recorded where tokens are minted,
 * and AppUsageReport turns both into the numbers on the page.
 */
class AppUsageAdminTest extends TestCase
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
    // Recording
    // -----------------------------------------------------------------------

    public function test_an_authenticated_request_records_the_client_it_came_from(): void
    {
        $user = $this->user();

        $this->actingAs($user, 'sanctum')
            ->withHeaders(['X-App-Platform' => 'ios', 'X-App-Version' => '1.4.2'])
            ->getJson('/api/v1/me')
            ->assertOk();

        $session = UserAppSession::query()->where('user_id', $user->id)->sole();
        $this->assertSame('ios', $session->platform);
        $this->assertSame('1.4.2', $session->app_version);
        $this->assertNotNull($session->first_seen_at);
        $this->assertNotNull($session->last_seen_at);

        $this->assertSame(1, UserAppDaily::query()
            ->where('user_id', $user->id)
            ->where('platform', 'ios')
            ->whereDate('activity_date', now()->toDateString())
            ->count());

        // The same member on the web is a second row, not a replacement: that is
        // how "on both" is counted.
        $this->actingAs($user, 'sanctum')
            ->withHeaders(['X-App-Platform' => 'web'])
            ->getJson('/api/v1/me')
            ->assertOk();

        $platforms = UserAppSession::query()->where('user_id', $user->id)->pluck('platform')->sort()->values()->all();
        $this->assertSame(['ios', 'web'], $platforms);
        $this->assertSame(2, UserAppDaily::query()->where('user_id', $user->id)->count());
    }

    public function test_a_client_that_sends_no_header_is_read_from_its_user_agent(): void
    {
        $mobile = $this->user();
        $browser = $this->user();

        // A Dart client on a phone: the app, but the OS is not in the agent.
        $this->actingAs($mobile, 'sanctum')
            ->withHeader('User-Agent', 'Dart/3.5 (dart:io)')
            ->getJson('/api/v1/me')
            ->assertOk();

        // The Flutter web build in a browser.
        $this->actingAs($browser, 'sanctum')
            ->withHeader('User-Agent', 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/128.0 Safari/537.36')
            ->getJson('/api/v1/me')
            ->assertOk();

        $this->assertSame('mobile', UserAppSession::query()->where('user_id', $mobile->id)->sole()->platform);
        $this->assertSame('web', UserAppSession::query()->where('user_id', $browser->id)->sole()->platform);
    }

    public function test_an_impersonation_session_is_not_counted_as_the_member_using_the_app(): void
    {
        $user = $this->user();
        $token = $user->createToken('admin-impersonation:1', ['*'])->plainTextToken;

        $this->withToken($token)
            ->withHeaders(['X-App-Platform' => 'android'])
            ->getJson('/api/v1/me')
            ->assertOk();

        $this->assertSame(0, UserAppSession::query()->count());
        $this->assertSame(0, UserAppDaily::query()->count());
    }

    public function test_a_sign_in_is_recorded_with_its_client_and_method(): void
    {
        $user = $this->user(password: 'StrongPassword!2345');

        $this->withHeaders(['X-App-Platform' => 'android', 'X-App-Version' => '2.0.1'])
            ->postJson('/api/v1/auth/login', [
                'identifier' => $user->email,
                'password' => 'StrongPassword!2345',
            ])
            ->assertOk()
            ->assertJsonPath('token_type', 'Bearer');

        $login = UserLoginEvent::query()->where('user_id', $user->id)->sole();
        $this->assertSame('password', $login->method);
        $this->assertSame('android', $login->platform);
        $this->assertSame('2.0.1', $login->app_version);
        $this->assertNotEmpty($login->ip_address);
    }

    public function test_a_registration_counts_as_the_first_sign_in(): void
    {
        $this->withHeaders(['X-App-Platform' => 'ios'])
            ->postJson('/api/v1/auth/register', [
                'full_name' => 'Ada Lovelace',
                'username' => 'ada_'.Str::lower(Str::random(5)),
                'email' => 'ada_'.Str::lower(Str::random(5)).'@tlstore.test',
                'country_code' => 'NG',
                'password' => 'StrongPassword!2345',
                'password_confirmation' => 'StrongPassword!2345',
            ])
            ->assertCreated();

        $login = UserLoginEvent::query()->sole();
        $this->assertSame('register', $login->method);
        $this->assertSame('ios', $login->platform);
    }

    // -----------------------------------------------------------------------
    // The console page
    // -----------------------------------------------------------------------

    public function test_the_report_counts_mobile_web_and_sign_ins(): void
    {
        [$phone, $browser, $both] = [$this->user(), $this->user(), $this->user()];

        $this->see($phone, 'android');
        $this->see($browser, 'web');
        $this->see($both, 'ios');
        $this->see($both, 'web');

        UserLoginEvent::query()->create(['user_id' => $phone->id, 'platform' => 'android', 'method' => 'password']);
        UserLoginEvent::query()->create(['user_id' => $browser->id, 'platform' => 'web', 'method' => 'social:google']);

        UserDevice::query()->create([
            'user_id' => $phone->id,
            'platform' => 'android',
            'push_token' => 'token-'.$phone->id,
            'token_hash' => hash('sha256', 'token-'.$phone->id),
            'last_seen_at' => now(),
        ]);

        $response = $this->actingAs($this->admin('super_admin'), 'admin')
            ->get('/admin/app-usage')
            ->assertOk()
            ->assertSee('App usage')
            ->assertSee('On the mobile app')
            ->assertSee('On the web app')
            ->assertSee('Sign-ins')
            ->assertSee('Android app')
            ->assertSee('Web app');

        $report = $response->viewData('report');
        $summary = $response->viewData('summary');

        $this->assertSame(3, $summary['app_users']);
        $this->assertSame(2, $summary['mobile_users']);
        $this->assertSame(2, $summary['web_users']);
        $this->assertSame(1, $summary['both_users']);
        $this->assertSame(2, $summary['logins']);
        $this->assertSame(1, $summary['push_devices']);
        $this->assertSame(30, $report->days());
    }

    public function test_the_range_and_platform_filters_are_honoured(): void
    {
        $user = $this->user();
        $this->see($user, 'web');
        UserLoginEvent::query()->create(['user_id' => $user->id, 'platform' => 'web', 'method' => 'password']);
        UserLoginEvent::query()->create(['user_id' => $user->id, 'platform' => 'android', 'method' => 'password']);

        $admin = $this->admin('admin');

        $week = $this->actingAs($admin, 'admin')->get('/admin/app-usage?days=7')->assertOk();
        $this->assertSame(7, $week->viewData('report')->days());

        // A range outside the offered list falls back to the default instead of
        // reporting a number nobody asked for.
        $odd = $this->actingAs($admin, 'admin')->get('/admin/app-usage?days=13')->assertOk();
        $this->assertSame(30, $odd->viewData('report')->days());

        $android = $this->actingAs($admin, 'admin')
            ->get('/admin/app-usage?platform=android')
            ->assertOk();
        $this->assertSame(1, $android->viewData('logins')->total());
        $this->assertSame('android', $android->viewData('logins')->first()->platform);

        $unknown = $this->actingAs($admin, 'admin')->get('/admin/app-usage?platform=nonsense')->assertOk();
        $this->assertSame('', $unknown->viewData('platformFilter'));
    }

    public function test_the_page_is_limited_to_the_roles_that_hold_the_area(): void
    {
        $this->actingAs($this->admin('super_admin'), 'admin')->get('/admin/app-usage')->assertOk();
        $this->actingAs($this->admin('admin'), 'admin')->get('/admin/app-usage')->assertOk();
        $this->actingAs($this->admin('developer'), 'admin')->get('/admin/app-usage')->assertOk();

        $this->actingAs($this->admin('moderator'), 'admin')->get('/admin/app-usage')->assertForbidden();
        $this->actingAs($this->admin('finance'), 'admin')->get('/admin/app-usage')->assertForbidden();
        $this->actingAs($this->admin('content_admin'), 'admin')->get('/admin/app-usage')->assertForbidden();
    }

    public function test_the_dashboard_links_to_the_report(): void
    {
        $this->see($this->user(), 'android');

        $response = $this->actingAs($this->admin('super_admin'), 'admin')->get('/admin/dashboard')->assertOk();
        $response->assertSee('Who is using the app');
        $response->assertSee(route('admin.app-usage.index'));

        // A role without the area sees neither the tile nor the link.
        $this->actingAs($this->admin('moderator'), 'admin')
            ->get('/admin/dashboard')
            ->assertOk()
            ->assertDontSee(route('admin.app-usage.index'));
    }

    public function test_the_sidebar_offers_the_page_only_to_the_roles_that_hold_it(): void
    {
        $this->actingAs($this->admin('admin'), 'admin')
            ->get('/admin/dashboard')
            ->assertOk()
            ->assertSee('App usage');

        $this->actingAs($this->admin('moderator'), 'admin')
            ->get('/admin/dashboard')
            ->assertOk()
            ->assertDontSee('App usage');
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function user(string $password = 'StrongPassword!2345'): User
    {
        return User::query()->create([
            'full_name' => 'Usage Member '.Str::upper(Str::random(4)),
            'username' => 'usage_'.Str::lower(Str::random(8)),
            'email' => 'usage_'.Str::lower(Str::random(8)).'@tlstore.test',
            'country_code' => 'NG',
            'password' => $password,
            'status' => 'active',
        ]);
    }

    private function admin(string $role): Admin
    {
        return Admin::query()->create([
            'full_name' => ucfirst(str_replace('_', ' ', $role)).' Admin',
            'email' => $role.'-'.Str::lower(Str::random(8)).'@tlstore.test',
            'password' => 'StrongPassword!2345',
            'role' => $role,
            'status' => 'active',
        ]);
    }

    /** A member seen on a platform today, written straight into the day table. */
    private function see(User $user, string $platform): void
    {
        DB::table('user_app_daily')->insert([
            'user_id' => $user->id,
            'activity_date' => now()->toDateString(),
            'platform' => $platform,
            'app_version' => null,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        UserAppSession::query()->updateOrCreate(
            ['user_id' => $user->id, 'platform' => $platform],
            ['first_seen_at' => now(), 'last_seen_at' => now()],
        );
    }
}
