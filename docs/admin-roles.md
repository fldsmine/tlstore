# Admin roles & permissions

*Written after auditing every admin route, controller gate, sidebar entry and
admin API endpoint (Nov 2026). Verified by a throwaway feature probe that hit
each area as `content_admin`, `moderator` and `finance` and recorded the HTTP
status; the observed matrix is reproduced below.*

## Verdict in one paragraph

Roles **are functional on the browser console**: every screen and every write
endpoint checks the signed-in administrator's role and answers `403` when the
role is not listed. The model is **not centralised and not enforced on the admin
API**: there is no `AdminRole` enum, no policy, no `Gate`, and no
`role:` middleware — each controller declares its own array of allowed roles,
and the whole `/api/v1/admin/*` surface only checks *that an administrator is
signed in* (except gateway payments/balances and impersonation). So "role" is a
real, working permission boundary for the web console, and close to decorative
for the mobile/API admin surface. Treat the browser console as the source of
truth for who may do what until the API is brought into line.

## The five roles

Stored as a free-text string in `admins.role` (`string(32)`, default `admin`;
`database/migrations/2026_11_10_000004_create_admins_table.php:30`). The labels
live in `AdminAccountAdminController::ACCOUNT_ROLES`
(`app/Features/Admin/Http/Controllers/Web/AdminAccountAdminController.php:27`)
and are the only values the account editor and `admin:create` command accept.

| Role | Label | Typical job |
| --- | --- | --- |
| `super_admin` | Super administrator | Owner. Everything, including settings, API keys, administrator accounts and impersonation. |
| `admin` | Administrator | Day-to-day operations: marketplace content, money queues, users, support, messaging. Everything the console offers **except** system settings, API keys, administrator accounts and impersonation. |
| `content_admin` | Content administrator | Catalog and editorial only: apps, ads, packages, questionnaires, review campaigns, social platforms, countries/regions. No users, no money, no messaging. |
| `moderator` | Moderator | Queue work: app reviews, social-follow rewards, ad shares, app reports, user campaigns, support tickets, and user accounts (ban, message, revoke devices). |
| `finance` | Finance | Money: deposits, withdrawals, gateway payments, deposit/withdrawal methods, banks, wallet adjustments, plus read access to user accounts. |

Anything else stored in `role` fails every `match`/`in_array` and therefore has
**no** console access (fail-closed), but also cannot be created through the UI or
CLI.

## Capability matrix (browser console)

`✓` = page loads and its endpoints work · `—` = `403` for every request.

| Area | super_admin | admin | content_admin | moderator | finance |
| --- | :-: | :-: | :-: | :-: | :-: |
| Overview `/admin` | ✓ | ✓ | ✓ | ✓ | ✓ |
| Users list + account pages | ✓ | ✓ | — | ✓ | ✓ |
| Admin accounts `/admin/admins` | ✓ | — | — | — | — |
| System settings `/admin/settings` | ✓ | — | — | — | — |
| API keys / environment settings | ✓ | — | — | — | — |
| Email & notification templates | ✓ | ✓ | — | — | — |
| Telegram messaging | ✓ | ✓ | — | — | — |
| Support tickets | ✓ | ✓ | — | ✓ | — |
| Gateway payments (queue, decisions) | ✓ | ✓ | — | — | ✓ |
| Gateway balances (live) | ✓ | — | — | — | — |
| Withdrawals (queue, settle) | ✓ | ✓ | — | — | ✓ |
| Campaign requests (user orders) | ✓ | ✓ | — | ✓ | — |
| Deposit methods catalog | ✓ | ✓ | — | — | ✓ |
| Withdrawal methods catalog | ✓ | ✓ | — | — | ✓ |
| Social platforms | ✓ | ✓ | ✓ | — | — |
| Review campaigns | ✓ | ✓ | ✓ | — | — |
| Console: apps, ads, plans, add-ons, review templates/questions, app versions | ✓ | ✓ | ✓ | — | — |
| Console: ranking levels | ✓ | ✓ | — | — | — |
| Moderation: app reviews, ad shares, social-follow rewards, app reports | ✓ | ✓ | — | ✓ | — |
| Module: deposit moderation | ✓ | ✓ | — | — | ✓ |
| Module: banks | ✓ | ✓ | — | — | ✓ |
| Modules: countries, regions, region coverage | ✓ | ✓ | ✓ | — | — |
| Modules: announcements, FAQs, testimonials, privacy & terms | ✓ | ✓ | ✓ | — | — |
| Module: subscription groups | ✓ | ✓ | ✓ | — | — |
| Modules: referrals, audit log, VAS orders, exchange rates | ✓ | ✓ | — | — | — |

Sources: `AdminConsoleController::authorizeModule()`
(`app/Features/Admin/Http/Controllers/Web/AdminConsoleController.php:408`),
`ModuleConsoles::ROLES` and the `rank-levels` override
(`app/Features/Admin/Support/ModuleConsoles.php:46` and `:795`), and each
controller's own `ROLES` constant (see the table of files at the end).

## Per-role detail

### `super_admin` — everything

Can: every page above, plus administrator accounts (create, edit, change role,
reset passwords, deactivate, delete, with lockout guards), system settings, API
keys, gateway balances, and user impersonation.

Cannot: nothing is refused on role grounds. (It can still be blocked by domain
rules — e.g. deleting the last active super administrator is refused with `422`,
and self-demotion/self-deletion is refused.)

### `admin` — operations, not configuration

Can: users and their actions, review campaigns, social platforms, all module
consoles, every moderation queue, withdrawals, campaign requests, gateway
payments, deposit/withdrawal methods, support tickets, email templates, Telegram.

Cannot: system settings (`403`), API keys, administrator accounts, gateway
balances (super-only, even though it may settle individual payments), and
impersonation. It also has no Administrator-accounts screen, so it cannot create
or promote other administrators.

### `content_admin` — catalog and editorial

Can: apps, ads, subscription groups/plans, add-ons, review templates and the
question bank, app versions, announcements, FAQs, testimonials, privacy & terms,
countries, regions, region coverage, social platforms, review campaigns.

Cannot: users (list or detail — `403`), every money queue (withdrawals, deposits,
gateway, campaign requests), support tickets, notification templates, Telegram,
settings, administrator accounts, ranking levels, moderation queues, referrals,
audit log, VAS orders, exchange rates.

### `moderator` — queues and user sanctions

Can: app reviews, ad shares, social-follow rewards, app reports, user campaign
requests, support tickets, and the user area — ban/unban, message, revoke a
device.

Cannot: money (withdrawals, deposits, gateway, methods, banks), marketplace
content, review campaigns, social platforms, settings, administrator accounts,
notification templates, Telegram.
User-area limits inside a page it *can* open: changing status, verifying email,
revoking sessions, resetting passwords, deleting/restoring, editing the profile
and wallet adjustments are all refused with `403` on the server, and the buttons
are hidden in the view.

### `finance` — money, read-only on people

Can: withdrawals (settle/reject), deposit moderation, gateway payments,
deposit/withdrawal methods, banks, wallet adjustments, and read access to user
accounts (overview, wallet ledger, tasks, withdrawals, referrals, notifications,
activity).

Cannot: gateway balances (super-only), campaign requests, marketplace content,
review campaigns, social platforms, support tickets, moderation queues,
notification templates, Telegram, settings, administrator accounts. It cannot
ban users, change their status, verify emails, revoke sessions, reset passwords,
edit profiles, delete/restore, or message them.

## User-account actions in detail

`UserAdminController` gates each action separately
(`app/Features/Admin/Http/Controllers/Web/UserAdminController.php:296-460`):

| Action | super_admin | admin | content_admin | moderator | finance |
| --- | :-: | :-: | :-: | :-: | :-: |
| View list & account pages | ✓ | ✓ | — | ✓ | ✓ |
| Wallet adjustment (credit/debit) | ✓ | ✓ | — | — | ✓ |
| Ban / unban | ✓ | ✓ | — | ✓ | — |
| Revoke a device | ✓ | ✓ | — | ✓ | — |
| Send in-app message | ✓ | ✓ | — | ✓ | — |
| Change account status | ✓ | ✓ | — | — | — |
| Verify email | ✓ | ✓ | — | — | — |
| Revoke all sessions | ✓ | ✓ | — | — | — |
| Reset password | ✓ | ✓ | — | — | — |
| Delete / restore account | ✓ | ✓ | — | — | — |
| Edit profile fields | ✓ | ✓ | — | — | — |
| Impersonate (issue a mobile session) | ✓ | — | — | — | — |

## Where the role is checked (and where it is not)

| Surface | Mechanism | Enforced? |
| --- | --- | --- |
| `/admin/*` pages | per-controller `authorize…()` → `abort_unless(in_array($role, …), 403)` | Yes |
| Sidebar links | `resources/views/admin/layout.blade.php:32-40` maps role → visible keys | Presentation only |
| Overview `/admin` | **none** | No — every active administrator sees the counts, the 12 latest audit rows and links to areas they cannot open |
| `/api/v1/admin/*` | `auth:sanctum` + `admin.account` (`bootstrap/app.php:19`) = active administrator, **no role** | **No** — except gateway payments/balances and impersonation |
| Admin tokens | `$admin->createToken('admin-api')` (`AuthController`, `app/Features/Identity/Http/Controllers/Api/V1/AdminAuthController.php:28`) → wildcard ability, no expiry | n/a |
| Account status | `EnsureAdminWebAccount` / `EnsureAdminAccount` (inactive ⇒ logged out / `403`) | Yes |

## Gaps and risks found

1. **The admin API ignores roles (high).** `routes/api.php:189` groups ~70
   endpoints behind `auth:sanctum` + `admin.account` only. A `moderator` or
   `finance` token can read `/api/v1/admin/settings` (`200` — system settings are
   `super_admin`-only on the web), reach the ads-create handler (`422` from
   validation, never `403`), create announcements, publish questionnaire
   versions, settle withdrawals, moderate deposits, edit users and so on. Only
   `AdminGatewayPaymentController` (`ROLES`, `super_admin` for balances) and
   `UserManagementController::impersonate()` check a role. The Flutter admin app
   therefore relies on the client to hide actions; the server does not stop them.
2. **Overview is role-blind (low).** `AdminConsoleController::dashboard()`
   (`:157`) shows every role the same counters, the last 12 audit rows (with
   administrator names and actions) and links that `403` when followed.
3. **No single source of truth (medium).** The same policy is written five times:
   the sidebar map (`layout.blade.php:32`), `authorizeModule()`
   (`AdminConsoleController:421`), `ModuleConsoles::ROLES`, each controller's
   `ROLES`/`VIEW_ROLES` constant, and the Blade `$adminRole` checks in
   `resources/views/admin/users/*`. They agree today — the probe found no drift —
   but nothing tests them against each other, so a new screen can quietly miss a
   gate.
4. **No second factor for administrators (medium).** Users have 2FA; the admin
   guard has none. Login is throttled (5/min per e-mail+IP, 20/min per IP) and
   deactivation ends the web session on the next request, but a stolen password
   alone is enough for full console access.
5. **Role changes do not revoke API tokens (medium).** Tokens are revoked on
   password change, deactivation and deletion only
   (`AdminAccountAdminController`), and they never expire. Demoting a
   `super_admin` to `content_admin` immediately changes the console, but their
   existing token keeps the (role-blind) API access it had.
6. **No in-product permission view (low).** Until this document, the only map of
   "who may do what" was the sidebar each role sees; nothing told an
   administrator that, say, `finance` cannot open the campaign queue.

## Recommendations

1. Introduce one authority — an `AdminRole` enum plus a `role` middleware
   (`role:super_admin,finance`) or a `Gate`/policy map — and derive all five
   current copies from it. Keep the existing per-area arrays as the *data*, in
   one config file (`config/admin_permissions.php`), not scattered constants.
2. Apply the same map to `/api/v1/admin/*`. Least effort with the biggest win:
   a single `role:` middleware per route group, using the same lists as the web
   console (`moderation.*` ⇒ moderator/admin/super, `withdrawals` ⇒
   finance/admin/super, `settings` ⇒ super, etc.).
3. Revoke an administrator's API tokens when their role changes, and give admin
   tokens an expiry.
4. Filter the overview by role (counters and quick links), or show a neutral
   summary to roles that cannot open the linked queues.
5. Add an `admin:roles` or a read-only "Roles & permissions" tab generated from
   the permission map, so the matrix above is always the code, not prose.

## Verification

The matrix was checked twice: by reading every gate, and by a throwaway feature
test that signed in as each role and requested sixteen console URLs plus the
admin API, recording `200`/`403` (`404` where a record id was missing). Observed
values matched the matrix above; representative results:

| Request | content_admin | moderator | finance |
| --- | :-: | :-: | :-: |
| `GET /admin` | 200 | 200 | 200 |
| `GET /admin/users` | 403 | 200 | 200 |
| `GET /admin/review-campaigns` | 200 | 403 | 403 |
| `GET /admin/withdrawals` | 403 | 403 | 200 |
| `GET /admin/gateway-payments` | 403 | 403 | 200 |
| `GET /admin/gateway-balances` | 403 | 403 | 403 |
| `GET /admin/settings` | 403 | 403 | 403 |
| `GET /admin/support-tickets` | 403 | 200 | 403 |
| `GET /api/v1/admin/settings` | 200 | 200 | 200 |
| `GET /api/v1/admin/gateway-balances` | 403 | 403 | 403 |

Existing feature tests assert the per-area role matrix (guest redirects,
`403` for excluded roles): `AdminAccountsTest`, `AdminModuleConsoleTest`,
`AdminCampaignOrdersAreaTest`, `AdminWithdrawalsAreaTest`,
`AdminOptionCatalogTest`, `AdminSocialPlatformsTest`,
`AdminReviewCampaignsTest`, `SystemSettingsAdminTest`,
`EnvironmentSettingsAdminTest`, `TelegramAdminTest`, `AdminUsersAreaTest`,
`GatewayPaymentAdminTest`, `AdminImpersonationTest`.

## Files that hold the rules

| Path | Rule |
| --- | --- |
| `app/Features/Admin/Http/Controllers/Web/AdminConsoleController.php:408-428` | generic module access per role |
| `app/Features/Admin/Support/ModuleConsoles.php:46, 795` | console access (default + `rank-levels` override) |
| `.../Web/AdminAccountAdminController.php:25, 27` | administrator accounts: `super_admin`, role labels, guards |
| `.../Web/UserAdminController.php:42, 296-460` | user area + per-action roles |
| `.../Web/GatewayPaymentAdminController.php:30, 196-204` | gateway payments (`super_admin`/`admin`/`finance`), balances (`super_admin`) |
| `.../Web/WithdrawalAdminController.php:32` | withdrawals (`super_admin`/`admin`/`finance`) |
| `.../Web/PaymentOptionAdminController.php:27`, `.../WithdrawalOptionAdminController.php:28` | money-method catalogs |
| `.../Web/CampaignOrderAdminController.php:33` | user campaign requests (`super_admin`/`admin`/`moderator`) |
| `.../Web/ReviewCampaignAdminController.php:41`, `.../SocialPlatformAdminController.php:29` | campaigns and social platforms (`super_admin`/`admin`/`content_admin`) |
| `.../Web/NotificationTemplateAdminController.php:124`, `.../TelegramAdminController.php:30` | messaging (`super_admin`/`admin`) |
| `.../Web/AdminSupportTicketController.php:118` | support (`super_admin`/`admin`/`moderator`) |
| `.../Web/SystemSettingsController.php:107`, `.../EnvironmentSettingsController.php:54` | settings and API keys (`super_admin`) |
| `resources/views/admin/layout.blade.php:32-40` | sidebar visibility per role |
| `routes/api.php:189` | the role-blind admin API group |
