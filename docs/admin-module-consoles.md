# Admin module consoles

The generic `/admin/modules/{module}` CRUD could only edit a handful of columns
and required a full page reload for every action. Eight modules now have
dedicated screens modelled on the Flutter admin area.

| Web console | Route | Flutter reference |
| --- | --- | --- |
| App catalog | `/admin/console/apps` | `admin_app_listings_screen.dart` |
| Ads listings | `/admin/console/ads` | `admin_ads_screen.dart` |
| Subscription plans | `/admin/console/subscription-plans` | `admin_subscription_plans_screen.dart` |
| Package add-ons | `/admin/console/package-addons` | `admin_package_addons_screen.dart` |
| Question templates | `/admin/console/review-templates` | `admin_review_templates_screen.dart` |
| Review questions | `/admin/console/review-questions` | `admin_review_templates_screen.dart` (question bank) |
| App versions | `/admin/console/app-versions` | `admin_app_versions_screen.dart` |
| Ranking levels | `/admin/console/rank-levels` | `admin_user_rankings_screen.dart` |

Withdrawals are no longer a generic module: they have a dedicated queue with
its own settlement flow, documented in [admin-withdrawals.md](admin-withdrawals.md).
Campaign orders are no longer a generic module either: they have a review
queue with an approval/refund flow, documented in
[admin-campaign-orders.md](admin-campaign-orders.md).
Payment options and withdrawal options left the module system too: they are
stand-alone catalogs with structured editors for their JSON columns, documented
in [admin-option-catalogs.md](admin-option-catalogs.md).
Social platforms and administrator accounts left as well. Social platforms got a
card grid where the reward is entered in major units and the currency comes from
a picker — [admin-social-platforms.md](admin-social-platforms.md). Administrator
accounts got their own page with password rules, token revocation and lockout
guards — [admin-accounts.md](admin-accounts.md).
Review campaigns were the last module whose editor asked for raw ids: the
questionnaire was a `Published question version ID` and the location a free-text
box. They now have a card grid with a full per-campaign report and a create/edit
page whose pickers load live apps, registered users, published questionnaire
versions, supported currencies and countries/regions —
[admin-review-campaigns.md](admin-review-campaigns.md).

`/admin/modules/{module}` and `/admin/modules/{module}/create` for these eight
slugs redirect to the matching console, so old bookmarks keep working.
`/admin/modules/{module}/{record}/edit` is intentionally **not** redirected: the
generic editor remains the escape hatch for file uploads (app icon, screenshots,
ad creative, APK path) and JSON-only columns. Each console card's editor links
to it as *Advanced fields & uploads*.

## Roles

The full role → area matrix (console, money queues, users, settings and the
admin API) lives in [admin-roles.md](admin-roles.md).

`super_admin` and `admin` may open every console. `content_admin` may open all of
them except ranking levels (which the role never had). `moderator` and `finance`
get a 403, and guests are sent to the admin login. The allowed set lives on the
definition (`roles`) and defaults to `ModuleConsoles::ROLES`.

## Page behaviour

* Stat strip (counts, sums, unique buyers, live releases) recomputed on every call.
* Search box (debounced), filter chips per resource, sort picker, page size
  (12/24/48) and pagination — all over AJAX, no page reloads.
* Cards show identity, status badge, four facts, optional share-slot progress
  bar, quick switches and link actions (versions builder, store listings).
* Quick switches post immediately and refresh the card, the stat strip and the
  audit log: `featured` (apps, ads), `is_active` (plans, add-ons, releases,
  levels), `is_special` (plans), `force_update` (releases),
  `is_attention_check` (questions).
* The slide-over editor is generated from the same field definitions that drive
  server-side validation, grouped into sections. Create and edit share it;
  `Esc` or the backdrop closes it. Field types: `text`, `textarea`, `select`,
  `number`, `decimal`, `toggle`, `datetime`, `url`, `color`, `list`
  (one value per line → JSON array) and `json` (raw JSON, validated).
* Delete rules mirror the modules: ads soft delete, add-ons hard delete
  (blocked once entitlements exist), releases hard delete, apps/plans/templates/
  levels read-only.

### Resource-specific rules

* **Review questions** are frozen once they belong to a published questionnaire
  version: edit, toggle and delete all answer `409` and point at building a new
  version. The same question stays editable while every version using it is a
  draft.
* **App versions** derive their status instead of storing it — `draft`
  (`published_at` empty), `scheduled` (future date), `live` (active and already
  published) and `inactive` (switched off). The filter chips and the card badge
  use the same rules. `(platform, build_number)` stays unique; a duplicate
  answers `422` with a readable message instead of a 500.
* **Question templates** link straight to the existing version builder
  (`/admin/review-templates/{id}/versions`), where versions are composed and
  published.
* **Ranking levels** are admin-only and never deletable (qualifications
  reference them).

## JSON contract

All endpoints live behind the admin session middleware.

| Method | URL | Purpose |
| --- | --- | --- |
| GET | `/admin/console/{resource}/data` | cards, stats, filters and pagination |
| POST | `/admin/console/{resource}` | create (validated field set) |
| PATCH | `/admin/console/{resource}/{record}` | update |
| POST | `/admin/console/{resource}/{record}/toggle` | `{attribute, value}` quick switch |
| DELETE | `/admin/console/{resource}/{record}` | delete (403/409 when not allowed) |

`{resource}` is one of the eight slugs above.

`GET …/data` accepts `q`, `sort`, `page`, `per_page` and one parameter per
resource filter (`store`/`status`/`featured`, `status`/`type`, `group`/`interval`/
`active`, `plan`/`active`, `step`/`type`/`attention`, `status`/`platform`,
`active`). Unknown values are dropped. `focus={id}` additionally returns that
record so deep links can open the editor.

Every write is audited through `AdminAuditLogger` as
`console.{resource}.{created|updated|toggled|deleted}`.

## Files

| Path | Role |
| --- | --- |
| `app/Features/Admin/Support/ModuleConsoles.php` | resource definitions: queries, filters, card shape, stats, editor fields, validation rules |
| `app/Features/Admin/Http/Controllers/Web/ModuleConsoleController.php` | index + JSON endpoints, audited writes, unique-key handling |
| `resources/views/admin/consoles/index.blade.php` | the shared shell, cards markup, editor drawer, styles |
| `public/js/admin/console.js` | jQuery layer: load/render, filters, toggles, editor, delete, toasts |
| `public/js/admin/dialogs.js` | shared confirmation dialog (`data-confirm`, `data-confirm-password`, `TLDialog.*`) — see [admin-dialogs.md](admin-dialogs.md) |
| `public/vendor/jquery/jquery-3.7.1.min.js` | vendored jQuery (no CDN dependency) |
| `tests/Feature/AdminModuleConsoleTest.php` | roles, redirects, filters, derived statuses, CRUD, frozen questions, audit, delete rules |
| `routes/web.php` | `/admin/console/*` routes + legacy `/admin/modules/*` redirects |

The layout exposes `@stack('head')` and `@stack('scripts')`, which is how the
console ships its styles and scripts without touching the shared layout CSS.

## Adding or changing a field

Edit the resource definition in `ModuleConsoles`:

1. add a `field(...)` entry (group, type, rules, `help`, `default`); use
   `unique:table,column,{ignore}` for unique columns so edits ignore themselves;
2. include the column in the model's `$fillable`;
3. if it should appear on the card, extend that resource's `card` closure.

The editor, validation and JSON payload all follow automatically. Columns that
need the generic editor (uploads, JSON blobs the console does not model) should
stay out of the field list and be documented as advanced fields.

## Ads: sponsor-written instructions

Ads listings carry a `use_info` column (added by
`2026_11_27_150001_add_use_info_to_ads_table.php`) and a matching
**Use instructions as the task guide** switch in the ads editor.

- **Off (default).** The app's ad share screen composes its own four steps:
  what the sponsor wants, open the link, act on the platform, send a screenshot.
- **On.** The app prints `ads.description` verbatim as the whole
  "How to do this" block, so a sponsor can write a guide with their own wording,
  steps and ordering. The generated steps are not shown at all.

The flag is part of the ad payload the app already receives
(`task.ad.use_info` on `POST /api/v1/ads/{ad}/claim`), so no extra request is
needed. If `use_info` is on but the description is empty, the app falls back to
the generated steps rather than showing an empty card.
