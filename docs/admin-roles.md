# Admin roles & permissions

*Rewritten after the permission model was centralised (Nov 2026). The rules now
live in one file — `config/admin_permissions.php` — and are read by an
`AdminRole` enum, a `role:` middleware on every console and admin-API route, the
controllers, the sidebar, the overview and the "Roles & permissions" panel on
`/admin/admins`.*

## Verdict

Roles **are functional and enforced on both surfaces**: every console page and
every `/api/v1/admin/*` endpoint is behind `admin.role:<area>`, and the
controllers repeat the same check from the same map. There is no separate policy
per screen any more — adding an area means adding one entry to the map and
pointing routes at it. What is still missing is a second factor for administrator
sign-in: admin API tokens now expire (30 days by default, `ADMIN_API_TOKEN_DAYS`)
and are revoked when a role changes, the password is reset, or the account is
deactivated or deleted.

## Where the console lives (`ADMIN_PATH`)

Every console route is registered under one prefix, and that prefix now comes
from configuration instead of being hard-coded:

```dotenv
# .env — default is /admin
ADMIN_PATH=manage/console
```

* `config/admin.php` → `'path'` (normalised by `App\Features\Admin\Support\AdminPath`).
* `routes/web.php` registers the group with `Route::prefix(config('admin.path'))->name('admin.')`,
  so **the route names do not change**. `route('admin.users.index')`,
  `route('admin.login')`, `redirect()->route('admin.login')` in
  `EnsureAdminWebAccount`, the sidebar, the dialogs and every AJAX endpoint keep
  working and simply emit the new path.
* Page scripts read the prefix from `window.TL_ADMIN_PATH` (printed by
  `admin/layout.blade.php`), so nothing in `public/js/admin` hard-codes `/admin`.
  Proof/attachment links are built with `route()`, so they follow too.
* Empty, whitespace-only, `..`-bearing or URL-unsafe values fall back to `admin`
  instead of registering a broken route; nested paths (`manage/console`) are
  supported. Refused values are covered by `tests/Unit/AdminPathTest.php`.

Two things to keep in mind when you change it:

1. **Route caching bakes the prefix in** — run `php artisan config:cache` and
   `php artisan route:cache` again after editing `.env` (and `config:clear` /
   `route:clear` when reverting).
2. **This is not access control.** The console is still protected by the `admin`
   guard, `EnsureAdminWebAccount` and the `admin.role:<area>` middleware; moving
   the path only removes the guessable URL. Never point `ADMIN_PATH` at a path
   the public site already serves (`api`, `storage`, `login`, …).

The admin **API** stays on `/api/v1/admin/*` (`routes/api.php`): it is a
namespace for the mobile console, not a page path, and the Flutter admin app
addresses it directly.

## The five roles

`App\Enums\AdminRole` is the canonical list; `admins.role` is still a plain
string column (not cast) so every existing comparison stays a string, but
validation, labels and the permission map all come from the enum.

| Role | Label | Typical job |
| --- | --- | --- |
| `super_admin` | Super administrator | Owner. Everything, including settings, API keys, administrator accounts, role changes and impersonation. |
| `admin` | Administrator | Day-to-day operations: marketplace content, money queues, users, support, messaging. Everything **except** system settings, API keys, administrator accounts, role changes, gateway balances and impersonation. |
| `content_admin` | Content administrator | Catalog and editorial only: apps, ads, packages, questionnaires, review campaigns, social platforms, countries/regions. No users, no money, no messaging. |
| `moderator` | Moderator | Queue work: app reviews, ad shares, social-follow rewards, app reports, campaign requests, support tickets and user sanctions (ban, message, revoke devices). |
| `finance` | Finance | Money queues and method catalogs, plus read-only user accounts and wallet adjustments. |

An unknown value fails every lookup and therefore has no access (fail-closed);
the account editor and `admin:create` only accept the five.

## Capability matrix

`✓` = allowed · `·` = `403`. This is the same text the `/admin/admins` panel
renders, generated from the config map.

| Capability | super_admin | admin | content_admin | moderator | finance |
| --- | :-: | :-: | :-: | :-: | :-: |
| Overview | ✓ | ✓ | ✓ | ✓ | ✓ |
| Users & account pages | ✓ | ✓ | · | ✓ | ✓ |
| Wallet adjustments | ✓ | ✓ | · | · | ✓ |
| Ban, message and revoke devices | ✓ | ✓ | · | ✓ | · |
| Account status, email, sessions, passwords, profile, delete | ✓ | ✓ | · | · | · |
| Impersonate a user | ✓ | · | · | · | · |
| Administrator accounts | ✓ | · | · | · | · |
| Change an administrator role | ✓ | · | · | · | · |
| Gateway payments & manual settlement | ✓ | ✓ | · | · | ✓ |
| Live gateway balances | ✓ | · | · | · | · |
| Withdrawals | ✓ | ✓ | · | · | ✓ |
| Deposit methods & banks | ✓ | ✓ | · | · | ✓ |
| Withdrawal methods | ✓ | ✓ | · | · | ✓ |
| Campaign requests | ✓ | ✓ | · | ✓ | · |
| Manual deposit moderation | ✓ | ✓ | · | · | ✓ |
| Catalog, editorial, packages & locations | ✓ | ✓ | ✓ | · | · |
| Subscription groups overview (`/admin/subscription-groups`) | ✓ | ✓ | ✓ | · | · |
| Ranking levels | ✓ | ✓ | · | · | · |
| Questionnaire version links | ✓ | ✓ | · | · | · |
| Social platforms | ✓ | ✓ | ✓ | · | · |
| Review campaigns | ✓ | ✓ | ✓ | · | · |
| App review moderation | ✓ | ✓ | · | ✓ | · |
| Ad shares & social-follow rewards | ✓ | ✓ | · | ✓ | · |
| App reports | ✓ | ✓ | · | ✓ | · |
| Email & notification templates | ✓ | ✓ | · | · | · |
| Telegram messaging | ✓ | ✓ | · | · | · |
| Support tickets | ✓ | ✓ | · | ✓ | · |
| System settings | ✓ | · | · | · | · |
| API keys & environment | ✓ | · | · | · | · |
| Referrals, audit log & VAS orders | ✓ | ✓ | · | · | · |
| Exchange rates (live reload & manual override) | ✓ | ✓ | · | · | · |

### User-account actions

| Action | super_admin | admin | content_admin | moderator | finance |
| --- | :-: | :-: | :-: | :-: | :-: |
| View list & account pages | ✓ | ✓ | · | ✓ | ✓ |
| Wallet adjustment | ✓ | ✓ | · | · | ✓ |
| Ban / unban, revoke a device, send a message | ✓ | ✓ | · | ✓ | · |
| Change status, verify email, revoke sessions, reset password, delete/restore, edit profile | ✓ | ✓ | · | · | · |
| Impersonate | ✓ | · | · | · | · |

## How a role is enforced

```
config/admin_permissions.php      ← the only place roles are listed
        │
        ├── App\Enums\AdminRole            labels, summaries, valid values
        ├── App\Features\Admin\Support\AdminPermissions
        │        ├── EnsureAdminRole  (`admin.role:<area>`) on console + API routes
        │        ├── controllers      (defence in depth, same map)
        │        ├── sidebar          (layout.blade.php reads areas per link)
        │        ├── overview         (metrics and links filtered by area)
        │        └── /admin/admins    ("Roles & permissions" panel)
        └── route registration       (routes/web.php, routes/api.php)
```

| Surface | Mechanism |
| --- | --- |
| Console pages & endpoints | `->middleware('admin.role:<area>')` per route, plus the controller's own check |
| `/api/v1/admin/*` | the same middleware after `auth:sanctum` + `admin.account` |
| Generic `/admin/modules/{module}` | module → area map, checked by `AdminConsoleController::authorizeModule()` |
| Module consoles (`/admin/console/{resource}`) | area `content` (ranking levels use `content.rank-levels`) |
| Sidebar | each link declares an area; `AdminPermissions::allows()` decides visibility |
| Overview | counters, quick links and the audit table are filtered by area |
| Admin API tokens | 30-day expiry (`ADMIN_API_TOKEN_DAYS`), revoked on role change, password change, deactivation and deletion |

## Changing someone's role on `/admin/admins`

The page is super-administrator only, and now manages roles directly:

* Every card carries a **role selector** (the five labels from `AdminRole`) and
  an **Apply** button. Applying sends `PATCH /admin/admins/{id}/role` with
  `{role}`; the controller validates against `AdminRole::values()`, applies the
  lockout guards, **revokes the account's API tokens**, writes an
  `admin_account.role_changed` audit row (before/after role + number of revoked
  tokens) and returns the refreshed record plus the stat strip.
* Your own card cannot change its own role (the control is disabled, and the
  server refuses with `422` anyway). The last active super administrator can
  never be demoted. Picking the current role is a no-op that revokes nothing.
* The drawer editor still changes roles as part of a full edit, and it now
  revokes tokens when the role in the form differs from the stored one.
* A **Roles & permissions** button opens a panel (or link `?view=roles`) with
  one card per role (accounts count + a plain-English summary), the full
  capability matrix and the module-screen matrix, all generated from the config
  map. It is the in-product version of this document.

## Remaining gaps

1. **No second factor for administrators.** Login is throttled (5/min per
   e-mail+IP, 20/min per IP) and an inactive account is logged out on the next
   request, but a password alone is enough.
2. **No `Gate`/policies.** Enforcement is middleware plus explicit controller
   checks. Blade affordances (`$canAdjust`, `$isStaffEditor`, `$isModerator` in
   the users area) also read `AdminPermissions`, so the map is the only list —
   there is simply no `@can`/policy layer on top.
3. **The map is code, not data.** Editing it means deploying a config change;
   the console only renders it.

## Verification

* `tests/Feature/AdminRolePermissionsTest.php` (15 tests / 294 assertions):
  enum ↔ config agreement, every module pointing at a real area, middleware on
  the console routes, the admin API refusing/permitting each team, users
  read-vs-write split, console/API parity, the role endpoint (success, no-op,
  self-demotion, unknown role, non-super), token revocation, audit contents,
  the panel contents, role-filtered overview and sidebar, and the 30-day API
  token expiry.
* A jsdom run of the rendered page with a stubbed `$.ajax` exercised the
  selectors (self disabled, five options, current value), the apply flow (PATCH
  payload, toast, reload), the refusal path (error toast, re-enabled button),
  the panel toggle/Escape/deep link, and the drawer's role field.
* Full suite: **361 tests, 2,803 assertions**.

## Files

| Path | Role |
| --- | --- |
| `config/admin_permissions.php` | roles, areas (label, group, roles), module → area map |
| `app/Enums/AdminRole.php` | canonical values, labels, summaries |
| `app/Features/Admin/Support/AdminPermissions.php` | lookups + matrix for the panel |
| `app/Http/Middleware/EnsureAdminRole.php` | `admin.role:<area>` gate (JSON 403 for the API) |
| `routes/web.php`, `routes/api.php` | middleware on every admin route |
| `app/Features/Admin/Http/Controllers/Web/AdminAccountAdminController.php` | role endpoint, guards, audit, panel payloads |
| `resources/views/admin/admin-accounts/index.blade.php` | role selector + "Roles & permissions" panel |
| `public/js/admin/admin-accounts.js` | apply flow, panel toggle |
| `resources/views/admin/layout.blade.php` | area-aware sidebar |
| `app/Features/Admin/Http/Controllers/Web/AdminConsoleController.php` | module gate + filtered overview |
