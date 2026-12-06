# Flutter web build

The web bundle is hosted by Laravel from `public/web`, while Laravel serves the
Flutter entry page at `/` and its client-side routes. Build the bundle with the
web base path before copying `build/web/*` to `public/web/`. Firebase Web
values for this project are configured by default. The environment variables
below can override them when needed:

```powershell
# Optional overrides for the Firebase Web config.
# $env:FIREBASE_WEB_API_KEY = '...'
# $env:FIREBASE_WEB_APP_ID = '...'
# $env:FIREBASE_WEB_AUTH_DOMAIN = '...'
# $env:FIREBASE_WEB_VAPID_KEY = '...'
.\tool\build_web.ps1
```

Use the Web app registered under the `tl-store-application` Firebase project.
The VAPID key is the public key from Firebase Cloud Messaging's Web Push
certificates page. These values are public client configuration, not the
Firebase service-account credentials used by Laravel to send notifications.

The build script creates `build/web/firebase-messaging-sw.js`. Copy the
contents of `build/web` into Laravel's `public/web` directory. Laravel serves
the worker at `/firebase-messaging-sw.js` with root scope so it can receive
background notifications while the Flutter page is served at `/`.

The site must be hosted over HTTPS (or localhost during development) for
browser secure storage and Firebase messaging.

For deployments behind Nginx, do not cache these version-sensitive files:
`/web/index.html`, `/web/flutter_bootstrap.js`,
`/web/flutter_service_worker.js`, `/web/version.json`, and
`/web/main.dart.js`. The Laravel route already sends the app entry response
with `no-store` headers; direct static requests need the equivalent Nginx
rule. If a browser continues to show an old build after deployment, clear that
site's stored data and unregister its old service worker once, then reload.

## Administrator impersonation hand-off

Super administrators can open the web build already signed in as a user (admin console →
Users → account → *Impersonate*, or the Flutter admin screens → user → *Impersonate*). The
hand-off relies on three things that are easy to break in a deployment:

1. **`WEB_APP_URL` points at the web build.** The link is
   `<WEB_APP_URL>/?impersonation=<code>` and is built from that setting, not from `APP_URL` (the
   admin/API host). Set `WEB_APP_URL` to the host that serves `public/web/index.html`; if it is
   empty the link falls back to `APP_URL`. If a proxy rewrites that root to another path or strips
   query strings, the code never reaches the app.
2. **HTTPS (or localhost).** `flutter_secure_storage` needs a secure context on the web, so the
   redeemed session cannot be stored over plain HTTP.
3. **No aggressive caching of `/`.** The entry page sends `no-cache, must-revalidate` via Laravel
   (it must revalidate, but it may stay in the back/forward cache — see *URLs* below); keep the
   equivalent rule on static hosts, otherwise a cached page keeps replaying an old code (which is
   single use and fails on the second attempt).

The code is removed from the address bar as soon as it is redeemed, and the impersonated session
ends with the tab or after `ADMIN_IMPERSONATION_SESSION_MINUTES`.

## URLs, refresh and returning from external flows

The app runs on a router (`lib/core/navigation/app_router.dart`) with the **path** URL strategy,
so the address bar always names the screen; the paths and the sign-in guard live next to it in
`lib/core/navigation/app_routes.dart`, and the sign-out flow in `session_actions.dart`. Laravel serves the Flutter entry page for every path
on the web host (`routes/web.php`, `webapp.spa`), which is what makes these URLs work without a
`try_files` rule of their own.

| Path | Screen |
| --- | --- |
| `/` | Intro tour on a first visit, otherwise sign-in (or the dashboard when signed in) |
| `/login`, `/register` | Sign-in / registration; `?ref=CODE` prefills a referral code |
| `/dashboard` | The signed-in app |
| `/auth/telegram` | Telegram sign-in hand-off; `?screen=register` picks the registration form |
| `/ref/CODE` | Share link: rewrites to `/register?ref=CODE` |
| `/apps`, `/ads` | App-review and ad-share listings |
| `/tasks`, `/vas`, `/subscriptions`, `/topup`, `/transfer`, `/campaigns` | Task list, value-added services, plans, funding, transfer, campaign creation |
| `/referrals`, `/rankings`, `/notifications`, `/history`, `/payout` | Referral team, leaderboard, inbox, transactions, withdrawals |
| `/profile`, `/settings`, `/support`, `/faq`, `/about` | Account and help |
| `/legal/privacy`, `/legal/terms` | Legal documents (`/privacy` and `/terms` stay Laravel-rendered pages for the public site) |

What this buys, and what must not regress:

- **Signing in changes the URL.** The auth screens adopt the session and `context.go` to
  `/dashboard`; the router used to be a `MaterialApp(home:)` stack, so the bar stayed on
  `/register` and a reload replayed registration.
- **A reload, bookmark or shared link lands on the same screen.** The guard sends a signed-out
  visitor to `/login?next=<page>`; only same-app absolute paths are accepted, so `?next=` cannot
  be used as an open redirect.
- **Returning from an external tab keeps the page.** Two halves: external links open another tab,
  and the entry document is served `no-cache, must-revalidate` instead of `no-store`. `no-store`
  removes the document from the browser's back/forward cache, so returning *reloaded* the app and
  rebuilt the stack from the URL.
- **Telegram keeps a path.** The old link was `{WEB_APP_URL}?telegram_callback=1&…` (a query on the
  root). Those links are rewritten to `/auth/telegram?…`, so a reload repeats the exchange rather
  than replaying whichever screen the browser was on.
- **Deep links reuse the same paths.** `app_links` hands mobile deep links to the same route table
  (share links go to `/register?ref=…`).

The dashboard's drawer, its category tabs and the shortcut cards all push these paths, so a
visitor who refreshes `/topup`, bookmarks `/history`, or comes back from a gateway tab lands on the
same screen. A route pops back to the dashboard with `Back`, and the dashboard refreshes the
account and balances when the screen returns — the behaviour the old `Navigator.push` had.

A few screens stay imperative because they belong to a flow rather than a place: a single VAS
purchase, the add-on purchase sheet, wallet detail, payment-details setup and the public landing
page. While one of those is open the bar keeps the parent path, and `goAndClearStack` pops it before
sign-out or a deep link moves the app.

The app now expects to own the host root (`WEB_APP_URL`), because its routes are absolute. The
Laravel `/web-app/…` preview path still loads the app, but its first navigation points at `/login`
and friends rather than `/web-app/login`; serve the app from the root in any environment whose URLs
matter.

If the site is ever served by a static host instead of Laravel, it must rewrite unknown paths to
`/index.html` (for Nginx, `try_files $uri /index.html;`) or these URLs 404. If `flutter pub get`
rejects `go_router: ^18.0.0`, the build machine's Flutter is older than 3.44 and `^17.0.0` is the
floor that supports the same API.
