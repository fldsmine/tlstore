# Welcome and referral emails

Two messages are produced when an account is created:

| Event | Recipient | Template `act` | Inbox message |
| --- | --- | --- | --- |
| A new account is created (API registration or first social sign-in) | The new member | `welcome` | `welcome:user:{user_id}` |
| The registration used someone's referral code | The member whose code was used | `referral_signup` | `referral-signup:{new_user_id}` |

Both are ordinary `notifications` rows, so the observer that delivers every other
event handles them: inbox row first, then push through Firebase, then email
through the selected mailer, with each attempt recorded in
`notification_deliveries`. Nothing about them bypasses the platform-wide
`notifications.email.enabled` / `notifications.push.enabled` switches.

## What can silence each message

| | Welcome | Referral signup |
| --- | --- | --- |
| Template `email_status` | Yes — off means no email | Yes — off means no email |
| Template `firebase_status` | Yes — off means no push | Yes — off means no push |
| Member's `UserNotificationPreference` (`system` category) | **No** | n/a |
| Member's `UserNotificationPreference` (`referrals` category) | n/a | **Yes** — off means no email and no push |
| Platform e-mail / push switches | Yes | Yes |
| Inbox notification | Always created | Always created |

The welcome mail is onboarding, not marketing: a member who registers without
ticking the consent box has every preference row switched off, and would
otherwise never learn how the platform works. It therefore ignores category
preferences — `Notification::bypassesPreferences()` is the single place that
decides this — and is governed by the template's own switches instead.

The referral notice is an optional update, so it follows the referrer's
`referrals` preference like every other event notification. A referrer who turned
referral email off still gets the inbox message, still has the signup attributed
to them (`referral_attributions`), and still earns the referral reward when the
plan pays one; only the email and push are skipped.

## The templates

Both rows ship in `NotificationTemplateSeeder` and reach an already-provisioned
database through
`database/migrations/2026_12_10_160000_sync_welcome_and_referral_templates.php`,
which runs the seeder (it only inserts missing rows). Re-running

```sh
php artisan db:seed --class=NotificationTemplateSeeder
```

is always safe and never overwrites wording an administrator has edited.

| Column | Content |
| --- | --- |
| `subject` | `Welcome to {{site_name}}, {{fullname}}` / `{{referred_username}} joined with your referral code` |
| `email_body` | Designed HTML: heading, a three-column "how you earn" card (welcome) or a signup card (referral), a call-to-action button and a closing note. Table-based, inline styles only — the same markup rules the template editor enforces. |

Both bodies follow the shared email design used by every other event template —
status chip, detail card, "what happens next" list and a promotional block — so
the welcome and referral mail look like the rest of the platform's mail. The
full set of templates, their shortcodes and the palette is documented in
[notification-templates.md](notification-templates.md).
| `firebase_body` | The plain-text copy: one or two sentences with the same tokens. It is the push body and the plain-text version of the mail. |
| `email_status` / `firebase_status` | On for both, so a fresh deployment delivers them. |
| `sms_body` / `sms_status` | Empty / off, like every other template (no SMS provider) |

Tokens used:

| Token | Welcome | Referral | Source |
| --- | --- | --- | --- |
| `{{fullname}}` | ✓ (the new member) | ✓ (the referrer) | notification recipient |
| `{{site_name}}`, `{{site_url}}` | ✓ | ✓ | `config('app.*')` |
| `{{referral_code}}` | ✓ — the new member's own code | ✓ — the code that was used | notification `data` |
| `{{referred_name}}`, `{{referred_username}}` | — | ✓ | notification `data` |
| `{{joined_at}}` | — | ✓ | notification `data` (formatted date) |

Both bodies are wrapped by the shared layout (`EmailLayout`), so the header,
platform prompt and footer are the same as every other email; only the card in
the middle is authored per event. The template editor previews each body inside
that layout, and the link in each body is written as `href="{{site_url}}"` — the
sanitiser keeps a pure-token `href`/`src` through the save, and the resolved URL
is scheme-checked when the mail is rendered.

## Where the work happens

| Piece | Path |
| --- | --- |
| Creates both notifications (idempotent keys) | `app/Application/Actions/Identity/NotifyNewRegistration.php` |
| Registration calls it with the referrer's code and the new member's own code | `app/Application/Actions/Identity/RegisterUser.php` |
| First social sign-in calls it for the welcome mail only | `app/Application/Actions/Identity/SocialLogin.php` |
| Preference exemption for onboarding | `app/Models/Notification::bypassesPreferences()` |
| Email/push paths honouring it | `NotificationTemplateService::sendNotificationEmail()`, `FirebaseCloudMessaging::send()` |
| Template defaults | `database/seeders/NotificationTemplateSeeder.php` |
| Tests | `tests/Feature/WelcomeAndReferralNotificationTest.php` |

Both notifications are written with `firstOrCreate` on a deterministic
`notification_key`, so a retried or duplicated registration cannot send the same
person the same email twice. The observer fences its own failures, so a broken
mail provider never fails a registration.

## Changing the wording

Edit either template at **Admin → Email & notification templates →
Welcome message / Referral signup**. The editor shows the available shortcodes,
previews the body inside the real layout, and switching `email_status` or
`firebase_status` off stops that channel for every future registration.

To stop the welcome email platform-wide, switch its `email_status` off (or the
global email switch). To stop referral notices for one member, switch referral
email off in that member's notification preferences; to stop them for everyone,
switch the template's `email_status` off.

## Testing

```sh
php artisan test --filter=WelcomeAndReferralNotificationTest
```

The suite covers a consent-less registration receiving the welcome mail, the
template switch and the platform switch silencing it, a social signup with no
preference rows, the referral mail and delivery record for a referrer who allows
referral updates, the same referrer not being emailed when they switched it off
(while the attribution and inbox message remain), and that both seeded bodies
survive the sanitiser as designed HTML with a plain-text push copy.
