<?php

namespace App\Observers;

use App\Features\Notifications\Services\FirebaseCloudMessaging;
use App\Features\Notifications\Services\NotificationTemplateService;
use App\Models\Notification;
use App\Models\NotificationTemplate;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Support\Facades\Log;
use Throwable;

final class NotificationObserver implements ShouldHandleEventsAfterCommit
{
    public function __construct(
        private readonly FirebaseCloudMessaging $messaging,
        private readonly NotificationTemplateService $templates,
    ) {}

    public function created(Notification $notification): void
    {
        $user = $notification->user;
        if (! $user || $user->trashed()) {
            return;
        }

        $template = $this->templates->templateFor($notification->type);

        // Participation in the pipeline must never break the business action that
        // created the notification, so both channels are fenced individually.
        try {
            $this->sendPush($notification, $template);
        } catch (Throwable $error) {
            report($error);
        }

        if ($template) {
            try {
                $this->templates->sendNotificationEmail($notification, $template);
            } catch (Throwable $error) {
                report($error);
            }
        }
    }

    private function sendPush(Notification $notification, ?NotificationTemplate $template): void
    {
        if (! $this->templates->pushEnabled()) {
            Log::debug('Push notification skipped: the global switch is off.', ['notification_id' => $notification->id]);

            return;
        }

        // A template turns push on or off for one event type. Notifications whose
        // type has no template row yet (a new event, or a database that was
        // migrated without the seeder) still push their inbox copy instead of
        // silently disappearing from the device.
        if ($template && ! $template->firebase_status) {
            Log::debug('Push notification skipped: the template is disabled.', [
                'notification_id' => $notification->id,
                'template' => $notification->type,
            ]);

            return;
        }

        $copy = $this->templates->pushCopy($notification, $template);
        $this->messaging->send($notification, $copy['title'], $copy['body']);
    }
}
