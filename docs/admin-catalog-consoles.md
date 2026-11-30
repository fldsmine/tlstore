# Admin catalog consoles (apps, ads, plans, add-ons)

The generic `/admin/modules/{module}` CRUD could only edit a handful of columns
and required a full page reload for every action. The four catalog modules now
have dedicated screens modelled on the Flutter admin area:

| Web console | Route | Flutter reference |
| --- | --- | --- |
| App catalog | `/admin/catalog/apps` | `review/lib/screens/admin/admin_app_listings_screen.dart` |
| Ads listings | `/admin/catalog/ads` | `review/lib/screens/admin/admin_ads_screen.dart` |
| Subscription plans | `/admin/catalog/subscription-plans` | `review/lib/screens/admin/admin_subscription_plans_screen.dart` |
| Package add-ons | `/admin/catalog/package-addons` | `review/lib/screens/admin/admin_package_addons_screen.dart` |

`/admin/modules/{apps,ads,subscription-plans,package-addons}` (and their
`/create` URLs) redirect to the matching console so old bookmarks keep working.
`/admin/modules/{module}/{record}/edit` is intentionally **not** redirected: the
generic editor remains the escape hatch for file uploads (app icon, screenshots,
ad creative) and JSON-only columns (`features`, `withdrawal_days`, referral
tiers). Each console card's editor links to it as *Advanced fields & uploads*.

## Roles

`super_admin`, `admin` and `content_admin` may open the consoles — the same set
that could reach these modules before. `moderator` and `finance` get a 403, and
guests are sent to the admin login.

## Page behaviour

* Stat strip (counts, sums, unique buyers) at the top, recomputed on every call.
* Search box (debounced), filter chips per resource, sort picker, page size
  (12/24/48) and pagination — all over AJAX, no page reloads.
* Cards show the record's identity, status badge, four facts, and (for ads) the
  share-slot progress bar.
* Quick switches on each card: `featured` (apps, ads), `is_active` (plans,
  add-ons), `is_special` (plans). They post immediately and refresh the card,
  the stat strip and the audit log.
* The slide-over editor is generated from the same field definitions that drive
  server-side validation, grouped into sections (identity, pricing, limits,
  visibility). Create and edit share it; `Esc` or the backdrop closes it.
* Delete is only offered where the module allows it (ads → soft delete,
  add-ons → hard delete, blocked with a 409 once entitlements exist). Apps and
  plans are non-deletable, matching the module configuration.

## JSON contract

All endpoints live behind the admin session middleware.

| Method | URL | Purpose |
| --- | --- | --- |
| GET | `/admin/catalog/{resource}/data` | cards, stats, filters and pagination |
| POST | `/admin/catalog/{resource}` | create (validated field set) |
| PATCH | `/admin/catalog/{resource}/{record}` | update |
| POST | `/admin/catalog/{resource}/{record}/toggle` | `{attribute, value}` quick switch |
| DELETE | `/admin/catalog/{resource}/{record}` | delete (403 when not allowed) |

`{resource}` is one of `apps`, `ads`, `subscription-plans`, `package-addons`.

`GET …/data` accepts `q`, `sort`, `page`, `per_page` and one parameter per
resource filter (`store`/`status`/`featured`, `status`/`type`/`featured`,
`group`/`interval`/`active`, `plan`/`active`). Unknown values are dropped.
`focus={id}` additionally returns that record so deep links can open the editor.

Every write is audited through `AdminAuditLogger` as
`catalog.{resource}.{created|updated|toggled|deleted}`.

## Files

| Path | Role |
| --- | --- |
| `app/Features/Admin/Support/CatalogModules.php` | resource definitions: queries, filters, card shape, stats, editor fields, validation rules |
| `app/Features/Admin/Http/Controllers/Web/CatalogAdminController.php` | index + JSON endpoints, audited writes |
| `resources/views/admin/catalog/index.blade.php` | the shared shell, cards markup, editor drawer, styles |
| `public/js/admin/catalog.js` | jQuery layer: load/render, filters, toggles, editor, delete, toasts |
| `public/vendor/jquery/jquery-3.7.1.min.js` | vendored jQuery (no CDN dependency) |
| `tests/Feature/AdminCatalogConsoleTest.php` | roles, redirects, filters, pagination, CRUD, audit, delete rules |

The layout exposes `@stack('head')` and `@stack('scripts')`, which is how the
console ships its styles and scripts without touching the shared layout CSS.

## Adding or changing a field

Edit the resource definition in `CatalogModules`:

1. add a `field(...)` entry (group, type, rules, `help`, `default`);
2. include the column in the model's `$fillable` (already true for the current
   field sets);
3. if it should appear on the card, extend that resource's `card` closure.

The editor, validation and JSON payload all follow automatically. Columns that
need the generic editor (uploads, JSON blobs) should stay out of the field list
and be documented as advanced fields.
