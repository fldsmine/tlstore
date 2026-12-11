<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\SystemSetting;
use App\Features\Vas\Application\VasCatalogService;
use App\Features\Vas\Application\VasProviderRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Admin chooses which VAS upstream fulfils purchases; only providers with
 * credentials are offered, and orders stay pinned to the provider that took
 * them even after a switch.
 */
class VasProviderSwitchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setting('vas.enabled', true);
        config([
            'services.vtpass.api_key' => null,
            'services.vtpass.secret_key' => null,
            'services.vtpass.public_key' => null,
            'services.vtu_ng.api_key' => null,
        ]);
    }

    public function test_only_configured_providers_are_selectable(): void
    {
        $this->assertSame([], VasProviderRegistry::optionLabels());

        config(['services.vtpass.api_key' => 'api', 'services.vtpass.secret_key' => 'secret', 'services.vtpass.public_key' => 'public']);
        $this->assertSame(['vtpass' => 'VTpass'], VasProviderRegistry::optionLabels());

        config(['services.vtu_ng.api_key' => 'vtu_sk_test_x']);
        $this->assertSame(['vtpass' => 'VTpass', 'vtu_ng' => 'VTU.ng'], VasProviderRegistry::optionLabels());
    }

    public function test_the_admin_choice_decides_the_active_provider(): void
    {
        config(['services.vtpass.api_key' => 'api', 'services.vtpass.secret_key' => 'secret', 'services.vtpass.public_key' => 'public']);
        config(['services.vtu_ng.api_key' => 'vtu_sk_test_x']);

        $registry = app(VasProviderRegistry::class);
        $this->assertSame('vtpass', $registry->activeKey());

        $this->setting('vas.provider', 'vtu_ng');
        $this->assertSame('vtu_ng', app(VasProviderRegistry::class)->activeKey());

        $catalog = app(VasCatalogService::class)->catalog();
        $this->assertSame('vtu_ng', $catalog['provider']);
        $this->assertSame('VTU.ng', $catalog['provider_label']);
        $this->assertTrue($catalog['provider_ready'] === true);
    }

    public function test_a_selection_without_credentials_falls_back_to_a_configured_provider(): void
    {
        config(['services.vtpass.api_key' => 'api', 'services.vtpass.secret_key' => 'secret', 'services.vtpass.public_key' => 'public']);
        $this->setting('vas.provider', 'vtu_ng');

        $this->assertSame('vtpass', app(VasProviderRegistry::class)->activeKey());
    }

    public function test_catalog_hides_billers_the_active_provider_does_not_sell(): void
    {
        config(['services.vtu_ng.api_key' => 'vtu_sk_test_x']);
        $this->setting('vas.provider', 'vtu_ng');

        $catalog = app(VasCatalogService::class)->catalog();
        $data = collect($catalog['services'])->firstWhere('key', 'data');
        $ids = array_column($data['providers'], 'id');

        $this->assertContains('mtn-data', $ids);
        // VTU.ng sells Smile under its own `smile` network, so it stays; there
        // is no Spectranet network upstream, so that biller is hidden.
        $this->assertContains('smile-direct', $ids);
        $this->assertNotContains('spectranet', $ids);
    }

    public function test_settings_screen_lists_the_configured_providers(): void
    {
        config(['services.vtu_ng.api_key' => 'vtu_sk_test_x']);

        $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.settings.index', ['tab' => 'vas']))
            ->assertOk()
            ->assertSee('Active provider')
            ->assertSee('VTU.ng')
            ->assertDontSee('>VTpass<', false);
    }

    public function test_the_switch_persists_through_the_settings_screen(): void
    {
        config(['services.vtpass.api_key' => 'api', 'services.vtpass.secret_key' => 'secret', 'services.vtpass.public_key' => 'public']);
        config(['services.vtu_ng.api_key' => 'vtu_sk_test_x']);

        $this->actingAs($this->admin(), 'admin')
            ->patch(route('admin.settings.update'), [
                'tab' => 'vas',
                'values' => ['vas::provider' => 'vtu_ng'],
            ])
            ->assertRedirect(route('admin.settings.index', ['tab' => 'vas']));

        $this->assertSame('vtu_ng', SystemSetting::query()->where('setting_key', 'vas.provider')->first()?->value);
    }

    private function setting(string $key, mixed $value): SystemSetting
    {
        return SystemSetting::query()->updateOrCreate(
            ['setting_key' => $key],
            ['value' => $value, 'is_public' => false],
        );
    }

    private function admin(): Admin
    {
        return Admin::query()->create([
            'full_name' => 'Super Admin',
            'email' => 'super-'.\Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(6)).'@tlstore.test',
            'password' => 'StrongPassword!2345',
            'role' => 'super_admin',
            'status' => 'active',
        ]);
    }
}
