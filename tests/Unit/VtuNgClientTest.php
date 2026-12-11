<?php

namespace Tests\Unit;

use App\Features\Vas\Infrastructure\Providers\VtuNgProvider;
use App\Features\Vas\Infrastructure\VtuNgClient;
use App\Models\VtuOrder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class VtuNgClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.vtu_ng.base_url' => 'https://sandbox.vtu.ng/v1',
            'services.vtu_ng.api_key' => 'vtu_sk_test_abc123',
            'services.vtu_ng.timeout' => 20,
            'services.vtu_ng.plan_field' => 'variation_code',
        ]);
    }

    public function test_purchase_posts_json_with_bearer_token_and_idempotency_key(): void
    {
        Http::fake([
            '*sandbox.vtu.ng/v1/bills/airtime*' => Http::response([
                'message' => 'Airtime purchase successful.',
                'transaction' => [
                    'reference' => 'BILL202611011820S451234',
                    'status' => 'completed',
                ],
            ], 201),
        ]);

        $result = app(VtuNgClient::class)->purchase('airtime', [
            'network' => 'mtn',
            'phone' => '08012345678',
            'amount' => 1000,
        ], '550e8400-e29b-41d4-a716-446655440000');

        $this->assertSame('delivered', $result['status']);
        $this->assertSame('BILL202611011820S451234', $result['external_id']);

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://sandbox.vtu.ng/v1/bills/airtime'
                && $request->method() === 'POST'
                && $request->hasHeader('Idempotency-Key', '550e8400-e29b-41d4-a716-446655440000')
                && $request->hasHeader('Authorization', 'Bearer vtu_sk_test_abc123')
                && $request['network'] === 'mtn'
                && $request['phone'] === '08012345678';
        });
    }

    public function test_processing_purchases_stay_pending(): void
    {
        Http::fake([
            '*sandbox.vtu.ng/v1/bills/data*' => Http::response([
                'transaction' => ['reference' => 'BILL1', 'status' => 'processing'],
            ], 201),
        ]);

        $result = app(VtuNgClient::class)->purchase('data', ['network' => 'mtn'], 'key-1');

        $this->assertTrue($result['reached']);
        $this->assertSame('pending', $result['status']);
    }

    public function test_rejected_writes_fail_so_the_reserved_debit_is_released(): void
    {
        Http::fake([
            '*sandbox.vtu.ng/v1/bills/electricity*' => Http::response([
                'error' => ['code' => 'validation_failed', 'message' => 'The meter number field is invalid.'],
            ], 422),
        ]);

        $result = app(VtuNgClient::class)->purchase('electricity', ['provider' => 'ikeko'], 'key-2');

        $this->assertTrue($result['reached']);
        $this->assertSame('failed', $result['status']);
        $this->assertSame('validation_failed', $result['code']);
        $this->assertStringContainsString('meter number', $result['message']);
    }

    public function test_in_flight_and_rate_limited_writes_stay_pending(): void
    {
        Http::fakeSequence()
            ->push(['error' => ['code' => 'idempotency_request_in_progress']], 409)
            ->push(['error' => ['code' => 'rate_limit_exceeded']], 429);

        $client = app(VtuNgClient::class);

        $this->assertSame('pending', $client->purchase('airtime', [], 'key-3')['status']);
        $this->assertSame('pending', $client->purchase('airtime', [], 'key-4')['status']);
    }

    public function test_transaction_lookup_uses_the_idempotency_key_and_404_is_not_a_failure(): void
    {
        Http::fake([
            '*sandbox.vtu.ng/v1/transactions/*' => Http::response([
                'error' => ['code' => 'not_found', 'message' => 'No such transaction.'],
            ], 404),
        ]);

        $result = app(VtuNgClient::class)->transaction('550e8400-e29b-41d4-a716-446655440000');

        $this->assertTrue($result['reached']);
        $this->assertSame('pending', $result['status']);
        $this->assertSame('not_found', $result['code']);

        Http::assertSent(fn (Request $request): bool => $request->url()
            === 'https://sandbox.vtu.ng/v1/transactions/550e8400-e29b-41d4-a716-446655440000?type=bill_payment');
    }

    public function test_transaction_lookup_maps_final_statuses(): void
    {
        Http::fake([
            '*sandbox.vtu.ng/v1/transactions/*' => Http::response([
                'transaction' => [
                    'reference' => 'BILL9',
                    'status' => ['value' => 'refunded', 'is_final' => true],
                    'token' => 'Token: 1234 5678',
                ],
            ], 200),
        ]);

        $result = app(VtuNgClient::class)->transaction('key-9');

        $this->assertSame('reversed', $result['status']);
        $this->assertSame('BILL9', $result['external_id']);
        $this->assertSame('Token: 1234 5678', $result['token']);
    }

    public function test_plan_lists_are_normalised_to_the_app_shape(): void
    {
        Http::fake([
            '*sandbox.vtu.ng/v1/bills/data-plans*' => Http::response([
                'data' => [
                    ['code' => 'sbx_mtn_1gb', 'name' => '1GB - 30 Days', 'amount' => 1200],
                    ['plan_code' => 'sbx_mtn_2gb', 'plan_name' => '2GB - 30 Days', 'price' => '2400.00'],
                    ['code' => '', 'name' => 'Broken row'],
                ],
            ], 200),
        ]);

        $result = app(VtuNgClient::class)->variations('data', 'mtn');

        $this->assertTrue($result['ok']);
        $this->assertSame([
            ['code' => 'sbx_mtn_1gb', 'name' => '1GB - 30 Days', 'amount_minor' => 120000, 'fixed_price' => true],
            ['code' => 'sbx_mtn_2gb', 'name' => '2GB - 30 Days', 'amount_minor' => 240000, 'fixed_price' => true],
        ], $result['variations']);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/bills/data-plans?network=mtn'));
    }

    public function test_provider_translates_catalog_ids_and_uses_the_stored_idempotency_key(): void
    {
        Http::fake([
            '*sandbox.vtu.ng/v1/bills/electricity*' => Http::response([
                'transaction' => ['reference' => 'BILL7', 'status' => 'processing'],
            ], 201),
        ]);

        $order = new VtuOrder([
            'service' => 'electricity',
            'service_id' => 'ikeja-electric',
            'provider' => 'vtu_ng',
            'customer_id' => '12345678901',
            'phone' => '08012345678',
            'amount_ngn_minor' => 500000,
            'request_id' => '202611271200abc',
        ]);
        $order->meta = ['provider_request_key' => 'stored-uuid-value'];

        $provider = app(VtuNgProvider::class);

        $this->assertSame('t2mobile', $provider->providerId('data', 'etisalat-data'));
        $this->assertNull($provider->providerId('data', 'spectranet'));

        $provider->purchase($order, ['meter_type' => 'prepaid', 'variation_code' => null]);

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://sandbox.vtu.ng/v1/bills/electricity'
                && $request->hasHeader('Idempotency-Key', 'stored-uuid-value')
                && $request['disco_slug'] === 'ikedc'
                && ! array_key_exists('provider', $request->data())
                && $request['meter_number'] === '12345678901'
                && $request['meter_type'] === 'prepaid'
                && $request['amount'] == 5000;
        });
    }

    public function test_airtime_uses_the_t2mobile_slug_for_9mobile(): void
    {
        Http::fake([
            '*sandbox.vtu.ng/v1/bills/airtime*' => Http::response([
                'transaction' => ['reference' => 'BILL2', 'status' => 'completed'],
            ], 201),
        ]);

        $order = $this->order('airtime', '9mobile', phone: '09012341234');
        app(VtuNgProvider::class)->purchase($order, []);

        Http::assertSent(fn (Request $request): bool => $request['network'] === 't2mobile'
            && $request['phone'] === '09012341234'
            && $request['amount'] == 1000);
    }

    public function test_cable_tv_purchase_sends_the_amount_and_a_quantity(): void
    {
        Http::fake([
            '*sandbox.vtu.ng/v1/bills/cable-tv*' => Http::response([
                'transaction' => ['reference' => 'BILL3', 'status' => 'completed'],
            ], 201),
        ]);

        $order = $this->order('tv', 'dstv', customerId: '10001234', amountMinor: 1900000);
        app(VtuNgProvider::class)->purchase($order, [
            'variation_code' => 'dstv-compact',
            'subscription_action' => 'renew',
        ]);

        Http::assertSent(function (Request $request): bool {
            return $request['provider'] === 'dstv'
                && $request['smartcard_number'] === '10001234'
                && $request['subscription_type'] === 'renew'
                && $request['variation_code'] === 'dstv-compact'
                && $request['amount'] == 19000
                && $request['quantity'] === 1;
        });
    }

    public function test_education_purchases_send_the_service_type_and_the_right_recipient(): void
    {
        Http::fake([
            '*sandbox.vtu.ng/v1/bills/education*' => Http::response([
                'transaction' => ['reference' => 'BILL4', 'status' => 'completed'],
            ], 201),
        ]);

        // A WAEC PIN is delivered to the buyer's phone number.
        app(VtuNgProvider::class)->purchase(
            $this->order('education', 'waec-registration', customerId: '08012345678', amountMinor: 1850000),
            ['variation_code' => 'waec-reg-1'],
        );
        // JAMB is bought against the candidate's profile id.
        app(VtuNgProvider::class)->purchase(
            $this->order('education', 'jamb', customerId: '12341234', amountMinor: 470000),
            ['variation_code' => 'jamb-utme'],
        );

        $sent = Http::recorded()->map(fn ($pair) => (array) $pair[0]->data())->values();

        $this->assertSame('waec', $sent[0]['provider']);
        $this->assertSame('registration', $sent[0]['service_type']);
        $this->assertSame('08012345678', $sent[0]['phone']);
        $this->assertArrayNotHasKey('profile_id', $sent[0]);
        $this->assertSame(18500, (int) $sent[0]['amount']);

        $this->assertSame('jamb', $sent[1]['provider']);
        $this->assertSame('jamb', $sent[1]['service_type']);
        $this->assertSame('12341234', $sent[1]['profile_id']);
        $this->assertArrayNotHasKey('phone', $sent[1]);
    }

    public function test_the_provider_verify_bodies_match_the_documented_contract(): void
    {
        Http::fake([
            '*sandbox.vtu.ng/v1/bills/electricity/verify-meter' => Http::response([
                'message' => 'Meter verified successfully.',
                'verification' => ['customer_name' => 'ENGR JOHN DOE'],
            ], 200),
            '*sandbox.vtu.ng/v1/bills/cable-tv/verify-smartcard' => Http::response([
                'verification' => ['customer_name' => 'JOHN DOE'],
            ], 200),
            '*sandbox.vtu.ng/v1/bills/education/verify-jamb' => Http::response([
                'verification' => ['customer_name' => 'Sandbox Student'],
            ], 200),
        ]);

        $provider = app(VtuNgProvider::class);

        $this->assertSame('ENGR JOHN DOE', $provider->verify('electricity', 'ikeja-electric', '12345671234', 'postpaid')['customer_name']);
        $this->assertSame('JOHN DOE', $provider->verify('tv', 'gotv', '10001234')['customer_name']);
        $this->assertSame('Sandbox Student', $provider->verify('education', 'jamb', '12341234', 'jamb-utme')['customer_name']);

        $sent = Http::recorded()->map(fn ($pair) => (array) $pair[0]->data())->values();

        $this->assertSame(['disco_slug' => 'ikedc', 'meter_number' => '12345671234', 'meter_type' => 'postpaid'], $sent[0]);
        $this->assertSame(['provider' => 'gotv', 'smartcard_number' => '10001234'], $sent[1]);
        $this->assertSame(['provider' => 'jamb', 'profile_id' => '12341234', 'variation_code' => 'jamb-utme'], $sent[2]);
    }

    public function test_verification_reports_the_upstream_validation_message(): void
    {
        Http::fake([
            '*sandbox.vtu.ng/v1/bills/electricity/verify-meter' => Http::response([
                'message' => 'The given data was invalid.',
                'errors' => ['meter_number' => ['The meter number field must be 11 digits.']],
            ], 422),
        ]);

        $result = app(VtuNgProvider::class)->verify('electricity', 'eko-electric', '123', 'prepaid');

        $this->assertFalse($result['ok']);
        $this->assertNull($result['customer_name']);
        $this->assertSame('The meter number field must be 11 digits.', $result['message']);
    }

    public function test_a_prepaid_electricity_token_and_its_units_reach_the_receipt(): void
    {
        Http::fake([
            '*sandbox.vtu.ng/v1/bills/electricity' => Http::response([
                'message' => 'Your electricity token has been generated. Please load it on your meter.',
                'transaction' => [
                    'reference' => 'BILL202605090835A220789',
                    'status' => ['value' => 'completed', 'is_final' => true],
                    'metadata' => [
                        'meter_number' => '1234567890',
                        'meter_type' => 'prepaid',
                        'electricity_token' => '1234 5678 9012 3456 7890',
                        'electricity_units' => '45.0',
                    ],
                ],
            ], 201),
        ]);

        $result = app(VtuNgProvider::class)->purchase(
            $this->order('electricity', 'ikeja-electric', amountMinor: 500000),
            ['meter_type' => 'prepaid', 'variation_code' => null],
        );

        $this->assertSame('delivered', $result['status']);
        $this->assertSame('1234 5678 9012 3456 7890 (45.0 units)', $result['token']);
    }

    public function test_education_exam_pins_become_the_order_token(): void
    {
        Http::fake([
            '*sandbox.vtu.ng/v1/bills/education' => Http::response([
                'transaction' => [
                    'reference' => 'BILL202605090841A410333',
                    'status' => ['value' => 'completed', 'is_final' => true],
                    'education_exam_pins' => [
                        'pins' => [
                            ['serial' => '1234567890123', 'pin' => '1234567890123456'],
                            ['serial' => '1234567890124', 'pin' => '6543210987654321'],
                        ],
                    ],
                ],
            ], 201),
        ]);

        $result = app(VtuNgProvider::class)->purchase(
            $this->order('education', 'waec', customerId: '08012345678', amountMinor: 450000),
            ['variation_code' => 'waec-1'],
        );

        $this->assertSame(
            "PIN 1234567890123456 (serial 1234567890123)\nPIN 6543210987654321 (serial 1234567890124)",
            $result['token'],
        );
    }

    private function order(
        string $service,
        string $serviceId,
        string $customerId = '12345678901',
        ?string $phone = null,
        int $amountMinor = 100000,
        string $requestKey = 'stored-uuid-value',
    ): VtuOrder {
        $order = new VtuOrder([
            'service' => $service,
            'service_id' => $serviceId,
            'provider' => 'vtu_ng',
            'customer_id' => $customerId,
            'phone' => $phone ?? '08012345678',
            'amount_ngn_minor' => $amountMinor,
            'request_id' => '202611271200abc',
        ]);
        $order->meta = ['provider_request_key' => $requestKey];

        return $order;
    }
}
