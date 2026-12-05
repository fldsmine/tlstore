<?php

namespace Tests\Feature;

use App\Enums\NotificationDeliveryStatus;
use App\Features\Notifications\Services\FirebaseCloudMessaging;
use App\Features\Notifications\Services\PushDeliveryDiagnostics;
use App\Models\Admin;
use App\Models\Country;
use App\Models\Notification;
use App\Models\NotificationDelivery;
use App\Models\NotificationTemplate;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\UserDevice;
use App\Models\UserNotificationPreference;
use App\Observers\NotificationObserver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Push delivery for task 44: the server has to reach Firebase with a real
 * service-account key, every attempt has to be recorded, and a broken
 * configuration has to explain itself instead of failing quietly.
 */
class PushNotificationDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private const PROJECT_ID = 'tl-store-tests';

    private const CLIENT_EMAIL = 'fcm-tests@tl-store-tests.iam.gserviceaccount.com';

    private ?string $keyFile = null;

    protected function setUp(): void
    {
        parent::setUp();

        Country::query()->firstOrCreate(['code' => 'NG'], [
            'name' => 'Nigeria',
            'default_currency' => 'NGN',
            'is_available' => true,
        ]);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        if ($this->keyFile !== null && is_file($this->keyFile)) {
            unlink($this->keyFile);
        }

        parent::tearDown();
    }

    public function test_a_push_reaches_every_active_device_and_is_recorded(): void
    {
        $this->configurePush();
        $this->fakeGoogle();

        $user = User::factory()->create();
        $this->device($user, 'device-token-a');
        $this->device($user, 'device-token-b');

        $notification = $this->notification($user);
        app(NotificationObserver::class)->created($notification);

        $sent = NotificationDelivery::query()
            ->where('notification_id', $notification->id)
            ->where('channel', 'push')
            ->where('status', NotificationDeliveryStatus::Sent->value)
            ->get();

        $this->assertCount(2, $sent);
        $this->assertNotNull($sent->first()->provider_message_id);
        $this->assertNotNull($sent->first()->sent_at);

        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), '/projects/tl-store-tests/messages:send')
                && $request->hasHeader('Authorization', 'Bearer ya29.test-token')
                && ($request['message']['android']['notification']['channel_id'] ?? null) === 'trustlens_updates';
        });
    }

    public function test_a_relative_service_account_path_is_resolved_from_the_project_root(): void
    {
        // .env.example ships a project-relative path; php-fpm runs with public/
        // as its working directory, so the sender must anchor it itself.
        $this->configurePush();

        $configuration = app(FirebaseCloudMessaging::class)->configuration();

        $this->assertTrue($configuration['readable']);
        $this->assertSame(self::PROJECT_ID, $configuration['project_id']);
        $this->assertSame(self::CLIENT_EMAIL, $configuration['client_email']);
        $this->assertNull($configuration['error']);
    }

    public function test_a_missing_service_account_file_is_reported_instead_of_thrown(): void
    {
        config([
            'services.fcm.enabled' => true,
            'services.fcm.project_id' => self::PROJECT_ID,
            'services.fcm.credentials_path' => 'storage/framework/testing/missing-'.Str::uuid().'.json',
        ]);
        Http::fake();

        $user = User::factory()->create();
        $this->device($user, 'device-token-missing-key');

        $notification = $this->notification($user);
        app(NotificationObserver::class)->created($notification);

        Http::assertNothingSent();

        $delivery = NotificationDelivery::query()->where('notification_id', $notification->id)->firstOrFail();
        $this->assertSame(NotificationDeliveryStatus::Failed, $delivery->status);
        $this->assertStringContainsString('missing or unreadable', (string) $delivery->failure_reason);

        $configuration = app(FirebaseCloudMessaging::class)->configuration();
        $this->assertFalse($configuration['readable']);
        $this->assertStringContainsString('No service-account file exists', (string) $configuration['error']);
    }

    public function test_a_switched_off_firebase_integration_never_calls_google(): void
    {
        $this->configurePush(['enabled' => false]);
        Http::fake();

        $user = User::factory()->create();
        $this->device($user, 'device-token-disabled');

        $notification = $this->notification($user);
        app(NotificationObserver::class)->created($notification);

        Http::assertNothingSent();

        $delivery = NotificationDelivery::query()->where('notification_id', $notification->id)->firstOrFail();
        $this->assertSame(NotificationDeliveryStatus::Failed, $delivery->status);
        $this->assertStringContainsString('FCM_ENABLED', (string) $delivery->failure_reason);
    }

    public function test_notifications_without_a_template_still_reach_the_device(): void
    {
        $this->configurePush();
        $this->fakeGoogle();

        $this->assertNull(NotificationTemplate::query()->where('act', 'brand_new_event')->first());

        $user = User::factory()->create();
        $this->device($user, 'device-token-no-template');

        $notification = $this->notification($user, 'brand_new_event');
        app(NotificationObserver::class)->created($notification);

        $this->assertSame(1, NotificationDelivery::query()
            ->where('notification_id', $notification->id)
            ->where('status', NotificationDeliveryStatus::Sent->value)
            ->count());

        Http::assertSent(fn ($request): bool => ($request['message']['notification']['title'] ?? null) === $notification->title);
    }

    public function test_a_disabled_template_turns_push_off_for_that_event(): void
    {
        $this->configurePush();
        $this->fakeGoogle();

        NotificationTemplate::query()->updateOrCreate(
            ['act' => 'review_decision'],
            ['name' => 'App review decision', 'firebase_status' => false],
        );

        $user = User::factory()->create();
        $this->device($user, 'device-token-template-off');

        $notification = $this->notification($user);
        app(NotificationObserver::class)->created($notification);

        Http::assertNothingSent();
        $this->assertSame(0, NotificationDelivery::query()->where('notification_id', $notification->id)->count());
    }

    public function test_the_global_push_switch_stops_delivery_before_firebase(): void
    {
        $this->configurePush();
        $this->fakeGoogle();

        SystemSetting::query()->create([
            'setting_key' => 'notifications.push.enabled',
            'value' => ['enabled' => false],
            'is_public' => false,
        ]);

        $user = User::factory()->create();
        $this->device($user, 'device-token-switch-off');

        $notification = $this->notification($user);
        app(NotificationObserver::class)->created($notification);

        Http::assertNothingSent();
        $this->assertSame(0, NotificationDelivery::query()->where('notification_id', $notification->id)->count());
    }

    public function test_a_user_who_switched_a_category_off_gets_no_push(): void
    {
        $this->configurePush();
        $this->fakeGoogle();

        $user = User::factory()->create();
        $this->device($user, 'device-token-opted-out');
        UserNotificationPreference::query()->create([
            'user_id' => $user->id,
            'category' => 'reviews',
            'push_enabled' => false,
            'email_enabled' => false,
        ]);

        $notification = $this->notification($user);
        app(NotificationObserver::class)->created($notification);

        Http::assertNothingSent();
        $this->assertSame(0, NotificationDelivery::query()->where('notification_id', $notification->id)->count());
    }

    public function test_an_unregistered_token_is_revoked_when_firebase_rejects_it(): void
    {
        $this->configurePush();
        Http::fake([
            'fcm.googleapis.com/*' => Http::response([
                'error' => [
                    'status' => 'NOT_FOUND',
                    'message' => 'Requested entity was not found.',
                    'details' => [['errorCode' => 'UNREGISTERED']],
                ],
            ], 404),
        ]);

        $user = User::factory()->create();
        $device = $this->device($user, 'device-token-stale');

        $notification = $this->notification($user);
        app(NotificationObserver::class)->created($notification);

        $this->assertNotNull($device->refresh()->revoked_at);
        $delivery = NotificationDelivery::query()->where('notification_id', $notification->id)->firstOrFail();
        $this->assertSame(NotificationDeliveryStatus::Failed, $delivery->status);
        $this->assertStringContainsString('not found', (string) $delivery->failure_reason);
    }

    public function test_the_console_health_check_lists_every_gate(): void
    {
        $this->configurePush();

        $health = app(PushDeliveryDiagnostics::class)->health();
        $labels = array_column($health['checks'], 'label');

        $this->assertContains('Push notifications switched on', $labels);
        $this->assertContains('Firebase integration (FCM_ENABLED)', $labels);
        $this->assertContains('Service-account key file', $labels);
        $this->assertContains('Google OAuth access token', $labels);
        $this->assertContains('Registered devices', $labels);
    }

    public function test_the_test_push_explains_that_the_account_has_no_devices(): void
    {
        $this->configurePush();
        Http::fake();

        $user = User::factory()->create();

        $result = app(PushDeliveryDiagnostics::class)->sendTest($user);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('no active device tokens', $result['title']);
        Http::assertNothingSent();
    }

    public function test_the_console_sends_a_test_push_and_reports_success(): void
    {
        $this->configurePush();
        $this->fakeGoogle();

        $user = User::factory()->create();
        $this->device($user, 'device-token-console');

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.notifications.push-test'), ['user' => $user->email])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(1, NotificationDelivery::query()
            ->where('channel', 'push')
            ->where('status', NotificationDeliveryStatus::Sent->value)
            ->count());
        $this->assertDatabaseHas('notifications', ['user_id' => $user->id, 'type' => 'push_test']);
    }

    public function test_the_console_reports_an_unknown_account(): void
    {
        $this->configurePush();
        Http::fake();

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.notifications.push-test'), ['user' => 'nobody@example.test'])
            ->assertRedirect()
            ->assertSessionHasErrors('push');

        Http::assertNothingSent();
    }

    /**
     * Write a service-account file and point the sender at it with a path that
     * is relative to the project root, the way .env.example ships it.
     *
     * The OAuth access token is pre-cached so the suite never has to sign a real
     * assertion: everything up to the token — path resolution, JSON parsing, the
     * credential fields — is still the production code.
     */
    private function configurePush(array $overrides = []): void
    {
        $this->keyFile ??= storage_path('framework/testing/fcm-service-account-'.Str::lower(Str::random(8)).'.json');
        if (! is_dir(dirname($this->keyFile))) {
            mkdir(dirname($this->keyFile), 0775, true);
        }

        file_put_contents($this->keyFile, json_encode([
            'type' => 'service_account',
            'project_id' => self::PROJECT_ID,
            'private_key' => 'test-private-key',
            'client_email' => self::CLIENT_EMAIL,
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ], JSON_THROW_ON_ERROR));

        config([
            'services.fcm.enabled' => $overrides['enabled'] ?? true,
            'services.fcm.project_id' => self::PROJECT_ID,
            'services.fcm.credentials_path' => $overrides['path'] ?? 'storage/framework/testing/'.basename($this->keyFile),
        ]);

        Cache::put(
            'fcm:oauth-token:'.hash('sha256', self::CLIENT_EMAIL.'|'.self::PROJECT_ID),
            'ya29.test-token',
            now()->addMinutes(50),
        );
    }

    private function fakeGoogle(): void
    {
        Http::fake([
            'fcm.googleapis.com/*' => Http::response(['name' => 'projects/'.self::PROJECT_ID.'/messages/'.Str::random(8)]),
        ]);
    }

    private function device(User $user, string $token): UserDevice
    {
        return $user->devices()->create([
            'platform' => 'android',
            'push_token' => $token,
            'token_hash' => hash('sha256', $token),
            'last_seen_at' => now(),
        ]);
    }

    private function notification(User $user, string $type = 'review_decision'): Notification
    {
        return Notification::withoutEvents(static fn (): Notification => Notification::query()->create([
            'user_id' => $user->id,
            'notification_key' => 'push-test-'.Str::uuid(),
            'type' => $type,
            'title' => 'Review approved: Sample App',
            'body' => 'Your review of Sample App was approved.',
            'data' => ['app_name' => 'Sample App', 'status' => 'approved'],
        ]));
    }

    private function admin(): Admin
    {
        return Admin::query()->create([
            'full_name' => 'Notification Admin',
            'email' => 'notifications-'.Str::lower(Str::random(6)).'@tlstore.test',
            'password' => 'StrongPassword!2345',
            'role' => 'super_admin',
            'status' => 'active',
        ]);
    }
}
