<?php

namespace App\Features\Notifications\Services;

use App\Enums\NotificationDeliveryStatus;
use App\Models\Notification;
use App\Models\NotificationDelivery;
use App\Models\UserDevice;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

final class FirebaseCloudMessaging
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    /**
     * Send one notification to every active device owned by its user.
     *
     * Nothing in here may interrupt the request that created the notification:
     * every failure is recorded on the delivery row and summarised in the
     * returned array so the admin console can explain what Firebase answered.
     *
     * @return array{sent: int, failed: int, devices: int, skipped: ?string, reason: ?string}
     */
    public function send(Notification $notification, ?string $title = null, ?string $body = null): array
    {
        $result = ['sent' => 0, 'failed' => 0, 'devices' => 0, 'skipped' => null, 'reason' => null];

        // Same rule as email: the welcome message is onboarding, not marketing,
        // so it follows the template's firebase_status switch instead of the
        // member's category preferences.
        if (! $notification->bypassesPreferences()) {
            $preference = $notification->user?->notificationPreferences()
                ->where('category', $notification->preferenceCategory())->first();
            if ($preference && ! $preference->push_enabled) {
                return [...$result, 'skipped' => 'preference'];
            }
        }

        $devices = UserDevice::query()
            ->where('user_id', $notification->user_id)
            ->whereNull('revoked_at')
            ->get();
        $result['devices'] = $devices->count();

        if ($devices->isEmpty()) {
            return [...$result, 'skipped' => 'no_devices'];
        }

        // Credentials are resolved once per notification. A broken key file or a
        // switched-off Firebase integration fails every device with one reason
        // instead of repeating the same exception (and the same log line) N times.
        try {
            [$projectId, $accessToken] = $this->credentials();
        } catch (Throwable $error) {
            $reason = mb_substr($error->getMessage(), 0, 2000);
            foreach ($devices as $device) {
                $this->queuedDelivery($notification, $device)
                    ->update(['status' => NotificationDeliveryStatus::Failed, 'failure_reason' => $reason]);
            }
            Log::warning('FCM notification delivery failed.', [
                'notification_id' => $notification->id,
                'devices' => $result['devices'],
                'error' => $reason,
            ]);

            return [...$result, 'failed' => $result['devices'], 'reason' => $reason];
        }

        $data = [];
        foreach (($notification->data ?? []) as $key => $value) {
            if (is_scalar($value)) {
                $data[(string) $key] = (string) $value;
            }
        }
        $data['notification_id'] = (string) $notification->id;

        foreach ($devices as $device) {
            $delivery = $this->queuedDelivery($notification, $device);

            try {
                $response = Http::acceptJson()
                    ->withToken($accessToken)
                    ->timeout(12)
                    ->post("https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send", [
                        'message' => [
                            'token' => $device->push_token,
                            'notification' => [
                                'title' => $title ?? $notification->title,
                                'body' => $body ?? $notification->body ?? '',
                            ],
                            'data' => $data,
                            'android' => [
                                'priority' => 'HIGH',
                                'notification' => [
                                    'channel_id' => 'trustlens_updates',
                                    'sound' => 'default',
                                ],
                            ],
                            'apns' => [
                                'headers' => ['apns-priority' => '10'],
                                'payload' => ['aps' => ['sound' => 'default']],
                            ],
                        ],
                    ]);

                if ($response->successful()) {
                    $delivery->update([
                        'status' => NotificationDeliveryStatus::Sent,
                        'provider_message_id' => $response->json('name'),
                        'sent_at' => now(),
                    ]);
                    $result['sent']++;

                    continue;
                }

                $errorCode = $response->json('error.details.0.errorCode');
                $errorStatus = $response->json('error.status');
                if (in_array($errorCode, ['UNREGISTERED', 'SENDER_ID_MISMATCH'], true)
                    || $errorStatus === 'NOT_FOUND') {
                    $device->forceFill(['revoked_at' => now()])->save();
                }

                $delivery->update([
                    'status' => NotificationDeliveryStatus::Failed,
                    'failure_reason' => mb_substr((string) ($response->json('error.message') ?? 'FCM rejected the notification.'), 0, 2000),
                ]);
                $result['failed']++;
                $result['reason'] ??= (string) ($response->json('error.message') ?? 'Firebase rejected the notification.');
            } catch (Throwable $error) {
                $delivery->update([
                    'status' => NotificationDeliveryStatus::Failed,
                    'failure_reason' => mb_substr($error->getMessage(), 0, 2000),
                ]);
                $result['failed']++;
                $result['reason'] ??= $error->getMessage();
                Log::warning('FCM notification delivery failed.', [
                    'notification_id' => $notification->id,
                    'device_id' => $device->id,
                    'error' => $error->getMessage(),
                ]);
            }
        }

        return $result;
    }

    /**
     * Describe the server configuration without sending anything. Used by the
     * admin console so a broken deployment explains itself instead of silently
     * writing `failed` delivery rows.
     *
     * @return array{enabled: bool, path: ?string, readable: bool, project_id: ?string, client_email: ?string, error: ?string}
     */
    public function configuration(): array
    {
        $configuration = [
            'enabled' => (bool) config('services.fcm.enabled'),
            'path' => $this->serviceAccountPath(),
            'readable' => false,
            'project_id' => null,
            'client_email' => null,
            'error' => null,
        ];

        if (! $configuration['enabled']) {
            $configuration['error'] = 'Push delivery is switched off: FCM_ENABLED is false in the server environment.';

            return $configuration;
        }

        if ($configuration['path'] === null) {
            $configuration['error'] = 'FCM_SERVICE_ACCOUNT_PATH is not set in the server environment.';

            return $configuration;
        }

        if (! is_file($configuration['path'])) {
            $configuration['error'] = 'No service-account file exists at '.$configuration['path'].'.';

            return $configuration;
        }

        if (! is_readable($configuration['path'])) {
            $configuration['error'] = 'The service-account file at '.$configuration['path'].' is not readable by the web server user.';

            return $configuration;
        }

        $configuration['readable'] = true;

        try {
            $serviceAccount = $this->serviceAccount();
        } catch (Throwable $error) {
            $configuration['error'] = $error->getMessage();

            return $configuration;
        }

        $configuration['project_id'] = $serviceAccount['project_id'];
        $configuration['client_email'] = $serviceAccount['client_email'];

        return $configuration;
    }

    /**
     * Ask Google for an access token (cached for 50 minutes) so the console can
     * prove the key file is accepted before a real push is attempted.
     *
     * @return array{ok: bool, message: string}
     */
    public function oauthStatus(): array
    {
        // Results (including failures) are cached briefly: the console must not
        // pay a Google round trip on every page load while something is broken.
        $cacheKey = 'fcm:oauth-status:'.hash('sha256', (string) config('services.fcm.credentials_path').'|'.(string) config('services.fcm.project_id'));

        return Cache::remember($cacheKey, now()->addMinutes(2), function (): array {
            try {
                $this->credentials();
            } catch (Throwable $error) {
                return ['ok' => false, 'message' => mb_substr($error->getMessage(), 0, 300)];
            }

            return ['ok' => true, 'message' => 'Google issued an access token for the messaging scope.'];
        });
    }

    private function queuedDelivery(Notification $notification, UserDevice $device): NotificationDelivery
    {
        return NotificationDelivery::query()->create([
            'notification_id' => $notification->id,
            'user_device_id' => $device->id,
            'channel' => 'push',
            'provider' => 'fcm',
            'status' => NotificationDeliveryStatus::Queued,
        ]);
    }

    /** @return array{string, string} Firebase project ID and OAuth access token. */
    private function credentials(): array
    {
        $serviceAccount = $this->serviceAccount();
        $email = $serviceAccount['client_email'];
        $privateKey = $serviceAccount['private_key'];
        $tokenUri = $serviceAccount['token_uri'];
        $projectId = $serviceAccount['project_id'];

        $cacheKey = 'fcm:oauth-token:'.hash('sha256', $email.'|'.$projectId);
        $accessToken = Cache::remember($cacheKey, now()->addMinutes(50), function () use ($email, $privateKey, $tokenUri): string {
            $now = time();
            $encode = static fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
            $header = $encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
            $claims = $encode(json_encode([
                'iss' => $email,
                'scope' => self::SCOPE,
                'aud' => $tokenUri,
                'iat' => $now,
                'exp' => $now + 3600,
            ], JSON_THROW_ON_ERROR));
            $unsigned = $header.'.'.$claims;
            if (! openssl_sign($unsigned, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
                throw new \RuntimeException('Could not sign the FCM service-account assertion.');
            }
            $assertion = $unsigned.'.'.$encode($signature);

            $response = Http::asForm()->acceptJson()->timeout(12)->post($tokenUri, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $assertion,
            ]);
            if (! $response->successful() || ! is_string($response->json('access_token'))) {
                throw new \RuntimeException('Google OAuth did not issue an FCM access token: '.mb_substr((string) $response->body(), 0, 300));
            }

            return $response->json('access_token');
        });

        return [$projectId, $accessToken];
    }

    /**
     * Read and validate the service-account key file.
     *
     * @return array{client_email: string, private_key: string, project_id: string, token_uri: string}
     */
    private function serviceAccount(): array
    {
        if (! config('services.fcm.enabled')) {
            throw new \RuntimeException('FCM_ENABLED is false.');
        }

        $path = $this->serviceAccountPath();
        if ($path === null) {
            throw new \RuntimeException('The FCM service-account key file is not configured (FCM_SERVICE_ACCOUNT_PATH).');
        }

        if (! is_file($path) || ! is_readable($path)) {
            throw new \RuntimeException('The FCM service-account key file is missing or unreadable at '.$path.'.');
        }

        $serviceAccount = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $email = $serviceAccount['client_email'] ?? null;
        $privateKey = $serviceAccount['private_key'] ?? null;
        $tokenUri = $serviceAccount['token_uri'] ?? 'https://oauth2.googleapis.com/token';
        $projectId = config('services.fcm.project_id') ?: ($serviceAccount['project_id'] ?? null);

        if (! is_string($email) || ! is_string($privateKey) || ! is_string($projectId) || $projectId === '') {
            throw new \RuntimeException('The FCM service-account key is missing client_email, private_key, or project_id.');
        }

        return [
            'client_email' => $email,
            'private_key' => $privateKey,
            'project_id' => $projectId,
            'token_uri' => is_string($tokenUri) && $tokenUri !== '' ? $tokenUri : 'https://oauth2.googleapis.com/token',
        ];
    }

    /**
     * Resolve FCM_SERVICE_ACCOUNT_PATH to a real file location.
     *
     * Deployments usually store the key inside the project (for example
     * `storage/app/firebase/service-account.json`). PHP resolves a relative path
     * against the current working directory, which is `public/` under php-fpm,
     * so a relative value is anchored to the project root here instead. Both
     * absolute paths and Windows drive paths are returned untouched.
     */
    private function serviceAccountPath(): ?string
    {
        $path = config('services.fcm.credentials_path');
        if (! is_string($path)) {
            return null;
        }

        $path = trim($path, " \t\n\r\0\x0B\"'");
        if ($path === '') {
            return null;
        }

        if (str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('~^[A-Za-z]:[\\\\/]~', $path) === 1) {
            return $path;
        }

        return base_path($path);
    }
}
