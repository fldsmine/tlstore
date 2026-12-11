# Push notifications

The app uses Firebase Cloud Messaging (FCM) for remote delivery. The Laravel API records each notification in the inbox, then sends it to the user's active device tokens. Delivery attempts are recorded in `notification_deliveries`.

## Firebase project setup

1. Create or select a Firebase project and register Android app `pynith.tlstore.review` and iOS app `pynith.tlstore.review`.
2. Enable Firebase Cloud Messaging API (V1) for the project.
3. For iOS delivery, upload an Apple Push Notifications authentication key to Firebase, enable Push Notifications and Background Modes in the iOS Runner target, and use a provisioning profile with the Push Notifications entitlement.
4. Generate a Firebase service-account key for the server and store it outside the web root. Grant its service account permission to send FCM messages. Never commit this private key.

## Laravel server configuration

Set these values in the server `.env`:

```dotenv
FCM_ENABLED=true
FCM_PROJECT_ID=your-firebase-project-id
FCM_SERVICE_ACCOUNT_PATH=C:\\secure\\firebase-service-account.json
```

The project ID may be omitted when it is present in the service-account file. After changing environment values on a deployed server, refresh Laravel's config cache.

`FCM_SERVICE_ACCOUNT_PATH` accepts an absolute path (`/home/account/keys/firebase.json`, `C:\secure\firebase-service-account.json`) or a path inside the project (`storage/app/firebase/service-account.json`). A relative value is resolved against the project root, not against PHP's working directory, so it keeps working under php-fpm where the working directory is `public/`.

Push is switched on and off from **Email & notification templates** in the admin console (or `FCM_ENABLED` in `.env`); the key file itself is only ever set on the server.

## Flutter client configuration

Pass the Firebase app options as Dart defines when running or building the Flutter app. These identify the client apps; they are not the service-account credentials.

```powershell
flutter run -d RF8NB1PBB7W `
  --dart-define=API_BASE_URL=https://gptminpro.online/api/v1/ `
  --dart-define=FIREBASE_PROJECT_ID=your-firebase-project-id `
  --dart-define=FIREBASE_MESSAGING_SENDER_ID=your-sender-id `
  --dart-define=FIREBASE_ANDROID_API_KEY=your-android-api-key `
  --dart-define=FIREBASE_ANDROID_APP_ID=your-android-app-id `
  --dart-define=FIREBASE_IOS_API_KEY=your-ios-api-key `
  --dart-define=FIREBASE_IOS_APP_ID=your-ios-app-id
```

Add `FIREBASE_STORAGE_BUCKET` if it is present in the Firebase app options. The app asks for notification permission after sign-in, registers and refreshes FCM tokens through `/api/v1/devices`, displays foreground messages locally, and opens the in-app notification inbox when a notification is tapped. Logout revokes the registered device token.

## Events that send notifications

Admin decisions for app reviews, ad shares, manual deposits, withdrawals, campaign orders and manually settled gateway payments create inbox notifications, along with review and share submissions, subscriptions, support replies and admin messages. Registration adds two more: the `welcome` message for the new member and a `referral_signup` notice for the member whose code was used (see [welcome-and-referral-emails.md](welcome-and-referral-emails.md)). The notification observer sends each new notification after its database transaction commits. Failed and successful delivery attempts are recorded per device.

Push follows the member's per-category preference, with one exception: `welcome` is onboarding and ignores the preference rows, so a member who registered without consent still receives it. Its template's `firebase_status` switch (and the global push switch) remain the way to silence it.

Every notification pushes even when its event has no template row yet: the inbox title and body are used as the push copy. A template adds per-event wording and a per-event switch. Seeded `firebase_body` values are plain text with the facts of the event — the app or campaign name, the amount and currency, the decision and its reason, the ticket number — plus the next step, so a tray notification is useful on its own; the HTML version of each message goes out by email (see [notification-templates.md](notification-templates.md)).

## Checking a deployment

**Email & notification templates → Push delivery** in the admin console lists every gate in order and shows the result of each one:

| Check | What a failure means |
| --- | --- |
| Push notifications switched on | The `notifications.push.enabled` system setting is off, so the observer never calls Firebase. |
| Firebase integration (`FCM_ENABLED`) | `FCM_ENABLED` is false in the server environment. |
| Service-account key file | The file at the resolved path is missing, unreadable by the web user, or has no `client_email`/`private_key`/`project_id`. |
| Firebase project | `FCM_PROJECT_ID` (or `project_id` inside the key) is empty. |
| Google OAuth access token | Google refused the assertion: a revoked/deleted key, clock skew, or the FCM API disabled for the project. |
| Registered devices | Nobody has signed in on a phone with notifications allowed, so there is nothing to send to. |
| Deliveries in the last 24 hours | Success and failure counts straight from `notification_deliveries`. |
| Most recent push failure | The exact string Firebase (or the credential check) returned for the newest failed attempt. |

The **Send test push** form on the same card creates a real notification for one account (email address or username) and reports what Firebase answered for each of its devices. It follows the same code path as production pushes, including the `Product updates` per-user preference, so a switched-off preference is reported instead of silently skipped.

## Why a push did not arrive

A notification reaches a phone only when all of these are true:

1. `notifications.push.enabled` is on and the event template's push switch has not been turned off.
2. The account has an active `user_devices` row (`revoked_at` is null) whose token still belongs to the Firebase project.
3. The user's push preference for the notification category is on (`user_notification_preferences.push_enabled`, default on; `account` is locked on).
4. `FCM_ENABLED` is true and the service-account key is readable.
5. Google issues an access token for `https://www.googleapis.com/auth/firebase.messaging`.
6. On Android the app created its `trustlens_updates` channel and the user allowed notifications; on iOS the Runner target has the Push Notifications capability and an APNs key is uploaded to Firebase.

Failures are intentionally non-fatal — a broken token must never break a withdrawal — so nothing is thrown to the caller. Read the reason from `notification_deliveries.failure_reason` for the affected `notification_id`, or from the console card above. Tokens that Firebase reports as `UNREGISTERED`, `SENDER_ID_MISMATCH` or `NOT_FOUND` are revoked automatically.

## Templates on an existing database

`notification_templates` starts empty. `php artisan migrate` fills the default rows through `NotificationTemplateSeeder` (an `act` that already exists is left untouched), so an upgrade from an older deployment gets the new event types too. Running `php artisan db:seed --class=NotificationTemplateSeeder` is always safe and only inserts what is missing.
