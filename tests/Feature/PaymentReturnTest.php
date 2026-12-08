<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The hosted-gateway return bridge has to work for both surfaces.
 *
 * It used to answer every browser with a 302 to `trustlens://…`, which only a
 * phone can open — a desktop customer who paid was left on a dead page. The
 * bridge now offers the app scheme and, when nothing answers it, continues in
 * the web app on `/topup?intent=<id>`.
 */
class PaymentReturnTest extends TestCase
{
    public function test_the_bridge_rejects_a_missing_or_invalid_intent(): void
    {
        $this->get('/payments/return')->assertNotFound();
        $this->get('/payments/return?intent_id=abc')->assertNotFound();
        $this->get('/payments/return?intent_id=0')->assertNotFound();
    }

    public function test_the_bridge_offers_the_app_scheme_and_the_web_app(): void
    {
        config(['app.web_url' => 'https://web.tlstore.org']);

        $response = $this->get('/payments/return?intent_id=42');

        $response->assertOk();
        $response->assertSee('trustlens://payment-return?intent_id=42', false);
        $response->assertSee('https://web.tlstore.org/topup?intent=42', false);
        $response->assertSee('Open the app', false);
        $response->assertSee('Continue in the browser', false);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_the_bridge_falls_back_to_the_api_host_when_the_web_app_is_unset(): void
    {
        config(['app.web_url' => '', 'app.url' => 'https://api.tlstore.org']);

        $this->get('/payments/return?intent_id=7')
            ->assertOk()
            ->assertSee('https://api.tlstore.org/topup?intent=7', false);
    }
}
