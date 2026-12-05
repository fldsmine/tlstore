<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The VTU.ng webhook is authenticated by the HMAC of the raw body, not a shared header. */
class VtuNgWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.vtu_ng.webhook_secret' => 'whsec_test_123']);
    }

    public function test_a_missing_or_wrong_signature_is_rejected(): void
    {
        $payload = ['event' => 'transaction.completed', 'data' => ['idempotency_key' => 'k-1']];

        $this->postJson(route('api.v1.vas.vtu-ng.webhook'), $payload)
            ->assertStatus(401);

        $this->postJson(route('api.v1.vas.vtu-ng.webhook'), $payload, [
            'X-VTU-Signature-256' => 'sha256='.hash_hmac('sha256', 'something else', 'whsec_test_123'),
        ])->assertStatus(401);
    }

    public function test_a_signed_event_for_an_unknown_order_is_acknowledged(): void
    {
        $body = json_encode([
            'event' => 'transaction.completed',
            'data' => ['idempotency_key' => 'no-such-key', 'reference' => 'BILL404'],
        ], JSON_THROW_ON_ERROR);

        $this->call(
            'POST',
            route('api.v1.vas.vtu-ng.webhook'),
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_VTU_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'whsec_test_123'),
            ],
            $body,
        )->assertOk()->assertJson(['received' => true, 'status' => 'unknown_order']);
    }

    public function test_the_route_is_unavailable_without_a_webhook_secret(): void
    {
        config(['services.vtu_ng.webhook_secret' => null]);

        $this->postJson(route('api.v1.vas.vtu-ng.webhook'), ['event' => 'ping'])
            ->assertStatus(503);
    }
}
