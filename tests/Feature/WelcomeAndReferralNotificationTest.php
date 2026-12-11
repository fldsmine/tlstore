<?php

namespace Tests\Feature;

use App\Application\Actions\Identity\NotifyNewRegistration;
use App\Enums\NotificationDeliveryStatus;
use App\Features\Notifications\Services\NotificationTemplateService;
use App\Models\Country;
use App\Models\Notification;
use App\Models\NotificationDelivery;
use App\Models\NotificationTemplate;
use App\Models\ReferralAttribution;
use App\Models\ReferralCode;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\UserNotificationPreference;
use App\Observers\NotificationObserver;
use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * The two emails a new registration produces: the welcome message for the member
 * who signed up, and the referral notice for the member whose code was used.
 *
 * The rule the tests pin down: welcome is onboarding and ignores the per-category
 * preferences (only the template and platform switches can silence it), while the
 * referral notice is optional and follows the referrer's `referrals` preference.
 */
class WelcomeAndReferralNotificationTest extends TestCase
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

        // Real defaults: both new templates, email and push on.
        (new NotificationTemplateSeeder())->run();

        // Push has no devices to reach in these tests, but faking the client keeps
        // a misconfigured Firebase from reaching the network.
        Http::preventStrayRequests();
        Http::fake();

        config(['mail.default' => 'array']);
        SystemSetting::set('notifications.email.enabled', ['enabled' => true], false);
    }

    public function test_registration_emails_the_welcome_message_even_without_notification_consent(): void
    {
        $this->register()->assertCreated();
        $this->deliverNotifications();

        $user = User::query()->where('email', 'ada@example.test')->firstOrFail();
        $notification = Notification::query()->where('user_id', $user->id)->where('type', 'welcome')->first();

        $this->assertNotNull($notification, 'Registration must create the welcome inbox message.');
        $this->assertSame('welcome:user:'.$user->id, $notification->notification_key);

        // The member registered with consent off, so every preference row is off.
        $this->assertSame(0, UserNotificationPreference::query()
            ->where('user_id', $user->id)->where('email_enabled', true)->count());

        $sent = $this->messageTo('ada@example.test');
        $this->assertNotNull($sent, 'The welcome email must be delivered even without consent.');

        $this->assertNotEmpty($user->referral_code, 'Registration must give the member their own referral code.');

        $html = (string) $sent->getOriginalMessage()->getHtmlBody();
        $this->assertStringContainsString('Welcome to', $html);
        $this->assertStringContainsString('Ada Okafor', $html);
        $this->assertStringContainsString($user->referral_code, $html);
        $this->assertStringContainsString('Your referral code', $html);
        $this->assertStringNotContainsString('{{', $html, 'Every shortcode in the welcome body must be resolved.');
        // The call-to-action link is written as href="{{site_url}}" in the template
        // and has to survive the sanitiser as a real link, not a placeholder.
        $this->assertStringContainsString('href="'.rtrim((string) config('app.url'), '/'), $html);
        $this->assertStringNotContainsString('href="{{', $html);

        $this->assertStringContainsString('Welcome to', (string) $sent->getOriginalMessage()->getSubject());

        $delivery = NotificationDelivery::query()->where('notification_id', $notification->id)->where('channel', 'email')->first();
        $this->assertNotNull($delivery);
        $this->assertSame(NotificationDeliveryStatus::Sent, $delivery->status);
    }

    public function test_the_welcome_email_is_silenced_by_its_template_switch_but_the_inbox_message_stays(): void
    {
        NotificationTemplate::query()->where('act', 'welcome')->update(['email_status' => false]);

        $this->register()->assertCreated();
        $this->deliverNotifications();

        $user = User::query()->where('email', 'ada@example.test')->firstOrFail();

        $this->assertNotNull(Notification::query()->where('user_id', $user->id)->where('type', 'welcome')->first());
        $this->assertNull($this->messageTo('ada@example.test'));
        $this->assertSame(0, NotificationDelivery::query()->where('channel', 'email')->count());
    }

    public function test_the_welcome_email_still_honours_the_platform_wide_email_switch(): void
    {
        SystemSetting::set('notifications.email.enabled', ['enabled' => false], false);

        $this->register()->assertCreated();
        $this->deliverNotifications();

        $this->assertNull($this->messageTo('ada@example.test'));
    }

    public function test_a_social_signup_receives_the_welcome_email_without_any_preference_rows(): void
    {
        // Social signups never create UserNotificationPreference rows, and the
        // action has to cope with that (and with the missing referral code).
        $user = User::factory()->create([
            'full_name' => 'Social Member',
            'username' => 'socialmember',
            'email' => 'social@example.test',
        ]);

        app(NotifyNewRegistration::class)->handle($user);
        $this->deliverNotifications();

        $sent = $this->messageTo('social@example.test');
        $this->assertNotNull($sent);
        $this->assertStringContainsString('Social Member', (string) $sent->getOriginalMessage()->getHtmlBody());
        $this->assertStringNotContainsString('{{', (string) $sent->getOriginalMessage()->getHtmlBody());
    }

    public function test_a_referral_signup_emails_the_referrer_who_allows_referral_updates(): void
    {
        $referrer = $this->referrer(['email_enabled' => true]);

        $this->register([
            'full_name' => 'Chidi New',
            'username' => 'chidi_new',
            'email' => 'chidi@example.test',
            'referral_code' => mb_strtolower($referrer['code']->code),
        ])->assertCreated();
        $this->deliverNotifications();

        $notification = Notification::query()->where('user_id', $referrer['user']->id)->where('type', 'referral_signup')->first();

        $this->assertNotNull($notification, 'The referrer must see the signup in their inbox.');
        $this->assertSame('chidi_new', $notification->data['referred_username']);
        $this->assertSame($referrer['code']->code, $notification->data['referral_code']);
        $this->assertNotEmpty($notification->data['joined_at']);

        // "referral_signup" has to land in the referrer's referrals category.
        $this->assertSame('referrals', $notification->preferenceCategory());

        $sent = $this->messageTo($referrer['user']->email);
        $this->assertNotNull($sent, 'The referrer must be emailed when referral updates are on.');

        $message = $sent->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $message);
        $html = (string) $message->getHtmlBody();
        $this->assertStringContainsString('Good news, '.$referrer['user']->full_name, $html);
        $this->assertStringContainsString('chidi_new', $html);
        $this->assertStringContainsString('Chidi New', $html);
        $this->assertStringContainsString($referrer['code']->code, $html);
        $this->assertStringContainsString('What happens next', $html);
        $this->assertStringNotContainsString('{{', $html);
        $this->assertStringContainsString('chidi_new', (string) $message->getSubject());

        $delivery = NotificationDelivery::query()->where('notification_id', $notification->id)->where('channel', 'email')->first();
        $this->assertNotNull($delivery);
        $this->assertSame(NotificationDeliveryStatus::Sent, $delivery->status);

        $this->assertSame(1, ReferralAttribution::query()
            ->where('referrer_user_id', $referrer['user']->id)
            ->where('referred_user_id', User::query()->where('email', 'chidi@example.test')->value('id'))
            ->count());

        // The new member still gets their own welcome mail, so two emails go out.
        $this->assertNotNull($this->messageTo('chidi@example.test'));
    }

    public function test_a_referral_signup_is_recorded_but_not_emailed_when_the_referrer_switched_referrals_off(): void
    {
        $referrer = $this->referrer(['email_enabled' => false]);

        $this->register([
            'full_name' => 'Chidi New',
            'username' => 'chidi_new',
            'email' => 'chidi@example.test',
            'referral_code' => $referrer['code']->code,
        ])->assertCreated();
        $this->deliverNotifications();

        $notification = Notification::query()->where('user_id', $referrer['user']->id)->where('type', 'referral_signup')->first();
        $this->assertNotNull($notification, 'The inbox message is not gated by the email preference.');

        $this->assertNull($this->messageTo($referrer['user']->email), 'A member who turned referral email off must not be emailed.');
        $this->assertSame(0, NotificationDelivery::query()->where('notification_id', $notification->id)->count());

        // The attribution itself is unaffected by the preference.
        $this->assertSame(1, ReferralAttribution::query()->where('referrer_user_id', $referrer['user']->id)->count());

        // Only the new member's welcome email was sent.
        $this->assertSame(1, Mail::mailer('array')->getSymfonyTransport()->messages()->count());
    }

    public function test_registering_without_a_referral_code_never_emails_another_member(): void
    {
        $referrer = $this->referrer(['email_enabled' => true]);

        $this->register()->assertCreated();
        $this->deliverNotifications();

        $this->assertNull($this->messageTo($referrer['user']->email));
        $this->assertSame(0, ReferralAttribution::query()->count());
    }

    public function test_both_templates_ship_a_designed_html_body_and_a_plain_text_push_body(): void
    {
        $welcome = NotificationTemplate::query()->where('act', 'welcome')->firstOrFail();
        $referral = NotificationTemplate::query()->where('act', 'referral_signup')->firstOrFail();

        $service = app(NotificationTemplateService::class);

        foreach ([[$welcome, 'referral_code'], [$referral, 'referred_username']] as [$template, $code]) {
            $this->assertTrue($template->email_status);
            $this->assertTrue($template->firebase_status);
            $this->assertNotEmpty($template->subject);

            // The saved body has to be real HTML, and it has to survive the
            // sanitiser the console and the mailer both run.
            $clean = $service->sanitizeTemplateHtml((string) $template->email_body);
            $this->assertStringContainsString('<h2', $clean);
            $this->assertStringContainsString('<table', $clean);
            $this->assertStringContainsString('href="{{site_url}}"', $clean);
            $this->assertStringContainsString('background-color:#21a976', $clean);

            // Firebase body is the plain-text copy: no tags, real tokens.
            $this->assertStringNotContainsString('<', (string) $template->firebase_body);
            $this->assertStringContainsString('{{site_name}}', (string) $template->firebase_body);
            $this->assertArrayHasKey($code, $template->shortcodes);
        }

        $this->assertStringContainsString('welcome', mb_strtolower($welcome->name));
        $this->assertSame('Welcome to {{site_name}}, {{fullname}}', $welcome->subject);
        $this->assertStringContainsString('referral', mb_strtolower($referral->name));
    }

    public function test_re_running_the_seeder_does_not_duplicate_or_overwrite_the_two_templates(): void
    {
        NotificationTemplate::query()->where('act', 'welcome')->update(['subject' => 'Edited by an admin']);

        (new NotificationTemplateSeeder())->run();

        $this->assertSame(1, NotificationTemplate::query()->where('act', 'welcome')->count());
        $this->assertSame('Edited by an admin', NotificationTemplate::query()->where('act', 'welcome')->value('subject'));
    }

    /**
     * Run the notification pipeline the way the model event does after commit.
     *
     * `RefreshDatabase` keeps every test inside one open transaction, so the
     * observer's `ShouldHandleEventsAfterCommit` hook is queued on a transaction
     * that the test never commits. In production the `created` event fires this
     * exact call once the registration transaction commits; here it is made
     * explicitly so the emails can be inspected. Notifications that already
     * recorded a delivery are skipped, so a hook that did fire cannot double-send.
     */
    private function deliverNotifications(): void
    {
        Notification::query()->get()->each(function (Notification $notification): void {
            if ($notification->deliveries()->exists()) {
                return;
            }

            app(NotificationObserver::class)->created($notification);
        });
    }

    /** @return array{user: User, code: ReferralCode} */
    private function referrer(array $preference): array
    {
        $user = User::factory()->create([
            'full_name' => 'Bola Referrer',
            'username' => 'bola_'.Str::lower(Str::random(5)),
            'email' => 'bola-'.Str::lower(Str::random(5)).'@example.test',
        ]);

        UserNotificationPreference::query()->create([
            'user_id' => $user->id,
            'category' => 'referrals',
            'push_enabled' => false,
            'email_enabled' => $preference['email_enabled'],
        ]);

        $code = ReferralCode::query()->create([
            'user_id' => $user->id,
            'code' => Str::upper(Str::random(6)),
            'status' => 'active',
        ]);

        return ['user' => $user->fresh(), 'code' => $code];
    }

    private function register(array $overrides = []): TestResponse
    {
        return $this->postJson('/api/v1/auth/register', array_merge([
            'full_name' => 'Ada Okafor',
            'username' => 'ada_okafor',
            'email' => 'ada@example.test',
            'country_code' => 'NG',
            'preferred_currency' => 'NGN',
            'notifications_consent' => false,
            'password' => 'StrongPassword!2345',
            'password_confirmation' => 'StrongPassword!2345',
        ], $overrides));
    }

    /** The last message addressed to one recipient, or null when nothing was sent there. */
    private function messageTo(string $address): ?\Symfony\Component\Mailer\SentMessage
    {
        $address = mb_strtolower($address);

        return Mail::mailer('array')->getSymfonyTransport()->messages()
            ->reverse()
            ->first(static fn ($sent): bool => in_array(
                $address,
                array_map(static fn ($recipient): string => mb_strtolower($recipient->getAddress()), $sent->getEnvelope()->getRecipients()),
                true,
            ));
    }
}
