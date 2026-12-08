<?php

namespace Tests\Feature;

use App\Application\Mail\BrevoTransport;
use App\Application\Settings\EnvironmentSettingsSchema;
use App\Features\Notifications\Services\NotificationTemplateService;
use App\Models\Admin;
use App\Models\Country;
use App\Models\Notification;
use App\Models\NotificationDelivery;
use App\Models\NotificationTemplate;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\UserNotificationPreference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

/**
 * Brevo is the platform's mail provider. Its dashboard key (`xkeysib-…`) is an
 * API key, so the mailer posts to https://api.brevo.com/v3/smtp/email instead of
 * an SMTP relay; these tests pin the payload Brevo receives, the reason it gives
 * back when it refuses, and that the notification pipeline actually uses it.
 */
class BrevoMailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Country::query()->firstOrCreate(['code' => 'NG'], [
            'name' => 'Nigeria',
            'default_currency' => 'NGN',
            'is_available' => true,
        ]);
    }

    public function test_the_brevo_mailer_resolves_to_the_brevo_transport(): void
    {
        config(['mail.mailers.brevo.api_key' => 'xkeysib-test-key']);

        $transport = Mail::mailer('brevo')->getSymfonyTransport();

        $this->assertInstanceOf(BrevoTransport::class, $transport);
        $this->assertSame('https://api.brevo.com/v3/smtp/email', $transport->endpoint());
    }

    public function test_the_base_url_accepts_the_bare_host_the_v3_form_and_a_trailing_slash(): void
    {
        $this->assertSame('https://api.brevo.com/v3/smtp/email', (new BrevoTransport('key'))->endpoint());
        $this->assertSame('https://api.brevo.com/v3/smtp/email', (new BrevoTransport('key', 'https://api.brevo.com/'))->endpoint());
        $this->assertSame('https://api.brevo.com/v3/smtp/email', (new BrevoTransport('key', 'https://api.brevo.com/v3'))->endpoint());
        $this->assertSame('https://eu.proxy.test/v3/smtp/email', (new BrevoTransport('key', ' https://eu.proxy.test '))->endpoint());
    }

    public function test_a_mail_is_posted_to_the_brevo_transactional_api(): void
    {
        Http::fake([
            'api.brevo.com/*' => Http::response(['messageId' => '<20261127.1@smtp-relay.mailin.fr>'], 201),
        ]);
        config(['mail.mailers.brevo.api_key' => 'xkeysib-test-key']);

        Mail::mailer('brevo')->html('<p>Hello <strong>Ada</strong></p>', function ($message): void {
            $message->to('ada@example.test', 'Ada Okafor')
                ->cc('ops@example.test')
                ->bcc('audit@example.test')
                ->replyTo('support@example.test', 'TLStore Support')
                ->subject('Your withdrawal was paid')
                ->from('hello@tlstore.test', 'TLStore');

            $message->attachData('receipt-body', 'receipt.txt');
            $message->getHeaders()->addTextHeader('X-Notification', 'withdrawal-paid');
        });

        Http::assertSent(function (Request $request): bool {
            $body = (array) $request->data();

            return $request->url() === 'https://api.brevo.com/v3/smtp/email'
                && $request->hasHeader('api-key', 'xkeysib-test-key')
                && $request->hasHeader('accept', 'application/json')
                && $body['sender'] === ['email' => 'hello@tlstore.test', 'name' => 'TLStore']
                && $body['to'] === [['email' => 'ada@example.test', 'name' => 'Ada Okafor']]
                && $body['cc'] === [['email' => 'ops@example.test']]
                && $body['bcc'][0]['email'] === 'audit@example.test'
                && $body['replyTo'] === ['email' => 'support@example.test', 'name' => 'TLStore Support']
                && $body['subject'] === 'Your withdrawal was paid'
                && str_contains((string) $body['htmlContent'], 'Hello <strong>Ada</strong>')
                && $body['attachment'][0]['name'] === 'receipt.txt'
                && base64_decode($body['attachment'][0]['content']) === 'receipt-body'
                && $body['headers']['X-Notification'] === 'withdrawal-paid';
        });
    }

    public function test_a_text_only_mail_is_sent_as_text_content(): void
    {
        Http::fake(['api.brevo.com/*' => Http::response(['messageId' => '<1@x>'], 201)]);
        config(['mail.mailers.brevo.api_key' => 'xkeysib-test-key']);

        Mail::mailer('brevo')->raw('Plain body for the member.', function ($message): void {
            $message->to('ada@example.test')->subject('Plain')->from('hello@tlstore.test', 'TLStore');
        });

        Http::assertSent(function (Request $request): bool {
            $body = (array) $request->data();

            return ($body['textContent'] ?? null) === 'Plain body for the member.';
        });
    }

    public function test_brevo_refusals_surface_the_api_reason(): void
    {
        Http::fake([
            'api.brevo.com/*' => Http::response([
                'code' => 'unauthorized',
                'message' => 'Key not found',
            ], 401),
        ]);
        config(['mail.mailers.brevo.api_key' => 'xkeysib-revoked']);

        try {
            Mail::mailer('brevo')->raw('Body', function ($message): void {
                $message->to('ada@example.test')->subject('Subject')->from('hello@tlstore.test', 'TLStore');
            });

            $this->fail('A refused Brevo send must raise a transport exception.');
        } catch (TransportException $error) {
            $this->assertStringContainsString('Brevo refused the message', $error->getMessage());
            $this->assertStringContainsString('HTTP 401 unauthorized', $error->getMessage());
            $this->assertStringContainsString('Key not found', $error->getMessage());
            $this->assertStringContainsString('BREVO_API_KEY', $error->getMessage());
            $this->assertStringNotContainsString('xkeysib-revoked', $error->getMessage());
        }
    }

    public function test_a_missing_api_key_fails_before_any_request_is_sent(): void
    {
        Http::fake();
        config(['mail.mailers.brevo.api_key' => null]);

        try {
            Mail::mailer('brevo')->raw('Body', function ($message): void {
                $message->to('ada@example.test')->subject('Subject')->from('hello@tlstore.test', 'TLStore');
            });

            $this->fail('Sending without a Brevo key must fail loudly.');
        } catch (TransportException $error) {
            $this->assertStringContainsString('BREVO_API_KEY', $error->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_notification_email_is_delivered_through_brevo_when_it_is_the_selected_mailer(): void
    {
        Http::fake(['api.brevo.com/*' => Http::response(['messageId' => '<2@x>'], 201)]);
        config(['mail.mailers.brevo.api_key' => 'xkeysib-test-key']);

        SystemSetting::set('notifications.email.enabled', ['enabled' => true], false);
        SystemSetting::set('notifications.email.mailer', 'brevo', false);
        SystemSetting::set('notifications.email.from_address', 'hello@tlstore.test', false);
        SystemSetting::set('notifications.email.from_name', 'TLStore', false);

        $user = User::factory()->create(['full_name' => 'Ada Member']);
        UserNotificationPreference::query()->create([
            'user_id' => $user->id,
            'category' => 'reviews',
            'push_enabled' => true,
            'email_enabled' => true,
        ]);

        $template = NotificationTemplate::query()->create([
            'act' => 'review_decision',
            'name' => 'App review decision',
            'subject' => 'Review update',
            'email_body' => '<p>Hello {{fullname}}, your review was approved.</p>',
            'email_status' => true,
            'firebase_status' => false,
            'sms_status' => false,
            'shortcodes' => ['fullname' => 'Fullname'],
        ]);

        $notification = Notification::withoutEvents(static fn (): Notification => Notification::query()->create([
            'user_id' => $user->id,
            'notification_key' => 'brevo-mail-'.Str::uuid(),
            'type' => 'review_decision',
            'title' => 'Review approved: Sample App',
            'body' => 'Your review was approved.',
            'data' => ['app_name' => 'Sample App'],
        ]));

        app(NotificationTemplateService::class)->sendNotificationEmail($notification, $template);

        $delivery = NotificationDelivery::query()->where('notification_id', $notification->id)->first();
        $this->assertNotNull($delivery);
        $this->assertSame('brevo', $delivery->provider);
        $this->assertSame('sent', $delivery->status);

        Http::assertSent(function (Request $request) use ($user): bool {
            $body = (array) $request->data();

            return $request->url() === 'https://api.brevo.com/v3/smtp/email'
                && $body['to'][0]['email'] === $user->email
                && $body['sender'] === ['email' => 'hello@tlstore.test', 'name' => 'TLStore']
                && str_contains((string) $body['htmlContent'], 'Hello Ada Member, your review was approved.');
        });
    }

    public function test_the_environment_console_exposes_the_brevo_credentials(): void
    {
        $sections = EnvironmentSettingsSchema::sections();
        $brevo = $sections['mail']['providers']['brevo'];

        $this->assertSame('Brevo', $brevo['label']);
        $this->assertSame(['BREVO_API_KEY'], $brevo['required']);
        // The key is write-only in the console: it is masked on read and only
        // written to .env when a new value is submitted.
        $this->assertSame('secret', $brevo['keys']['BREVO_API_KEY']['type']);
        $this->assertSame('https://api.brevo.com', $brevo['keys']['BREVO_BASE_URL']['default']);
        $this->assertSame('integer', $brevo['keys']['BREVO_TIMEOUT']['type']);
    }

    public function test_the_notifications_console_lists_brevo_and_reports_its_credential_state(): void
    {
        $response = $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.notifications.index'))
            ->assertOk();

        $response->assertSee('Brevo · Needs server credentials', false);

        config(['mail.mailers.brevo.api_key' => 'xkeysib-test-key']);

        $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.notifications.index'))
            ->assertOk()
            ->assertSee('Brevo · Configured', false);
    }

    private function admin(): Admin
    {
        return Admin::query()->create([
            'full_name' => 'Brevo Admin',
            'email' => 'brevo-'.Str::lower(Str::random(6)).'@tlstore.test',
            'password' => 'StrongPassword!2345',
            'role' => 'super_admin',
            'status' => 'active',
        ]);
    }
}
