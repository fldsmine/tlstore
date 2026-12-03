<?php

namespace Tests\Feature;

use App\Models\AppVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The public download link, `/download/{platform}`.
 *
 * One stable URL for the marketing site, emails and QR codes:
 *
 *  - Android serves the APK uploaded from `/console/app-versions` as
 *    `tlstore.apk`, and falls back to the release's direct URL, then the Play
 *    Store listing, then `PLAY_STORE_URL`.
 *  - iOS always forwards to the App Store (`APP_STORE_URL` when the release row
 *    has no listing of its own).
 *
 * Only published releases count (`is_active`, `published_at` in the past), and
 * the newest build wins — the same rule as the in-app update check, so a
 * scheduled release cannot be downloaded before its rollout time.
 */
class AppDownloadTest extends TestCase
{
    use RefreshDatabase;

    public function test_android_serves_the_uploaded_apk_as_a_download(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('app-releases/tlstore-200.apk', 'apk-bytes');
        $this->release([
            'build_number' => 200,
            'version_name' => '2.0.0',
            'direct_download_path' => 'app-releases/tlstore-200.apk',
        ]);

        $response = $this->get('/download/android');

        $response->assertOk();
        $this->assertStringStartsWith(
            'application/vnd.android.package-archive',
            (string) $response->headers->get('content-type'),
        );
        $this->assertStringContainsString('attachment', (string) $response->headers->get('content-disposition'));
        $this->assertStringContainsString('tlstore.apk', (string) $response->headers->get('content-disposition'));
        $this->assertSame('nosniff', $response->headers->get('x-content-type-options'));
        $this->assertSame('apk-bytes', (string) file_get_contents($response->baseResponse->getFile()->getPathname()));
    }

    public function test_the_bare_download_url_serves_android(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('app-releases/build.apk', 'apk-bytes');
        $this->release(['build_number' => 200, 'direct_download_path' => 'app-releases/build.apk']);

        $response = $this->get('/download');

        $response->assertOk();
        $this->assertSame('apk-bytes', (string) file_get_contents($response->baseResponse->getFile()->getPathname()));
    }

    public function test_the_newest_published_build_is_the_one_served(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('app-releases/old.apk', 'old-build');
        Storage::disk('public')->put('app-releases/new.apk', 'new-build');

        $this->release(['build_number' => 100, 'direct_download_path' => 'app-releases/old.apk', 'published_at' => now()->subMonth()]);
        $this->release(['build_number' => 150, 'direct_download_path' => 'app-releases/new.apk', 'published_at' => now()->subDay()]);

        $response = $this->get('/download/android');

        $response->assertOk();
        $this->assertSame('new-build', (string) file_get_contents($response->baseResponse->getFile()->getPathname()));
    }

    public function test_unpublished_or_missing_apks_fall_back_to_the_play_listing(): void
    {
        Storage::fake('public');

        // A draft, a future release and an inactive one are all ignored, so the
        // only candidate is the live release without an uploaded build.
        $this->release(['build_number' => 300, 'published_at' => null, 'direct_download_path' => null, 'play_store_url' => 'https://play.google.com/store/apps/details?id=draft']);
        $this->release(['build_number' => 400, 'published_at' => now()->addWeek(), 'play_store_url' => 'https://play.google.com/store/apps/details?id=scheduled']);
        $this->release(['build_number' => 500, 'is_active' => false, 'play_store_url' => 'https://play.google.com/store/apps/details?id=inactive']);
        $this->release(['build_number' => 100, 'play_store_url' => 'https://play.google.com/store/apps/details?id=com.tlstore.app']);

        $this->get('/download/android')
            ->assertRedirect('https://play.google.com/store/apps/details?id=com.tlstore.app');
    }

    public function test_a_path_whose_file_vanished_falls_back_instead_of_erroring(): void
    {
        Storage::fake('public');
        $this->release([
            'build_number' => 100,
            'direct_download_path' => 'app-releases/deleted.apk',
            'play_store_url' => 'https://play.google.com/store/apps/details?id=com.tlstore.app',
        ]);

        $this->get('/download/android')
            ->assertRedirect('https://play.google.com/store/apps/details?id=com.tlstore.app');
    }

    public function test_android_falls_back_to_the_direct_url_then_the_configured_play_store(): void
    {
        Storage::fake('public');

        $this->release([
            'build_number' => 100,
            'direct_download_url' => 'https://cdn.example.com/tlstore-100.apk',
        ]);

        $this->get('/download/android')->assertRedirect('https://cdn.example.com/tlstore-100.apk');

        AppVersion::query()->delete();
        config(['trustlens.app_stores.android' => 'https://play.google.com/store/apps/details?id=com.tlstore.app']);

        $this->get('/download/android')
            ->assertRedirect('https://play.google.com/store/apps/details?id=com.tlstore.app');
    }

    public function test_no_release_and_no_configured_listing_is_a_404(): void
    {
        config(['trustlens.app_stores.android' => null, 'trustlens.app_stores.ios' => null]);

        $this->get('/download/android')->assertNotFound();
        $this->get('/download/ios')->assertNotFound();
    }

    public function test_ios_forwards_to_the_app_store(): void
    {
        $this->release([
            'platform' => 'ios',
            'build_number' => 120,
            'app_store_url' => 'https://apps.apple.com/app/id123456789',
        ]);

        $this->get('/download/ios')
            ->assertRedirect('https://apps.apple.com/app/id123456789');
    }

    public function test_ios_uses_the_configured_app_store_when_the_release_has_no_listing(): void
    {
        $this->release(['platform' => 'ios', 'build_number' => 120, 'app_store_url' => null]);
        config(['trustlens.app_stores.ios' => 'https://apps.apple.com/app/id987654321']);

        $this->get('/download/ios')
            ->assertRedirect('https://apps.apple.com/app/id987654321');
    }

    public function test_only_android_and_ios_are_routable(): void
    {
        config(['trustlens.app_stores.android' => 'https://play.google.com/store/apps/details?id=com.tlstore.app']);

        $this->get('/download/windows')->assertNotFound();
        $this->get('/download/apk')->assertNotFound();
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
}
