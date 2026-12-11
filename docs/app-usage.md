# App usage (mobile vs web)

The question this feature answers is the one downloads cannot: **how many
members actually use the product, and on which client?** The phone build and the
web build are the same Flutter app talking to the same API, so the server has to
be told which one is calling — and then the console adds it up.

Console page: **Workspace → App usage** (`/admin/app-usage`), linked from the
overview too. Read-only; the area is held by `developer`, `super_admin` and
`admin` (see `config/admin_permissions.php`).

## How a request is attributed

Every authenticated member request passes through `app.usage`
(`App\Http\Middleware\RecordAppUsage`), which classifies the client and records a
heartbeat. Two signals, in this order:

| Signal | Values | Notes |
|---|---|---|
| `X-App-Platform` header | `android`, `ios`, `web`, `desktop`, `mobile` | Sent by the app on every request (`review/lib/config/api_config.dart`, `ApiConfig.clientHeaders`). Exact. |
| `X-App-Version` header | build string, e.g. `1.4.2+57` | Optional; set once at startup in `review/lib/main.dart` from the app's own version constants. |
| `User-Agent` fallback | — | For builds already in the field that predate the header. `Dart/3.x (dart:io)` is the installed app; a browser agent is the web build. A Dart mobile agent cannot say Android or iOS, so it is recorded as `mobile` — still counted as the app, just without the store-level split. |

Classification lives in `App\Features\AppUsage\Application\ClientProfile`, so the
middleware and the console cannot drift apart.

Impersonation sessions are **not** counted: an administrator looking through a
member's eyes is not that member using the app (the token name starts with
`admin-impersonation:`).

## What is stored

Three tables (`2026_12_12_000001_create_user_app_activity_tables.php`):

| Table | Shape | Answers |
|---|---|---|
| `user_app_sessions` | one row per member per platform, with `first_seen_at`, `last_seen_at`, `app_version`, `ip_address` | "Has this member used the phone app?" and "when were they last seen there?" |
| `user_app_daily` | one row per member per day per platform | Daily / weekly / monthly active members, and the trend. Keeping the day in the key means the console groups by date without scanning a log. |
| `user_login_events` | append-only sign-ins with `platform`, `method`, `app_version`, IP and user agent | How many people sign in, how, and from which client |

Writes are throttled to one per member, per platform, per minute
(`RecordAppActivity::THROTTLE_SECONDS`) through a cache flag, so a screen that
fires six requests costs one write. Two upserts, keyed on unique indexes, so
concurrent requests cannot duplicate a row. Telemetry never breaks a request: a
failure is reported and the API carries on.

Sign-ins are recorded where a member token is minted — password login,
registration (`register`), social login (`social:google|facebook|telegram`) and a
cleared two-factor challenge (`two_factor`) — so a password entered before the
authenticator code is not counted twice.

## What the page shows

- **Tiles** — members using the app in the range (and what share of all members),
  on the mobile app, on the web app, on both, active today and in the last 7 days,
  sign-ins (plus today), members ever seen, live push devices (plus revoked), new
  members.
- **Mobile or web** — the split bar, with the overlap called out: a member on both
  is one user in the total and one in each half, so the halves are not added up.
- **Daily active members** — the last 14–21 days, mobile stacked above web.
- **Clients in the range** — per platform: members, share, days active, members
  ever seen, sign-ins, last seen.
- **How members sign in** — password, new account, two-factor, each social
  provider.
- **Push registration** — devices and members per platform (`user_devices`), which
  is the one place the phone OS is certain even for older builds.
- **Builds reporting** — members per platform and app version.
- **Recent sign-ins** — filterable by client, paginated.

Ranges are `?days=7|30|90` (anything else falls back to 30), client filter is
`?platform=web`, so every view is a bookmarkable URL and the page needs no
JavaScript.

## Things worth knowing

- **Numbers are members, not requests.** Everything is `count(distinct user_id)`.
- **Tracking starts at deploy.** "Ever seen" begins the day the migration runs;
  it is not backdated from `personal_access_tokens`, which would double-count
  token refreshes. Expect the tile to grow from zero.
- **Old builds show as `Mobile app (OS not reported)`** until they update; the
  platform table explains this inline so nobody reads it as a bug.
- **A member on two phones is one member and two devices.** The device table
  counts rows; every user count is distinct.
- **Push devices undercount usage** — a member has to allow notifications to
  appear there, which is exactly why usage is measured from API requests instead.
- **Housekeeping:** `user_app_daily` grows by one row per member per day per
  platform, and `user_login_events` by one row per sign-in. Neither is pruned
  automatically; a yearly `DELETE ... WHERE activity_date < ?` (or a scheduled
  command) keeps the tables small without losing the current year's trend. The
  report only ever reads a 90-day window.

## Tests

`tests/Feature/AppUsageAdminTest.php` covers the classification (header, user
agent fallback, impersonation exclusion), registration and login events, the
report's arithmetic (mobile, web, both, sign-ins, devices), the range and client
filters, the role gate, and the dashboard and sidebar links.
