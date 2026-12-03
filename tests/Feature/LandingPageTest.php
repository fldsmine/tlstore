<?php

namespace Tests\Feature;

use App\Models\AppVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The public marketing landing page served at `/` for any host that is not the
 * Flutter web-app host.
 *
 * The page is the only place where the store badges are rendered, so the tests
 * pin the download contract: a badge must link to the published build for its
 * platform, and must fall back to a disabled "coming soon" state when that
 * platform has no published version.
 */
class LandingPageTest extends TestCase
{
    use RefreshDatabase;

    private function publish(string $platform, array $attributes = []): AppVersion
    {
        return AppVersion::create(array_merge([
            'platform' => $platform,
            'version_name' => '1.4.0',
            'build_number' => 14,
            'title' => 'Campaign controls',
            'is_active' => true,
            'published_at' => now()->subHour(),
        ], $attributes));
    }

    public function test_the_landing_page_renders_the_sales_pitch_and_the_app_tour(): void
    {
        $response = $this->get('/');

        $response->assertOk()
            ->assertSee(config('app.name'), false)
            ->assertSee('Review apps. Share campaigns.', false)
            ->assertSee('Inside the app', false)
            ->assertSee('Task feed', false)
            ->assertSee('Download', false)
            ->assertSee('prefers-reduced-motion', false)
            ->assertSee('&copy; '.date('Y'), false);

        // The tour tabs and the reveal animation script must be present, since
        // both are progressive enhancements that the page itself wires up.
        $response->assertSee('data-screen="wallet"', false)
            ->assertSee('IntersectionObserver', false);
    }

    public function test_the_page_links_app_calls_to_action_at_the_flutter_web_app(): void
    {
        $webAppUrl = rtrim(config('app.web_url'), '/');

        $this->get('/')
            ->assertOk()
            ->assertSee($webAppUrl.'/register', false)
            ->assertSee($webAppUrl.'/login', false);
    }

    public function test_store_badges_link_to_the_published_builds_for_each_platform(): void
    {
        $this->publish('android', [
            'play_store_url' => 'https://play.google.com/store/apps/details?id=org.tlstore.app',
        ]);
        $this->publish('ios', [
            'app_store_url' => 'https://apps.apple.com/app/id1234567890',
        ]);

        $this->get('/')
            ->assertOk()
            ->assertSee('https://play.google.com/store/apps/details?id=org.tlstore.app', false)
            ->assertSee('https://apps.apple.com/app/id1234567890', false)
            ->assertDontSee('coming soon', false);
    }

    public function test_an_uploaded_apk_badge_points_at_the_public_download_link(): void
    {
        $this->publish('android', [
            'direct_download_path' => 'app-releases/tlstore-14.apk',
        ]);

        $this->get('/')
            ->assertOk()
            ->assertSee(route('download.show', 'android'), false)
            ->assertDontSee('/storage/app-releases/tlstore-14.apk', false);
    }

    public function test_a_platform_without_a_published_build_falls_back_to_a_coming_soon_badge(): void
    {
        $this->publish('android', [
            'play_store_url' => 'https://play.google.com/store/apps/details?id=org.tlstore.app',
        ]);

        $this->get('/')
            ->assertOk()
            ->assertSee('https://play.google.com/store/apps/details?id=org.tlstore.app', false)
            ->assertSee('iOS app coming soon', false)
            ->assertSee('is-soon', false);
    }

    public function test_both_badges_are_disabled_when_nothing_has_been_published(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('Android app coming soon', false)
            ->assertSee('iOS app coming soon', false)
            ->assertSee('Mobile listings are being finalised', false);
    }
}
