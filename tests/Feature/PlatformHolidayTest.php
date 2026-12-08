<?php

namespace Tests\Feature;

use App\Application\Holidays\HolidayCalendar;
use App\Application\Holidays\HolidayCatalog;
use App\Models\Ad;
use App\Models\Admin;
use App\Models\AppReviewCampaign;
use App\Models\AuditLog;
use App\Models\Holiday;
use App\Models\StoreApp;
use App\Models\SystemSetting;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The public-holiday break for app-review and ad-share tasks.
 *
 * Two rules shape the feature:
 *
 *   - the *days* are records (`holidays`), so a weekly break, a one-off date and
 *     a day that comes round every year are all one row shape;
 *   - the *words* are settings (`holidays.*`), so the message and the resume
 *     time change without a deploy.
 *
 * Both the app and the console read {@see HolidayCalendar}, so the string the
 * operator previews is the string a member receives. The board is emptied and
 * the claim is refused (423) rather than silently hidden, which keeps a stale
 * screen honest.
 */
class PlatformHolidayTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // -----------------------------------------------------------------------
    // The API the app reads
    // -----------------------------------------------------------------------

    public function test_the_status_endpoint_is_quiet_on_a_working_day(): void
    {
        $this->actingAs($this->user(), 'sanctum')
            ->getJson('/api/v1/platform-holiday')
            ->assertOk()
            ->assertJsonPath('data.active', false)
            ->assertJsonPath('data.holiday', null)
            ->assertJsonPath('data.message', null)
            ->assertJsonPath('data.resume_day', null)
            ->assertJsonPath('data.applies_to', ['reviews', 'ad_shares']);
    }

    public function test_the_status_endpoint_needs_a_member(): void
    {
        $this->getJson('/api/v1/platform-holiday')->assertUnauthorized();
    }

    public function test_an_annual_holiday_composes_the_message_and_the_resume_time(): void
    {
        Carbon::setTestNow('2026-10-01 09:30:00');

        $this->holiday([
            'name' => 'Independence Day',
            'note' => 'Marks independence from Britain in 1960.',
            'observed_on' => '2026-10-01',
            'recurs_annually' => true,
        ]);

        $response = $this->actingAs($this->user(), 'sanctum')
            ->getJson('/api/v1/platform-holiday')
            ->assertOk()
            ->assertJsonPath('data.active', true)
            ->assertJsonPath('data.title', 'Public holiday')
            ->assertJsonPath('data.holiday.name', 'Independence Day')
            ->assertJsonPath('data.holiday.note', 'Marks independence from Britain in 1960.')
            ->assertJsonPath('data.holiday.kind', 'Every year')
            ->assertJsonPath('data.date', '2026-10-01')
            ->assertJsonPath('data.date_label', 'Thursday, 1 October 2026')
            ->assertJsonPath('data.resume_day', 'Friday, 2 October 2026')
            ->assertJsonPath('data.resume_time', '8:00 AM');

        $message = (string) $response->json('data.message');

        $this->assertStringContainsString('Independence Day', $message);
        $this->assertStringContainsString('no app review or ad share tasks today', $message);
        $this->assertStringContainsString('Friday, 2 October 2026', $message);
        $this->assertStringContainsString('8:00 AM', $message);
    }

    public function test_an_annual_day_comes_round_the_next_year(): void
    {
        $this->holiday([
            'name' => 'Independence Day',
            'observed_on' => '2020-10-01',
            'recurs_annually' => true,
        ]);

        $calendar = app(HolidayCalendar::class);

        $this->assertTrue($calendar->closed(CarbonImmutable::parse('2026-10-01')));
        $this->assertTrue($calendar->closed(CarbonImmutable::parse('2031-10-01')));
        $this->assertFalse($calendar->closed(CarbonImmutable::parse('2026-10-02')));
    }

    public function test_a_weekly_break_closes_the_same_day_every_week(): void
    {
        $sunday = CarbonImmutable::parse('2026-11-01');

        $this->holiday([
            'name' => 'Sunday break',
            'weekday' => $sunday->dayOfWeek,
        ]);

        $calendar = app(HolidayCalendar::class);

        $this->assertTrue($calendar->closed($sunday));
        $this->assertTrue($calendar->closed($sunday->addWeek()));
        $this->assertFalse($calendar->closed($sunday->addDay()));

        // A weekly break must not tell a member to come back "tomorrow" when
        // tomorrow is closed as well.
        $this->assertSame(
            'Monday, 9 November 2026',
            $calendar->status($sunday->addWeek())['resume_day'],
        );
    }

    public function test_an_ignored_day_does_not_close_the_board(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');

        $this->holiday([
            'name' => 'Christmas Day',
            'observed_on' => '2026-12-25',
            'recurs_annually' => true,
            'is_active' => false,
        ]);

        $this->actingAs($this->user(), 'sanctum')
            ->getJson('/api/v1/platform-holiday')
            ->assertOk()
            ->assertJsonPath('data.active', false);
    }

    public function test_the_master_switch_opens_every_day(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');

        $this->holiday([
            'name' => 'Christmas Day',
            'observed_on' => '2026-12-25',
            'recurs_annually' => true,
        ]);

        // Stored the way the settings page stores it: through the model, whose
        // `array` cast writes JSON.
        SystemSetting::query()->updateOrCreate(
            ['setting_key' => HolidayCalendar::ENABLED_KEY],
            ['value' => false],
        );

        $this->assertFalse(app(HolidayCalendar::class)->enabled());

        $this->actingAs($this->user(), 'sanctum')
            ->getJson('/api/v1/platform-holiday')
            ->assertOk()
            ->assertJsonPath('data.active', false);
    }

    public function test_the_message_and_resume_time_come_from_settings(): void
    {
        Carbon::setTestNow('2026-05-01 08:00:00');

        $this->holiday([
            'name' => "Workers' Day",
            'note' => 'Honours Nigerian workers and their unions.',
            'observed_on' => '2026-05-01',
            'recurs_annually' => true,
        ]);

        SystemSetting::query()->updateOrCreate(
            ['setting_key' => HolidayCalendar::TITLE_KEY],
            ['value' => 'Holiday break'],
        );
        SystemSetting::query()->updateOrCreate(
            ['setting_key' => HolidayCalendar::RESUME_TIME_KEY],
            ['value' => '09:30'],
        );
        SystemSetting::query()->updateOrCreate(
            ['setting_key' => HolidayCalendar::MESSAGE_KEY],
            ['value' => 'Hello {holiday}: {note} Tasks are back {resume_day} at {resume_time}.'],
        );

        $response = $this->actingAs($this->user(), 'sanctum')
            ->getJson('/api/v1/platform-holiday')
            ->assertOk()
            ->assertJsonPath('data.title', 'Holiday break')
            ->assertJsonPath('data.resume_time', '9:30 AM')
            ->assertJsonPath(
                'data.message',
                "Hello Workers' Day: Honours Nigerian workers and their unions. Tasks are back Saturday, 2 May 2026 at 9:30 AM.",
            );

        $this->assertStringNotContainsString('"', (string) $response->json('data.message'));
    }

    public function test_a_malformed_resume_time_falls_back_to_the_default(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');

        $this->holiday([
            'name' => 'Christmas Day',
            'observed_on' => '2026-12-25',
            'recurs_annually' => true,
        ]);

        SystemSetting::query()->updateOrCreate(
            ['setting_key' => HolidayCalendar::RESUME_TIME_KEY],
            ['value' => 'later'],
        );

        $this->actingAs($this->user(), 'sanctum')
            ->getJson('/api/v1/platform-holiday')
            ->assertOk()
            ->assertJsonPath('data.resume_time', '8:00 AM');
    }

    // -----------------------------------------------------------------------
    // The board and the claim
    // -----------------------------------------------------------------------

    public function test_the_daily_board_is_empty_with_the_holiday_reason(): void
    {
        Carbon::setTestNow('2026-10-01 09:00:00');

        $this->holiday([
            'name' => 'Independence Day',
            'note' => 'Marks independence from Britain in 1960.',
            'observed_on' => '2026-10-01',
            'recurs_annually' => true,
        ]);

        $user = $this->user();

        foreach (['apps', 'ads'] as $type) {
            $this->actingAs($user, 'sanctum')
                ->getJson('/api/v1/me/daily-tasks/'.$type)
                ->assertOk()
                ->assertJsonCount(0, 'data')
                ->assertJsonPath('meta.type', $type)
                ->assertJsonPath('meta.reason', 'platform_holiday')
                ->assertJsonPath('meta.holiday.active', true)
                ->assertJsonPath('meta.holiday.holiday.name', 'Independence Day')
                ->assertJsonPath('meta.holiday.resume_day', 'Friday, 2 October 2026');
        }
    }

    public function test_claiming_a_review_task_on_a_holiday_is_refused(): void
    {
        Carbon::setTestNow('2026-10-01 09:00:00');

        $this->holiday([
            'name' => 'Independence Day',
            'observed_on' => '2026-10-01',
            'recurs_annually' => true,
        ]);

        $campaign = $this->campaign();

        $this->actingAs($this->user(), 'sanctum')
            ->postJson('/api/v1/review-campaigns/'.$campaign->id.'/claim', [
                'idempotency_key' => 'holiday-review-claim',
            ])
            ->assertStatus(423)
            ->assertJsonPath('code', 'platform_holiday')
            ->assertJsonPath('holiday.active', true)
            ->assertJsonPath('holiday.holiday.name', 'Independence Day');

        $this->assertDatabaseMissing('review_tasks', ['idempotency_key' => 'holiday-review-claim']);
    }

    public function test_claiming_an_ad_share_on_a_holiday_is_refused(): void
    {
        Carbon::setTestNow('2026-10-01 09:00:00');

        $this->holiday([
            'name' => 'Independence Day',
            'observed_on' => '2026-10-01',
            'recurs_annually' => true,
        ]);

        $ad = $this->ad();

        $this->actingAs($this->user(), 'sanctum')
            ->postJson('/api/v1/ads/'.$ad->id.'/claim', [
                'idempotency_key' => 'holiday-ad-claim',
            ])
            ->assertStatus(423)
            ->assertJsonPath('code', 'platform_holiday');

        $this->assertDatabaseMissing('ad_share_tasks', ['idempotency_key' => 'holiday-ad-claim']);
    }

    public function test_a_refusal_does_not_happen_on_an_open_day(): void
    {
        Carbon::setTestNow('2026-10-02 09:00:00');

        $this->holiday([
            'name' => 'Independence Day',
            'observed_on' => '2026-10-01',
            'recurs_annually' => true,
        ]);

        // The gate only refuses on the day itself: the campaign below is empty,
        // so the claim fails for its own reasons (400/422), never with 423.
        $campaign = $this->campaign();

        $status = $this->actingAs($this->user(), 'sanctum')
            ->postJson('/api/v1/review-campaigns/'.$campaign->id.'/claim', [
                'idempotency_key' => 'open-day-claim',
            ])
            ->getStatusCode();

        $this->assertNotSame(423, $status);
    }

    // -----------------------------------------------------------------------
    // Comfort: what the console shows and stores
    // -----------------------------------------------------------------------

    public function test_the_console_lists_and_creates_holidays(): void
    {
        Carbon::setTestNow('2026-10-01 09:00:00');

        $this->holiday([
            'name' => 'Independence Day',
            'observed_on' => '2026-10-01',
            'recurs_annually' => true,
        ]);

        $admin = $this->admin('super_admin');

        $this->actingAs($admin, 'admin')
            ->get('/admin/holidays')
            ->assertOk()
            ->assertSee('Public holidays')
            ->assertSee('Independence Day')
            ->assertSee('Closed today');

        $this->actingAs($admin, 'admin')
            ->post('/admin/holidays', [
                'name' => 'Sunday break',
                'note' => 'A weekly rest day.',
                'kind' => Holiday::KIND_WEEKLY,
                'weekday' => 0,
                'is_active' => '1',
            ])
            ->assertRedirect('/admin/holidays');

        $this->assertDatabaseHas('holidays', [
            'name' => 'Sunday break',
            'weekday' => 0,
            'observed_on' => null,
            'is_active' => true,
        ]);

        $this->assertTrue(
            AuditLog::query()->where('action', 'holiday.created')->exists(),
            'Creating a holiday should be audited.',
        );
    }

    public function test_a_moderator_cannot_open_the_holidays_page(): void
    {
        $this->actingAs($this->admin('moderator'), 'admin')
            ->get('/admin/holidays')
            ->assertForbidden();
    }

    public function test_the_calendar_import_is_idempotent(): void
    {
        $admin = $this->admin('super_admin');

        $this->actingAs($admin, 'admin')
            ->post('/admin/holidays/import', ['year' => 2026])
            ->assertRedirect('/admin/holidays');

        $imported = Holiday::query()->count();
        $this->assertGreaterThanOrEqual(9, $imported, 'The 2026 calendar should import the national days.');
        $this->assertDatabaseHas('holidays', ['name' => 'Independence Day', 'recurs_annually' => true]);
        $this->assertTrue(AuditLog::query()->where('action', 'holiday.imported')->exists());

        $this->actingAs($admin, 'admin')
            ->post('/admin/holidays/import', ['year' => 2026])
            ->assertRedirect('/admin/holidays');

        $this->assertSame($imported, Holiday::query()->count(), 'A second import must not duplicate a day.');

        // Next year's calendar keeps this year's dated days and adds its own.
        $this->actingAs($admin, 'admin')
            ->post('/admin/holidays/import', ['year' => 2027])
            ->assertRedirect('/admin/holidays');

        // Easter (Good Friday + Easter Monday) and the three Islamic days are
        // per-year facts, so 2027 adds five rows on top of the six fixed dates.
        $this->assertSame(
            $imported + 5,
            Holiday::query()->count(),
            'Easter and the three Islamic days move each year; the fixed dates do not repeat.',
        );
    }

    public function test_easter_moves_with_the_year(): void
    {
        $catalog = app(HolidayCatalog::class);

        $this->assertSame('2026-04-05', $catalog->easterSunday(2026)->toDateString());
        $this->assertSame('2027-03-28', $catalog->easterSunday(2027)->toDateString());
        $this->assertSame('2025-04-20', $catalog->easterSunday(2025)->toDateString());
    }

    public function test_the_console_previews_any_day(): void
    {
        $this->holiday([
            'name' => 'Christmas Day',
            'observed_on' => '2026-12-25',
            'recurs_annually' => true,
        ]);

        $this->actingAs($this->admin('super_admin'), 'admin')
            ->getJson('/admin/holidays/preview?date=2026-12-25')
            ->assertOk()
            ->assertJsonPath('data.active', true)
            ->assertJsonPath('data.holiday.name', 'Christmas Day');
    }

    public function test_the_dashboard_links_to_holidays_below_the_listing_generator(): void
    {
        $response = $this->actingAs($this->admin('super_admin'), 'admin')
            ->get('/admin/dashboard')
            ->assertOk();

        $response->assertSeeInOrder(['AI listing generator', 'Public holidays']);
        $response->assertSee(route('admin.holidays.index'), false);
    }

    public function test_the_settings_tab_holds_the_message(): void
    {
        $this->actingAs($this->admin('super_admin'), 'admin')
            ->get('/admin/settings?tab=holidays')
            ->assertOk()
            ->assertSee('Public holidays')
            ->assertSee('Holiday message')
            ->assertSee('Tasks resume at');
    }

    // -----------------------------------------------------------------------
    // Fixtures
    // -----------------------------------------------------------------------

    /** @param array<string, mixed> $attributes */
    private function holiday(array $attributes): Holiday
    {
        return Holiday::query()->create(array_merge([
            'note' => null,
            'weekday' => null,
            'observed_on' => null,
            'recurs_annually' => false,
            'is_active' => true,
        ], $attributes));
    }

    private function user(): User
    {
        static $next = 0;
        $next++;

        return User::query()->create([
            'full_name' => 'Holiday User '.$next,
            'username' => 'holiday-user-'.$next,
            'email' => 'holiday-user-'.$next.'@example.test',
            'country_code' => null,
            'preferred_currency' => 'NGN',
            'role' => 'reviewer',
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

    private function campaign(): AppReviewCampaign
    {
        $app = StoreApp::query()->create([
            'name' => 'Holiday Test App',
            'short_code' => 'holiday_test_'.Str::lower(Str::random(4)),
            'store' => 'Google Play',
            'brand_color' => '#0a8659',
            'developer' => 'Holiday Labs',
            'category' => 'Finance',
            'description' => 'A listing used by the holiday tests.',
            'status' => 'active',
            'currency' => 'NGN',
            'review_reward' => 0,
            'maximum_review' => 0,
        ]);

        return AppReviewCampaign::query()->create([
            'campaign_key' => 'holiday-campaign-'.Str::lower(Str::random(6)),
            'app_id' => $app->id,
            'owner_id' => null,
            'paid_amount_minor' => 250000,
            'currency' => 'NGN',
            'location' => 'NG',
            'review_reward_minor' => 25000,
            'maximum_review' => 10,
            'completed_reviews' => 0,
            'reserved_reviews' => 0,
            'status' => 'active',
            'review_template_version_id' => null,
        ]);
    }

    private function ad(): Ad
    {
        return Ad::query()->create([
            'campaign_key' => 'holiday-ad',
            'title' => 'Holiday test ad',
            'type' => 'others',
            'description' => 'Demo campaign',
            'share_message' => 'Share this campaign',
            'destination_url' => 'https://example.com/campaign',
            'paid_amount' => 1000,
            'currency' => 'NGN',
            'share_reward' => 100,
            'maximum_share' => 10,
            'status' => 'active',
        ]);
    }
}
