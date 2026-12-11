# Mail and account recovery

## Mailer selection

Set `MAIL_MAILER` to `brevo`, `smtp`, `resend`, `mailgun`, or `mailjet`. `brevo` is the platform default and is described in [mail-brevo.md](mail-brevo.md); the other named mailers use SMTP relays so the application does not need provider-specific transport packages:

- `brevo`: `BREVO_API_KEY` (an `xkeysib-…` API key), optional `BREVO_BASE_URL`/`BREVO_TIMEOUT`. Brevo is called over HTTPS (`POST /v3/smtp/email`); no SMTP port is needed. `MAIL_FROM_ADDRESS` must be a verified sender in Brevo.
- `smtp`: `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_SCHEME`
- `resend`: `RESEND_API_KEY` plus the Resend SMTP host, port, and username. The API key is used as the SMTP password.
- `mailgun`: Mailgun SMTP host, port, username, and password. Use the matching host for the account's region.
- `mailjet`: `MAILJET_API_KEY` and `MAILJET_SECRET_KEY` with the Mailjet SMTP relay.

Set `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`, and `SUPPORT_EMAIL` for outgoing account mail and support links. After changing environment configuration on a cached deployment, run `php artisan config:cache`.

## Notification templates and delivery

The admin console at `/admin/notifications` manages the global email and push switches, sender identity, selected mailer, and event templates. Mailer credentials remain in the server environment; the system setting selects which configured Laravel mailer is used. Delivery can also be checked from this page with a test email, which is sent in the same global layout so the recipient sees exactly what a notification email looks like.

`notification_templates` is seeded with current app event templates. Each template has independent email, push, and SMS fields. Email or push is delivered only when the global channel and matching template are enabled. Optional email category preferences are respected for event notifications; password recovery uses the global email switch and its own template. SMS fields and switches are stored for later but are not connected to an SMS provider or delivery path.

Templates support `{{shortcode}}` replacements shown on their edit page. Only the template body is authored per event: every email is wrapped in the shared layout described below, and push bodies are sent through Firebase. Each seeded `email_body` is a designed message — heading, status chip, detail card, "what happens next" list and a promotional call to action — and its `firebase_body` is the plain-text push copy of the same facts; both are rebuilt from the notification's own `data`, so a template can only state what the action actually recorded. The catalogue of events, their shortcodes and the design rules lives in [notification-templates.md](notification-templates.md). Email delivery results for notification events are recorded in `notification_deliveries`.

The welcome and referral signup emails have their own page: [welcome-and-referral-emails.md](welcome-and-referral-emails.md). In short, `welcome` is onboarding and does not follow the member's category preferences (only the template's `email_status`/`firebase_status` and the platform switches silence it), while `referral_signup` does follow the referrer's `referrals` preference.

## Global email layout

Every email built from `notification_templates.email_body` — event notifications and password reset — is wrapped in one shared layout made of four sections:

1. **Header**: the platform logo (or the brand name when no logo URL is set), the brand name and a tagline on the header colour, finished with an accent rule.
2. **Body**: the event template's `email_body`, unchanged.
3. **Platform prompt**: a standing invitation to review apps, share ads and earn, with a call-to-action button.
4. **Footer**: the active social handles from **Social platforms**, the reason the email was sent, a support address, privacy and terms links, and a copyright line.

The layout is stored in the `notifications.email.layout` system setting and edited at `{admin_path}/notifications/email-template`, linked from the top of `{admin_path}/notifications`. The page previews the saved layout next to the form, can preview any event template's body inside it, and has a **Preview changes** button that renders unsaved values in a new tab without saving. Saving is audited as `email_layout.updated`.

Notes:

- The logo must be an absolute `https` URL, because email clients cannot resolve relative paths; the default is the site logo at `{APP_URL}/images/logo.png`. A deployment that has never opened the page still sends the default layout from `App\Features\Notifications\Services\EmailLayout`.
- Colours are validated as six-digit hex, and links are restricted to `http(s)`/`mailto` when the layout is rendered, so a bad value can never break a send.
- The layout supports the tokens `{{year}}`, `{{brand_name}}`, `{{support_email}}` and `{{site_url}}` in every text field.
- The markup is table-based with inline styles (no flexbox, no external CSS) for Outlook and mobile clients, and the template editor's preview uses the same header and footer.

## Password recovery

`POST /api/v1/auth/forgot-password` accepts an email and sends a one-time reset token when it belongs to an active account. The response does not disclose whether the account exists. Tokens expire after 60 minutes and requests are throttled. The app's reset form accepts the email, token, and new password at `POST /api/v1/auth/reset-password`.

## Account deletion

Deleting an account sets `deleted_at`, revokes API tokens and push devices, and keeps its account data for a 30-day recovery/support window. Login attempts with the correct credentials show an account status page with support contact details. Deleted users are purged by running:

```sh
php artisan users:purge-deleted
```

Use `--days=30` (the default) to set a different retention period. Schedule this command daily in the deployment scheduler to automatically purge accounts when they pass the retention window.
