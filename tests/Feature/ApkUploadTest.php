<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AppVersion;
use App\Models\Country;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * An uploaded Android build keeps its `.apk` name on the disk.
 *
 * An APK *is* a ZIP container, so the MIME type PHP detects in its bytes is not
 * a safe source for the file's extension. `$file->store()` names the file after
 * that sniffed type, so on a host whose `fileinfo` reports `application/zip`
 * — the common case, since the APK is a zip with an `AndroidManifest.xml`
 * inside — a good `tlstore.apk` was written as `4f2c….zip`, and every link to
 * the release (drawer, update check, `/download/android`) then handed people a
 * file their phone would not install.
 *
 * Both upload surfaces — the console drawer and the admin API the Flutter admin
 * app posts to — share `app-releases/` and now name the file themselves.
 */
class ApkUploadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // users.country_code is a foreign key to countries.code.
        Country::query()->firstOrCreate(['code' => 'NG'], [
            'name' => 'Nigeria',
            'default_currency' => 'NGN',
            'is_available' => true,
        ]);
    }

    public function test_the_console_stores_a_build_with_its_apk_name_when_the_server_sniffs_a_zip(): void
    {
        Storage::fake('public');
        $admin = $this->admin('super_admin');

        $created = $this->actingAs($admin, 'admin')
            ->post(route('admin.console.store', 'app-versions'), [
                'platform' => 'android',
                'version_name' => '2.1.0',
                'build_number' => 210,
                'minimum_supported_build' => 0,
                'is_active' => true,
                'force_update' => false,
                'apk' => $this->zipSniffedApk('tlstore-210.apk', 4096),
            ])
            ->assertCreated();

        $path = (string) AppVersion::query()->where('build_number', 210)->value('direct_download_path');

        $this->assertStringStartsWith('app-releases/', $path);
        $this->assertStringEndsWith('.apk', $path);
        $this->assertStringNotContainsString('.zip', $path);
        Storage::disk('public')->assertExists($path);

        // The drawer shows the same name the release is served under.
        $created->assertJsonPath('row.values.apk.path', $path)
            ->assertJsonPath('row.values.apk.name', basename($path))
            ->assertJsonPath('row.values.apk.sizeLabel', '4.0 MB');
        $this->assertStringEndsWith('.apk', (string) $created->json('row.values.apk.url'));
    }

    public function test_a_replacement_build_also_keeps_its_apk_name(): void
    {
        Storage::fake('public');
        $admin = $this->admin('super_admin');

        $release = AppVersion::query()->create([
            'platform' => 'android',
            'version_name' => '2.2.0',
            'build_number' => 220,
            'minimum_supported_build' => 0,
            'is_active' => true,
            'force_update' => false,
        ]);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.console.update', ['app-versions', $release->id]), [
                '_method' => 'PATCH',
                'platform' => 'android',
                'version_name' => '2.2.0',
                'build_number' => 220,
                'minimum_supported_build' => 0,
                'is_active' => true,
                'apk' => $this->zipSniffedApk('tlstore-220.apk', 1024),
            ])
            ->assertOk();

        $path = (string) $release->refresh()->direct_download_path;

        $this->assertStringEndsWith('.apk', $path);
        Storage::disk('public')->assertExists($path);
    }

    public function test_the_admin_api_stores_a_build_with_its_apk_name(): void
    {
        Storage::fake('public');
        $admin = $this->admin('content_admin');

        $this->withHeader('Authorization', 'Bearer '.$admin->createToken('admin-api')->plainTextToken)
            ->post('/api/v1/admin/app-versions', [
                'platform' => 'android',
                'version_name' => '2.3.0',
                'build_number' => 230,
                'minimum_supported_build' => 0,
                'is_active' => true,
                'apk' => $this->zipSniffedApk('tlstore-230.apk', 512),
            ])
            ->assertCreated();

        $path = (string) AppVersion::query()->where('build_number', 230)->value('direct_download_path');

        $this->assertStringEndsWith('.apk', $path);
        Storage::disk('public')->assertExists($path);
    }

    public function test_an_upload_that_is_not_named_apk_is_refused(): void
    {
        Storage::fake('public');
        $admin = $this->admin('super_admin');

        // A real ZIP archive is the right *content* for a build but the wrong
        // file: uploading the wrong artefact must not silently become a release.
        $this->actingAs($admin, 'admin')
            ->post(route('admin.console.store', 'app-versions'), [
                'platform' => 'android',
                'version_name' => '2.4.0',
                'build_number' => 240,
                'minimum_supported_build' => 0,
                'is_active' => true,
                'apk' => UploadedFile::fake()->create('release.zip', 64, 'application/zip'),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('apk');

        $this->assertSame(0, AppVersion::query()->count());
        $this->assertSame([], Storage::disk('public')->allFiles('app-releases'));
    }

    /**
     * The bytes a host's `fileinfo` reports as `application/zip` — which is what
     * an APK is. `create()` sets that detected MIME type explicitly so the test
     * does not depend on the libmagic build of the machine running it.
     */
    private function zipSniffedApk(string $name, int $kilobytes): UploadedFile
    {
        return UploadedFile::fake()->create($name, $kilobytes, 'application/zip');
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
