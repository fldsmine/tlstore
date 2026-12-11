<?php

namespace Tests\Feature;

use App\Models\Country;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The app's VAS screens against VTU.ng's live request contract.
 *
 * The app only knows the catalogue ids it shows (`ikeja-electric`,
 * `etisalat-data`, `waec-registration`); VTU.ng addresses the same billers by
 * its own slugs (`ikedc`, `t2mobile`, `waec`) and, for electricity, in a
 * `disco_slug` field instead of `provider`. Getting that wrong is not silent:
 * a live key answers 422 "The disco slug field is required" on the Verify
 * Recipient button, which is exactly what this file locks down.
 */
class VasVtuNgContractTest extends TestCase
{
    use RefreshDatabase;

    private ?User $member = null;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.vtpass.api_key' => null,
            'services.vtpass.secret_key' => null,
            'services.vtpass.public_key' => null,
            'services.vtu_ng.base_url' => 'https://api.vtu.ng/v1',
            'services.vtu_ng.api_key' => 'vtu_sk_live_test',
            'services.vtu_ng.plan_field' => 'variation_code',
        ]);

        Country::query()->firstOrCreate(['code' => 'NG'], [
            'name' => 'Nigeria',
            'default_currency' => 'NGN',
            'is_available' => true,
        ]);

        $this->setting('vas.enabled', true);
        $this->setting('vas.provider', 'vtu_ng');
    }

    // -----------------------------------------------------------------------
    // Verification (the reported failure)
    // -----------------------------------------------------------------------

    public function test_electricity_verification_sends_the_disco_slug_instead_of_a_provider(): void
    {
        Http::fake([
            '*api.vtu.ng/v1/bills/electricity/verify-meter' => Http::response([
                'message' => 'Meter verified successfully.',
                'verification' => [
                    'customer_name' => 'ENGR JOHN DOE',
                    'meter_number' => '12345671234',
                    'meter_type' => 'prepaid',
                ],
            ], 200),
        ]);

        $this->actingAs($this->member(), 'sanctum')
            ->postJson('/api/v1/vas/verify', [
                'service' => 'electricity',
                'service_id' => 'ikeja-electric',
                'customer_id' => '12345671234',
                'type' => 'prepaid',
            ])
            ->assertOk()
            ->assertJsonPath('data.verified', true)
            ->assertJsonPath('data.customer_name', 'ENGR JOHN DOE');

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://api.vtu.ng/v1/bills/electricity/verify-meter'
                && $request['disco_slug'] === 'ikedc'
                && ! array_key_exists('provider', $request->data())
                && $request['meter_number'] === '12345671234'
                && $request['meter_type'] === 'prepaid';
        });
    }

    public function test_every_supported_disco_maps_to_its_vtu_ng_slug(): void
    {
        Http::fake([
            '*api.vtu.ng/v1/bills/electricity/verify-meter' => Http::response([
                'verification' => ['customer_name' => 'METER OWNER'],
            ], 200),
        ]);

        $expected = [
            'ikeja-electric' => 'ikedc',
            'eko-electric' => 'ekedc',
            'abuja-electric' => 'aedc',
            'kano-electric' => 'kedco',
            'portharcourt-electric' => 'phed',
            'jos-electric' => 'jed',
            'ibadan-electric' => 'ibedc',
            'kaduna-electric' => 'kaedco',
            'enugu-electric' => 'eedc',
            'benin-electric' => 'bedc',
        ];

        foreach (array_keys($expected) as $disco) {
            $this->actingAs($this->member(), 'sanctum')
                ->postJson('/api/v1/vas/verify', [
                    'service' => 'electricity',
                    'service_id' => $disco,
                    'customer_id' => '12345671234',
                    'type' => 'postpaid',
                ])
                ->assertOk();
        }

        $slugs = Http::recorded()
            ->map(fn ($pair) => $pair[0]['disco_slug'] ?? null)
            ->filter()
            ->values()
            ->all();

        $this->assertSame(array_values($expected), $slugs);
    }

    public function test_cable_tv_verification_sends_the_provider_and_smartcard_number(): void
    {
        Http::fake([
            '*api.vtu.ng/v1/bills/cable-tv/verify-smartcard' => Http::response([
                'verification' => ['customer_name' => 'JOHN DOE', 'current_bouquet' => 'DStv Compact'],
            ], 200),
        ]);

        $this->actingAs($this->member(), 'sanctum')
            ->postJson('/api/v1/vas/verify', [
                'service' => 'tv',
                'service_id' => 'dstv',
                'customer_id' => '10001234',
            ])
            ->assertOk()
            ->assertJsonPath('data.customer_name', 'JOHN DOE');

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.vtu.ng/v1/bills/cable-tv/verify-smartcard'
            && $request['provider'] === 'dstv'
            && $request['smartcard_number'] === '10001234');
    }

    public function test_jamb_verification_sends_the_profile_id_and_the_item_being_bought(): void
    {
        Http::fake([
            '*api.vtu.ng/v1/bills/education/verify-jamb' => Http::response([
                'verification' => ['customer_name' => 'Sandbox Student', 'exam_type' => 'UTME'],
            ], 200),
        ]);

        $this->actingAs($this->member(), 'sanctum')
            ->postJson('/api/v1/vas/verify', [
                'service' => 'education',
                'service_id' => 'jamb',
                'customer_id' => '12341234',
                'type' => 'jamb-utme',
            ])
            ->assertOk()
            ->assertJsonPath('data.customer_name', 'Sandbox Student');

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.vtu.ng/v1/bills/education/verify-jamb'
            && $request['profile_id'] === '12341234'
            && $request['variation_code'] === 'jamb-utme');
    }

    public function test_a_validation_rejection_is_shown_to_the_member_verbatim(): void
    {
        Http::fake([
            '*api.vtu.ng/v1/bills/electricity/verify-meter' => Http::response([
                'message' => 'The disco slug field is required.',
                'errors' => ['disco_slug' => ['The disco slug field is required.']],
            ], 422),
        ]);

        $this->actingAs($this->member(), 'sanctum')
            ->postJson('/api/v1/vas/verify', [
                'service' => 'electricity',
                'service_id' => 'ikeja-electric',
                'customer_id' => '12345671234',
                'type' => 'prepaid',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'The disco slug field is required.');
    }

    // -----------------------------------------------------------------------
    // Catalogue
    // -----------------------------------------------------------------------

    public function test_the_catalogue_hides_billers_vtu_ng_does_not_sell(): void
    {
        $services = collect($this->getJson('/api/v1/vas/catalog', $this->headers())->assertOk()->json('data.services'))
            ->keyBy('key');

        $this->assertSame(
            ['mtn', 'glo', 'airtel', '9mobile'],
            array_column($services['airtime']['providers'], 'id'),
        );
        $this->assertNotContains('showmax', array_column($services['tv']['providers'], 'id'));
        $this->assertSame(
            ['mtn-data', 'glo-data', 'airtel-data', 'etisalat-data', 'smile-direct'],
            array_column($services['data']['providers'], 'id'),
        );
    }

    public function test_data_plans_are_listed_by_network_and_9mobile_uses_its_vtu_ng_slug(): void
    {
        Http::fake([
            '*api.vtu.ng/v1/bills/data-plans*' => Http::response([
                'data' => [
                    ['variation_code' => 'mtn-1gb-350', 'name' => 'MTN 1GB Daily', 'amount' => 350, 'fixed_price' => true],
                ],
            ], 200),
        ]);

        $this->getJson('/api/v1/vas/services/data/plans?service_id=etisalat-data', $this->headers())
            ->assertOk()
            ->assertJsonPath('data.plans.0.code', 'mtn-1gb-350')
            ->assertJsonPath('data.plans.0.amount_minor', 35000);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/bills/data-plans?network=t2mobile'));
    }

    public function test_education_plans_are_split_by_service_type(): void
    {
        Http::fake([
            '*api.vtu.ng/v1/bills/education-plans*' => Http::response([
                'data' => [
                    ['variation_code' => 'waec-reg-1', 'name' => 'WAEC Registration', 'amount' => 18500],
                ],
            ], 200),
        ]);

        $this->getJson('/api/v1/vas/services/education/plans?service_id=waec-registration', $this->headers())
            ->assertOk()
            ->assertJsonPath('data.plans.0.code', 'waec-reg-1');

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/bills/education-plans?')
            && str_contains($request->url(), 'provider=waec')
            && str_contains($request->url(), 'service_type=registration'));
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /** @return array<string,string> */
    private function headers(): array
    {
        return ['Authorization' => 'Bearer '.$this->member()->createToken('vas-test')->plainTextToken];
    }

    private function member(): User
    {
        if ($this->member !== null) {
            return $this->member;
        }

        return $this->member = User::query()->create([
            'full_name' => 'VAS Member',
            'username' => 'vas_'.Str::lower(Str::random(8)),
            'email' => 'vas_'.Str::lower(Str::random(8)).'@tlstore.test',
            'country_code' => 'NG',
            'password' => 'StrongPassword!2345',
            'status' => 'active',
        ]);
    }

    private function setting(string $key, mixed $value): SystemSetting
    {
        return SystemSetting::query()->updateOrCreate(
            ['setting_key' => $key],
            ['value' => $value, 'is_public' => false],
        );
    }
}
