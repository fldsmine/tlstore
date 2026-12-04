<?php

namespace Tests\Unit;

use App\Features\Vas\Infrastructure\VtpassClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class VtpassClientTest extends TestCase
{
    public function test_documented_api_root_is_used_without_duplicating_api_path(): void
    {
        config([
            'services.vtpass.base_url' => 'https://vtpass.com/api/',
            'services.vtpass.api_key' => 'test-api-key',
            'services.vtpass.public_key' => 'test-public-key',
            'services.vtpass.secret_key' => 'test-secret-key',
        ]);

        Http::fakeSequence()
            ->push([
                'content' => [
                    'variations' => [[
                        'variation_code' => 'mtn-100',
                        'name' => 'MTN 100MB',
                        'variation_amount' => '100.00',
                        'fixedPrice' => 'Yes',
                    ]],
                ],
            ])
            ->push(['code' => '000', 'content' => ['Customer_Name' => 'Test Customer']])
            ->push([
                'code' => '000',
                'response_description' => 'TRANSACTION SUCCESSFUL',
                'content' => ['transactions' => ['status' => 'delivered', 'transactionId' => 'txn-1']],
            ])
            ->push([
                'code' => '000',
                'response_description' => 'TRANSACTION SUCCESSFUL',
                'content' => ['transactions' => ['status' => 'delivered', 'transactionId' => 'txn-1']],
            ]);

        $client = app(VtpassClient::class);
        $this->assertTrue($client->variations('mtn-data')['ok']);
        $this->assertTrue($client->verify('ikeja-electric', '1234567890', 'prepaid')['ok']);
        $this->assertSame('delivered', $client->purchase([
            'request_id' => 'test-vas-request-1',
            'serviceID' => 'mtn',
            'phone' => '08012345678',
            'amount' => 100,
        ])['status']);
        $this->assertSame('delivered', $client->requery('test-vas-request-1')['status']);

        foreach ([
            ['GET', 'https://vtpass.com/api/service-variations?serviceID=mtn-data'],
            ['POST', 'https://vtpass.com/api/merchant-verify'],
            ['POST', 'https://vtpass.com/api/pay'],
            ['POST', 'https://vtpass.com/api/requery'],
        ] as [$method, $url]) {
            Http::assertSent(static fn (Request $request): bool =>
                $request->method() === $method && $request->url() === $url
            );
        }
    }

    public function test_invalid_purchase_credentials_return_a_failed_outcome(): void
    {
        config([
            'services.vtpass.base_url' => 'https://vtpass.com/api/',
            'services.vtpass.api_key' => 'test-api-key',
            'services.vtpass.secret_key' => 'test-secret-key',
        ]);
        Http::fake([
            'https://vtpass.com/api/pay' => Http::response([
                'code' => '087',
                'response_description' => 'INVALID CREDENTIALS',
            ], 401),
        ]);

        $result = app(VtpassClient::class)->purchase([
            'request_id' => 'test-vas-request-auth',
            'serviceID' => 'mtn',
            'phone' => '08012345678',
            'amount' => 100,
        ]);

        $this->assertTrue($result['reached']);
        $this->assertSame('failed', $result['status']);
        $this->assertSame('087', $result['code']);
        Http::assertSent(static fn (Request $request): bool =>
            $request->method() === 'POST'
            && $request->url() === 'https://vtpass.com/api/pay'
            && $request->hasHeader('secret-key', 'test-secret-key')
        );
    }
}
