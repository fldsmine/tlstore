<?php

namespace App\Features\Notifications\Services;

use App\Enums\NotificationDeliveryStatus;
use App\Models\Notification;
use App\Models\NotificationDelivery;
use App\Models\User;
use App\Models\UserDevice;
use Illuminate\Support\Str;

/**
 * Explains the push pipeline for the admin console.
 *
 * Push failures are intentionally swallowed while a notification is created
 * (a broken phone token must never break a withdrawal), which makes a
 * misconfigured server look exactly like a quiet one. This service walks the
 * same gates `NotificationObserver` walks and returns them as a checklist, plus
 * a real end-to-end test push for one account.
 */
final class PushDeliveryDiagnostics
{
    public function __construct(
        private readonly FirebaseCloudMessaging $messaging,
        private readonly NotificationTemplateService $templates,
    ) {}

    /**
     * @return array{checks: list<array{label: string, value: string, status: string, help: ?string}>, ready: bool}
     */
    public function health(): array
    {
        $configuration = $this->messaging->configuration();
        $pushEnabled = $this->templates->pushEnabled();

        $checks = [];

        $checks[] = [
            'label' => 'Push notifications switched on',
            'value' => $pushEnabled ? 'On' : 'Off',
            'status' => $pushEnabled ? 'ok' : 'fail',
            'help' => 'The master switch on this page (notifications.push.enabled).',
        ];

        $checks[] = [
            'label' => 'Firebase integration (FCM_ENABLED)',
            'value' => $configuration['enabled'] ? 'On' : 'Off',
            'status' => $configuration['enabled'] ? 'ok' : 'fail',
            'help' => 'Set from Push notifications → Firebase Cloud Messaging on the API keys page, or in the server .env.',
        ];

        $keyStatus = 'fail';
        if ($configuration['readable']) {
            $keyStatus = $configuration['project_id'] ? 'ok' : 'fail';
        }
        $checks[] = [
            'label' => 'Service-account key file',
            'value' => $configuration['readable']
                ? ($configuration['project_id'] ? 'Readable' : 'Readable but incomplete')
                : 'Not found',
            'status' => $keyStatus,
            'help' => $configuration['error'] ?? ('Read from '.$configuration['path'].'.'),
        ];

        $checks[] = [
            'label' => 'Firebase project',
            'value' => $configuration['project_id'] ?: 'Unknown',
            'status' => $configuration['project_id'] ? 'ok' : 'fail',
            'help' => $configuration['client_email']
                ? 'Sending as '.$configuration['client_email'].'.'
                : 'Add FCM_PROJECT_ID or keep project_id in the service-account file.',
        ];

        $oauth = $configuration['readable'] && $configuration['enabled']
            ? $this->messaging->oauthStatus()
            : ['ok' => false, 'message' => 'Skipped until the switch and the key file are valid.'];
        $checks[] = [
            'label' => 'Google OAuth access token',
            'value' => $oauth['ok'] ? 'Issued' : 'Failed',
            'status' => $oauth['ok'] ? 'ok' : 'fail',
            'help' => $oauth['message'],
        ];

        $devices = UserDevice::query()->whereNull('revoked_at')->count();
        $checks[] = [
            'label' => 'Registered devices',
            'value' => $devices.' active',
            'status' => $devices > 0 ? 'ok' : 'warn',
            'help' => 'A phone registers its token after sign-in; a user with no devices receives no push.',
        ];

        $since = now()->subDay();
        $sent = NotificationDelivery::query()
            ->where('channel', 'push')
            ->where('status', NotificationDeliveryStatus::Sent->value)
            ->where('created_at', '>=', $since)
            ->count();
        $failed = NotificationDelivery::query()
            ->where('channel', 'push')
            ->where('status', NotificationDeliveryStatus::Failed->value)
            ->where('created_at', '>=', $since)
            ->count();
        $checks[] = [
            'label' => 'Deliveries in the last 24 hours',
            'value' => $sent.' sent · '.$failed.' failed',
            'status' => $failed > 0 ? 'warn' : 'ok',
            'help' => 'Every FCM attempt is stored in notification_deliveries.',
        ];

        $lastFailure = NotificationDelivery::query()
            ->where('channel', 'push')
            ->whereNotNull('failure_reason')
            ->latest('id')
            ->first();
        if ($lastFailure) {
            $checks[] = [
                'label' => 'Most recent push failure',
                'value' => $lastFailure->created_at?->diffForHumans() ?? 'unknown time',
                'status' => 'warn',
                'help' => mb_substr((string) $lastFailure->failure_reason, 0, 400),
            ];
        }

        return [
            'checks' => $checks,
            'ready' => collect($checks)->every(static fn (array $check): bool => $check['status'] === 'ok'),
        ];
    }

    /**
     * Send a real notification through the whole pipeline and report what
     * Firebase answered. The inbox row is kept so the user sees the same
     * notification the push describes.
     *
     * @return array{ok: bool, title: string, detail: string}
     */
    public function sendTest(User $user): array
    {
        if (! $this->templates->pushEnabled()) {
            return [
                'ok' => false,
                'title' => 'Push notifications are switched off globally.',
                'detail' => 'Tick “Enable push notifications globally”, save the delivery settings, then test again.',
            ];
        }

        $devices = $user->devices()->whereNull('revoked_at')->count();
        if ($devices === 0) {
            return [
                'ok' => false,
                'title' => 'That account has no active device tokens.',
                'detail' => 'Sign in to the app on the phone and allow notifications. The app registers the token with POST /api/v1/devices.',
            ];
        }

        $notification = Notification::withoutEvents(static fn (): Notification => Notification::query()->create([
            'user_id' => $user->id,
            'notification_key' => 'admin-push-test-'.Str::uuid(),
            'type' => 'push_test',
            'title' => 'Test push from the admin console',
            'body' => 'If this appears on the device, push delivery is working end to end.',
            'data' => ['kind' => 'push_test'],
        ]));

        $result = $this->messaging->send($notification, $notification->title, $notification->body);

        if ($result['skipped'] === 'preference') {
            return [
                'ok' => false,
                'title' => 'That account switched push off for this category.',
                'detail' => 'Test pushes follow the “Product updates” preference. Turn it on inside the app, or pick another account.',
            ];
        }

        if ($result['sent'] > 0 && $result['failed'] === 0) {
            return [
                'ok' => true,
                'title' => 'Firebase accepted the test push for '.$result['sent'].' device'.($result['sent'] === 1 ? '' : 's').'.',
                'detail' => 'If nothing appears on the phone, allow notifications for TL Store and check that the device is online.',
            ];
        }

        if ($result['sent'] > 0) {
            return [
                'ok' => true,
                'title' => 'Test push sent to '.$result['sent'].' of '.$result['devices'].' device(s).',
                'detail' => 'The other attempts failed: '.($result['reason'] ?: 'see notification_deliveries for the reason.'),
            ];
        }

        return [
            'ok' => false,
            'title' => 'Firebase rejected the test push.',
            'detail' => (string) ($result['reason'] ?: 'The service-account credentials could not be used. Open the checks above for the exact cause.'),
        ];
    }
}
