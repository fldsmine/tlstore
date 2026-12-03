<?php

namespace Tests\Feature;

use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Every local script and icon link carries config('assets.version') as
 * `?ver=…`, so bumping the version forces browsers past their cached copy of
 * /js/admin/*.js without renaming any file.
 */
class AssetVersionTest extends TestCase
{
    use RefreshDatabase;

    public function test_scripts_and_icons_carry_the_configured_version(): void
    {
        config(['assets.version' => '2025-11-27.1']);

        $this->get(route('admin.login'))
            ->assertOk()
            ->assertSee('<meta name="asset-version" content="2025-11-27.1">', false)
            ->assertSee('images/favicon.png?ver=2025-11-27.1', false);

        $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.console.index', 'apps'))
            ->assertOk()
            ->assertSee('<meta name="asset-version" content="2025-11-27.1">', false)
            ->assertSee('vendor/jquery/jquery-3.7.1.min.js?ver=2025-11-27.1', false)
            ->assertSee('js/admin/consoles.js?ver=2025-11-27.1', false)
            ->assertSee('js/admin/dialogs.js?ver=2025-11-27.1', false);
    }

    public function test_changing_the_version_changes_every_asset_url(): void
    {
        config(['assets.version' => 'build-41']);
        $first = $this->get(route('admin.login'))->assertOk()->getContent();

        config(['assets.version' => 'build-42']);
        $second = $this->get(route('admin.login'))->assertOk()->getContent();

        $this->assertStringContainsString('images/favicon.png?ver=build-41', $first);
        $this->assertStringContainsString('images/favicon.png?ver=build-42', $second);
        $this->assertStringNotContainsString('build-41', $second);
    }

    public function test_the_helper_keeps_existing_query_strings_and_can_be_disabled(): void
    {
        config(['assets.version' => 'abc 123']);

        $this->assertSame(
            asset('js/admin/dialogs.js').'?ver=abc%20123',
            versioned_asset('js/admin/dialogs.js'),
        );
        $this->assertSame(
            asset('js/x.js?v=1').'&ver=abc%20123',
            versioned_asset('js/x.js?v=1'),
        );
        $this->assertSame(
            asset('js/x.js').'?ver=manual',
            versioned_asset('js/x.js', 'manual'),
        );

        config(['assets.version' => '']);
        $this->assertSame('', asset_version());
        $this->assertSame(asset('js/x.js'), versioned_asset('js/x.js'));
    }

    public function test_the_shared_variable_matches_the_helper(): void
    {
        config(['assets.version' => 'shared-7']);

        $this->assertSame('shared-7', asset_version());

        $page = $this->get(route('admin.login'))->assertOk()->getContent();
        $this->assertStringContainsString('<meta name="asset-version" content="shared-7">', $page);
    }

    private function admin(): Admin
    {
        return Admin::query()->create([
            'full_name' => 'Version Admin',
            'email' => 'version-'.Str::lower(Str::random(6)).'@tlstore.test',
            'password' => 'StrongPassword!2345',
            'role' => 'super_admin',
            'status' => 'active',
        ]);
    }
}
