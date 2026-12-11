<?php

namespace Tests\Feature;

use App\Models\SystemSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * `php artisan vas:check` is the read-only sweep an operator runs after a
 * provider switch or a key rotation: every biller of every service, against the
 * live contract, without buying anything.
 */
class VasCheckCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.vtpass.api_key' => null,
            'services.vtpass.secret_key' => null,
            'services.vtpass.public_key' => null,
            'services.vtu_ng.base_url' => 'https://api.vtu.ng/v1',
            'services.vtu_ng.api_key' => 'vtu_sk_live_test',
        ]);

        SystemSetting::query()->updateOrCreate(['setting_key' => 'vas.enabled'], ['value' => true, 'is_public' => false]);
        SystemSetting::query()->updateOrCreate(['setting_key' => 'vas.provider'], ['value' => 'vtu_ng', 'is_public' => false]);
    }

    public function test_it_checks_plans_and_recipients_without_buying_anything(): void
    {
        Http::fake([
            '*api.vtu.ng/v1/bills/data-plans*' => Http::response([
                'data' => [['variation_code' => 'mtn-1gb-350', 'name' => 'MTN 1GB Daily', 'amount' => 350]],
            ], 200),
            '*api.vtu.ng/v1/bills/cable-packages*' => Http::response([
                'data' => [['variation_code' => 'dstv-compact', 'name' => 'DStv Compact', 'amount' => 19000]],
            ], 200),
            '*api.vtu.ng/v1/bills/education-plans*' => Http::response([
                'data' => [['variation_code' => 'waec-1', 'name' => 'WAEC Result Checker', 'amount' => 4500]],
            ], 200),
            '*api.vtu.ng/v1/bills/electricity/verify-meter' => Http::response([
                'verification' => ['customer_name' => 'ENGR JOHN DOE'],
            ], 200),
            '*api.vtu.ng/v1/bills/cable-tv/verify-smartcard' => Http::response([
                'verification' => ['customer_name' => 'JOHN DOE'],
            ], 200),
        ]);

        $this->artisan('vas:check', [
            '--meter' => '12345671234',
            '--smartcard' => '10001234',
        ])->assertSuccessful();

        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST'
            && ! str_contains($request->url(), 'verify'));

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/bills/data-plans?network=mtn'));
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/bills/cable-packages?provider=gotv'));
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/bills/education-plans?')
            && str_contains($request->url(), 'service_type=result_checker'));
        Http::assertSent(fn (Request $request): bool => $request['disco_slug'] === 'ikedc'
            && $request['meter_type'] === 'prepaid');
    }

    public function test_a_rejected_plan_list_fails_the_check(): void
    {
        Http::fake([
            '*api.vtu.ng/v1/bills/data-plans*' => Http::response([
                'error' => ['code' => 'kyc_tier_insufficient', 'message' => 'Your account is not eligible for this service.'],
            ], 403),
        ]);

        $this->artisan('vas:check', ['--service' => ['data']])
            ->expectsOutputToContain('check(s) failed')
            ->assertExitCode(1);
    }

    public function test_it_refuses_to_run_without_a_configured_provider(): void
    {
        config(['services.vtu_ng.api_key' => null]);

        $this->artisan('vas:check')
            ->expectsOutputToContain('No VAS provider is configured')
            ->assertExitCode(1);
    }
}
