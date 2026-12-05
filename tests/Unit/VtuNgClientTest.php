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

        $this->assertSame('9mobile', $provider->providerId('data', 'etisalat-data'));
        $this->assertNull($provider->providerId('data', 'smile-direct'));

        $provider->purchase($order, ['meter_type' => 'prepaid', 'variation_code' => null]);

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://sandbox.vtu.ng/v1/bills/electricity'
                && $request->hasHeader('Idempotency-Key', 'stored-uuid-value')
                && $request['provider'] === 'ikeja-electric'
                && $request['meter_number'] === '12345678901'
                && $request['meter_type'] === 'prepaid'
                && $request['amount'] == 5000;
        });
    }
}
