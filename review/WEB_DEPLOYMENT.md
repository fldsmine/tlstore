# Flutter web build

`public/web` is where the built bundle is stored in the repository. It is **not**
a URL: the app is served from the root of the web app host (`WEB_APP_URL`,
`https://web.tlstore.org`), so its pages are the bare paths (`/login`,
`/dashboard`, …) and `/web/` must not exist on any host. The bundle is therefore
built with `--base-href=/` — the build scripts pass it for you; never build with
`/web/` as the base, or every route moves under `/web/` and a second address is
created for every screen.

Firebase Web values for this project are configured by default. The environment
variables below can override them when needed:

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

The build script creates `build/web/firebase-messaging-sw.js`. Publish the
contents of `build/web` into `public/web` (`rsync -a --delete build/web/ public/web/`,
keeping `.htaccess`; it is part of the repository, not the build). The worker is
served at `/firebase-messaging-sw.js` with root scope so it can receive
background notifications while the Flutter page is served at `/`.

The site must be hosted over HTTPS (or localhost during development) for
browser secure storage and Firebase messaging.

## Hosting

Two hostnames, two document roots:

| Host | Document root | Serves |
| --- | --- | --- |
| `WEB_APP_URL` (`web.tlstore.org`) | `public/web` | the app at `/`, `/login`, `/dashboard`, … |
| `APP_URL` (`tlstore.org`) and the admin host | `public` | the marketing site, the API, the admin console |

The bundle has to own its host root because its routes are absolute. Four ways
to get that wrong, in the order they usually happen:

1. **A `/web/` base in the build.** Every route resolves under `/web/`
   (`web.tlstore.org/web/login`), and the storage folder becomes part of the
   public address. Build with `--base-href=/` (the scripts do).
2. **Pointing the web vhost at `public`.** The entry page loads, then
   `/main.dart.js` 404s. Either point the vhost at `public/web`, or keep
   `public` and let Laravel serve the bundle files (`routes/web.php` does this
   for the host in `WEB_APP_URL`); the docroot is faster — it skips PHP for a
   4.7 MB JavaScript file.
3. **Leaving `/web/` reachable on the other host.** `public/.htaccess` refuses
   it, and so does the Laravel catch-all, so `tlstore.org/web/` is a 403/404
   rather than a second copy of the app.
4. **No SPA fallback.** On a static root, unknown paths must return
   `index.html` or `/history` 404s on refresh. `public/web/.htaccess` does it,
   and refuses a missing *file* instead of answering it with HTML.

Nginx equivalent of `public/web/.htaccess`:

```nginx
server {
    server_name web.tlstore.org;
    root /var/www/tlstore/public/web;

    # /web/ is not a URL here either.
    location ^~ /web/ { return 404; }

    # A missing file is a broken deploy, not a route.
    location ~* \.[a-z0-9]+$ { try_files $uri =404; }

    location / {
        try_files $uri $uri/ /index.html;
    }

    location = /index.html {
        add_header Cache-Control "no-cache, must-revalidate";
    }
}
```

and on the marketing host, so the bundle is not published twice:

```nginx
location ^~ /web/ { return 404; }
```

Do not cache these version-sensitive files — `/index.html`,
`/flutter_bootstrap.js`, `/flutter_service_worker.js`, `/version.json` and
`/main.dart.js`. `public/web/.htaccess` and the Laravel entry route already send
`no-cache, must-revalidate`; a static host needs the equivalent rule. If a
browser continues to show an old build after deployment, clear that site's
stored data and unregister its old service worker once, then reload.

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
| `/topup?intent=<id>` | Funding, resuming a hosted-gateway checkout that was started elsewhere |
| `/explore` | The public landing page inside the app (open to visitors) |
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
purchase, the add-on purchase sheet, wallet detail and payment-details setup. While one of those is
open the bar keeps the parent path, and `goAndClearStack` pops it before sign-out or a deep link
moves the app.

### Coming back from a hosted checkout

`GET /payments/return?intent_id=<id>` (Laravel, `payments.return`) is the URL every gateway is given
in `PAYMENT_RETURN_URL`. It used to answer with a 302 to `trustlens://payment-return?intent_id=…`,
which only a phone can open — a desktop customer who had just paid landed on a browser error page.

It now renders `resources/views/payments/return.blade.php`, which:

1. tries the `trustlens://` scheme, so an installed app takes over exactly as before;
2. if the page is still visible after ~1.4 s (no app answered), continues to
   `{WEB_APP_URL}/topup?intent=<id>`, where the router opens `/topup` and `TopUpScreen` resumes the
   checkout through `topups/<id>/check`.

The response is `no-store` with `Referrer-Policy: no-referrer`, and the page is `noindex`. If
`WEB_APP_URL` is empty the fallback uses `APP_URL`, so the link is never relative.

### Cold starts on a phone

The browser keeps its own memory on the web; a phone does not. `lib/core/navigation/route_memory.dart`
writes the current location to `trustlens.last_location` whenever the router settles, and
`main.dart` opens there on the next cold start. Only known, non-transient pages are stored —
`/`, `/login`, `/register`, `/auth/telegram` and one-time `/ref/<code>` links always open the entry
screen, and a stored location that is not a path (a foreign URL, say) is ignored.

The app owns the host root (`WEB_APP_URL`), because its routes are absolute. There is no
`/web-app/` preview path any more: with base `/` it could not load its own assets. To preview the
bundle locally, run it under its own host (`/etc/hosts` entry, or a second port), not under a
sub-path.

If the site is served by a static host instead of Laravel, it must rewrite unknown paths to
`/index.html` (see *Hosting* above) or these URLs 404. If `flutter pub get`
rejects `go_router: ^18.0.0`, the build machine's Flutter is older than 3.44 and `^17.0.0` is the
floor that supports the same API.
