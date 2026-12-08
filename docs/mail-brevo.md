# Brevo mail

The platform sends its mail through [Brevo](https://www.brevo.com) (formerly Sendinblue).
Brevo's dashboard key starts with `xkeysib-` and is an **API key, not an SMTP
password**, so `brevo` is a real mail transport: the message is posted to
`POST https://api.brevo.com/v3/smtp/email` over HTTPS instead of opening a socket
on port 587. Nothing has to be installed on the server for it, and outbound
SMTP does not have to be open.

## What is implemented

| Piece | Where |
| --- | --- |
| Transport (payload building, API call, error mapping) | `App\Application\Mail\BrevoTransport` |
| `brevo` mailer entry (`transport`, `api_key`, `base_url`, `timeout`) | `config/mail.php` |
| Registration of the transport with Laravel's mail manager | `App\Providers\AppServiceProvider::boot()` (`Mail::extend('brevo', …)`) |
| Credentials in the admin console (section *Mail transport → Brevo*) | `App\Application\Settings\EnvironmentSettingsSchema` |
| Mailer choice on the notifications page | `App\Application\Settings\SystemSettingsSchema` (`notifications.email.mailer`) |
| Console status ("Configured" / "Needs server credentials") | `App\Features\Admin\Http\Controllers\Web\NotificationTemplateAdminController::mailerStatus()` |
| Tests | `tests/Feature/BrevoMailTest.php` |

Every mail the platform produces goes through the same path: notification event
templates, password reset codes, support replies and the console's test email all
use `Mail::mailer(<selected mailer>)`, so selecting Brevo switches all of them.

## Environment keys

`.env.example` ships the block below. Only `BREVO_API_KEY` is required.

| Key | Required | Default | Meaning |
| --- | --- | --- | --- |
| `BREVO_API_KEY` | yes | — | Brevo → *SMTP & API → API keys → v3 API key*. Starts with `xkeysib-`. |
| `BREVO_BASE_URL` | no | `https://api.brevo.com` | API host. The bare host, the `/v3` form and a trailing slash are all accepted; the transport always calls `/v3/smtp/email` exactly once. |
| `BREVO_TIMEOUT` | no | `15` | Request timeout in seconds (5–120). The connect timeout is capped at 5 seconds. |
| `MAIL_FROM_ADDRESS` | yes | `hello@example.com` | Envelope sender. It must be a **verified sender** or on an authenticated domain in Brevo. |
| `MAIL_FROM_NAME` | no | `APP_NAME` | Sender display name. |
| `MAIL_MAILER` | yes | `brevo` | Default mailer. `.env.example` now defaults to `brevo`. |

`MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD` and `MAIL_SCHEME` stay
in the file as the plain SMTP fallback described below.

## Configuring a deployment

1. **Paste the key.** Admin → Settings → Environment → *Mail transport → Brevo* →
   **API key**, then save. The field is a write-only secret: it is written to the
   deployment's `.env` as `BREVO_API_KEY=…`, is never rendered back into the
   page, and the audit log stores `[redacted]` for it. The same block also exposes
   **Base URL** and **Request timeout**. If the console reports that `.env` is
   not writable, set the key in the server environment instead.
2. **Select it.** Admin → Notifications → *Mail provider* → **Brevo**. That stores
   `notifications.email.mailer=brevo` and applies to notification mail, password
   reset and support replies. Leaving the setting unset falls back to
   `MAIL_MAILER`, which is `brevo` in `.env.example`.
3. **Turn email on.** The same page has the global email switch
   (`notifications.email.enabled`) and the sender identity
   (`notifications.email.from_address`, `notifications.email.from_name`). The
   sender address must be verified in Brevo.
4. **Send the test email** from the notifications page. A Brevo refusal is shown
   with Brevo's own `code`/`message` instead of a generic failure.
5. **Cache config** on a cached deployment: `php artisan config:cache` after
   editing the environment. The console asks for this when it writes `.env`
   itself.

Brevo account checklist:

- Verify `MAIL_FROM_ADDRESS` under *Senders & IP → Senders*, or authenticate the
  sending domain (SPF, DKIM, DMARC). An unverified sender is the most common
  cause of an HTTP 400.
- Keep the IP allowlist empty unless the server has a fixed address; an allowlist
  makes Brevo reject every call with 401 from an unlisted host.
- Free plans cap sending per day (300 messages) and per second; the transport
  reports HTTP 429 as a rate limit rather than a bad key.

## What Brevo receives

| MIME message | Brevo payload |
| --- | --- |
| `From` (envelope sender) | `sender: {email, name}` |
| `To` / `Cc` | `to[]` / `cc[]` (only sent when present) |
| `Bcc` (envelope-only recipients) | `bcc[]`; a Bcc-only message borrows its first envelope recipient as `to` |
| `Reply-To` | `replyTo: {email, name}`, first address only |
| `Subject` | `subject` |
| HTML part | `htmlContent` |
| Plain-text part | `textContent` (added when the message has one; a plain `Mail::raw()` body arrives here) |
| Attachments | `attachment[]: {name, content}` with base64 content |
| Any other `X-*` header | `headers` object |

Headers that already map onto a payload field (addresses, `Date`, `Message-ID`,
MIME headers) are not repeated inside `headers`. Bodies are re-encoded to UTF-8,
so an accented or naira-prefixed subject arrives intact.

Brevo answers `201 Created` with `{"messageId": "…"}`; the transport treats every
2xx as delivered and returns a Symfony `SentMessage`, which is what Laravel
records in `notification_deliveries` (channel `email`, provider `brevo`).

## Failures and what they mean

| Symptom | Cause |
| --- | --- |
| `Brevo has no API key. Set BREVO_API_KEY …` | The mailer was selected but no key is stored. Nothing was sent. |
| `Brevo refused the message [HTTP 401 unauthorized]: Key not found.` | Wrong, revoked, or other-account key — or the server's IP is not on the account's allowlist. |
| `Brevo refused the message [HTTP 400 …]: sender not valid` | `MAIL_FROM_ADDRESS` is not a verified sender in Brevo. |
| `[HTTP 429 …]` | Brevo rate limit or daily quota reached; retry later. |
| `Brevo could not be reached at …` | DNS/firewall/proxy blocks `api.brevo.com` — use the SMTP relay fallback. |
| Notification delivery row `failed` with the same text | The notification pipeline caught the transport error; `notification_deliveries.failure_reason` holds it (trimmed to 2000 characters). |

The API key itself is never put in an exception message, a log line or the audit
log.

## SMTP relay fallback

Hosts that cannot reach `api.brevo.com` on 443 can use Brevo's SMTP relay through
Laravel's built-in `smtp` mailer — no new keys are needed beyond the existing
`MAIL_*` block:

```dotenv
MAIL_MAILER=smtp
MAIL_SCHEME=smtp
MAIL_HOST=smtp-relay.brevo.com
MAIL_PORT=587
MAIL_USERNAME=your-brevo-login@example.com   # SMTP login, not the API key
MAIL_PASSWORD=<SMTP key from Brevo → SMTP & API → SMTP>
```

Then choose **SMTP** as the mail provider on the notifications page. The sender
rules above still apply.

## Testing locally

- Set `MAIL_MAILER=log` (or `array`) to keep messages out of Brevo while
  developing; the mailer selector on the notifications page still validates the
  chosen provider.
- The feature tests fake the HTTP client, so no key and no network are needed:
  `php artisan test --filter=BrevoMailTest`.
- Do not commit a real key. `.env.example` holds an empty `BREVO_API_KEY=` and
  `.env` is ignored by Git; if a key is ever exposed, revoke it in Brevo and paste
  the replacement in the console.
