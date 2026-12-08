# Admin module consoles

The generic `/admin/modules/{module}` CRUD could only edit a handful of columns
and required a full page reload for every action. Ten modules now have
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
| Sponsored tasks | `/admin/console/sponsored-tasks` | none yet — see [sponsored-tasks.md](sponsored-tasks.md) |
| Sponsored submissions | `/admin/console/sponsored-submissions` | none yet — see [sponsored-tasks.md](sponsored-tasks.md) |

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
generic editor remains the escape hatch for the app icon and store screenshots,
the ad creative and JSON-only columns. App release APKs no longer need it — the
release drawer uploads them itself. Each console card's editor links to it as
*Advanced fields & uploads*.

Note that the generic editor is only a raw-JSON editor where JSON is genuinely
free-form (`system-settings.value`). Privacy & terms left that behind: its
`sections` column is a `sections` field type with a repeatable card editor, so
`/admin/modules/legal-documents/{id}/edit` shows heading / body / bullets per
section with add, remove and reorder controls — see
[storefront-pages.md](storefront-pages.md#publishing-the-copy).

## Module list rendering

`/admin/modules/{module}` still serves the tables the consoles did not replace —
referrals, social follow rewards, VAS orders, the audit log, banks, countries,
regions, app reports, support tickets, system settings and so on. Every cell is
rendered by `resources/views/admin/modules/partials/cell.blade.php`, so a column
reads the same whatever module it comes from:

* `status` → the coloured badge (`Active`, `Pending review`, …); booleans →
  `Yes` / `No`.
* Dates and datetimes → readable text, `22 Nov 2026, 06:20` (`22 Nov 2026` for a
  `date` field), inside a `<time>` element whose `datetime` attribute keeps the
  exact ISO value and whose `title` shows the seconds, timezone and a relative
  hint. Eloquent's Carbon casts and columns that still hold an ISO-8601 string
  are both formatted — previously these fell through the "is object" branch and
  printed as `2026-11-22T06:20:26.000000Z`.
* JSON arrays/objects stay a truncated preview; anything else is printed as text
  and an empty cell as `—`.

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
  (one value per line → JSON array), `json` (raw JSON, validated), plus the
  six structured controls: `choice` (pill buttons), `repeater` (repeatable
  option rows posted as an array), `attention` (a control that is redrawn from
  the other fields, used by the question bank), `days` (weekday checks posted as
  an array of day names), `rates` (one percentage input per generation level)
  and `file` (an upload that writes a stored path into its `column`, with a
  "remove attached file" flag — used by the app release APK; see `extension`
  below). A field can also
  carry `showWhen` to appear only for some values of another field (the APK
  picker is Android-only); the console then posts `multipart/form-data` with
  `_method=PATCH` on an update instead of JSON.
* Delete rules mirror the modules: ads soft delete, add-ons hard delete
  (blocked once entitlements exist), releases hard delete, apps/plans/templates/
  levels read-only.

### Resource-specific rules

* **Review questions** use the same editor model as the Flutter admin screen
  (`_QuestionEditor` in `admin_review_templates_screen.dart`), not the generic
  form: the answer type is a row of pills, the option rows only exist for single
  and multiple choice, and the *Required answer* control is redrawn to match the
  type — a picker of the options, a comma-separated list of options, a 1–5
  number, yes/no, or a phrase the answer must contain. A *Preview* section shows
  the question the way reviewers will meet it (prompt, hint, answer control) and
  updates as you type.
  `question_key` is create-only (the field disappears when editing) and is
  pre-filled with a fresh random key (`q-` + 8 characters that avoid `i/l/1`
  and `o/0`) every time the **New question** button opens the dialog — the field
  is declared with `'generate' => 'question-key'`, which `consoles.js` resolves
  through its `generators` map, and the value stays editable because it is what
  the app receives. The 1–5
  `settings` scale of a rating question is derived instead of typed (other
  settings keys, such as `risk_option_indexes`, are preserved), and the
  attention answer is stored in the shape of its type: a label, a list of labels,
  an integer rating, a boolean, or `{"mode":"contains","phrase":"...","case_sensitive":false}`
  for long text. Answers that cannot match the question (an option that is not in
  the list, a rating outside 1–5, an empty answer while the switch is on) come
  back as `422` field errors, and switching the type to a non-choice value clears
  the stale options.
* **Freezing**: a question is frozen once it belongs to a published
  questionnaire version — edit, toggle and delete all answer `409` and point at
  building a new version. The same question stays editable while every version
  using it is a draft.
* **Subscription plans** expose the same options as the Flutter plan editor
  (`admin_subscription_plans_screen.dart`), including the two JSON columns the
  generic form could not express:
  * *Withdrawal days* is a row of weekday checks. Picks are stored in canonical
    casing, de-duplicated, and an empty selection stores `null`, which
    `WithdrawalSchedule` reads as "any day". Choosing **Any day** collapses the
    schedule to `["daily"]` (the token that always allows a withdrawal) and
    clears the weekday picks; picking a weekday clears *Any day*. Tokens set
    through the API that are not weekdays ("monthly 28th") are shown as their own
    chip and round-trip untouched.
  * *Referral rates by generation* are two percentage grids (subscription and
    app review) with Level 1/2/3 inputs, stored in
    `subscription_referral_tiers` / `task_referral_tiers` as
    `{"1": …, "2": …, "3": …}`. A blank level keeps its stored (or default
    10/4/1 and 10/5/2) percentage, and level 1 is mirrored into the legacy
    `subscription_referral_percent` / `task_referral_percent` columns. Percentages
    outside 0–100 fail with a `422` on the level that is wrong.
  * A brand-new plan always gets both schedules, like the API does; an edit only
    rewrites the schedules the form posted.
  * `features` is edited as a JSON object.
  * **Availability** (`status`) is a choice of three, so it gets its own control
    rather than a quick switch: every card shows an `Availability · <state>` pill
    (`Restocked`, `Limited` or `Sold out`) that opens a dialog with the three
    options, their explanations and the current one preselected. Saving posts
    `{action: "status", value: "<state>"}` to
    `POST /admin/console/subscription-plans/{id}/action`, which validates the
    value against the definition, audits it as
    `console.subscription-plans.status` and returns the refreshed card.
    *Restocked* is the everyday state and shows nothing extra in the app;
    *Limited* keeps the package on sale and adds a warning sign at the top-right
    of its card; *Sold out* is the only state that blocks a purchase — the card
    stays in the catalog with a danger icon and a `SOLD OUT` tag, and
    `POST /api/v1/subscriptions` and `/subscriptions/checkout` answer `422` with
    `code: subscription_plan_sold_out` before any wallet debit or payment intent.
    The badge reads `Sold out` (red), `Limited` (gold) or `Active` (green), the
    *Status* filter chips and the *On sale* / *Limited* / *Sold out* counters
    follow the same column, and the same three values are editable as a
    select under *Visibility* in the drawer. Existing members keep their
    subscription, and a payment intent created before the plan sold out still
    activates (the webhook does not re-check the state).
* **App versions** derive their status instead of storing it — `draft`
  (`published_at` empty), `scheduled` (future date), `live` (active and already
  published) and `inactive` (switched off). The filter chips and the card badge
  use the same rules. `(platform, build_number)` stays unique; a duplicate
  answers `422` with a readable message instead of a 500. New/Edit release also
  **attaches the signed APK** (Android only): the attached build is listed with
  its size and an *Open* link, can be replaced or removed, and the card links to
  the file. Uploads land in `app-releases/` on the public disk — the same folder
  the admin API uses — and `GET /download/android` serves them as
  `tlstore.apk` (iOS forwards to the App Store). Details in
  [app-downloads.md](app-downloads.md).
* **APK storage** is a `file` field: it writes `direct_download_path`, never a
  column of its own, and the previous file is deleted only after the row saves.
  A `file` field that declares `extension` (`'extension' => 'apk'`) is stored as
  `app-releases/<random>.apk` through `App\Application\Support\Uploads`;
  without it the file is named by `store()`, which derives the extension from
  the MIME type PHP sniffs in the bytes and turns an APK into a `*.zip`. The
  companion rules are `extensions:apk` + a ZIP-container `mimetypes:` list, not
  `mimes:apk` — the latter compares the *sniffed* extension, so it rejects the
  builds it should accept on hosts that call an APK a plain ZIP.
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
   `unique:table,column,{ignore}` for unique columns so edits ignore themselves.
   A create-only identity can add `'generate' => '<name>'` and a matching entry
   in the `generators` map of `public/js/admin/consoles.js` to be pre-filled on
   every New click (`question_key` does exactly that);
2. include the column in the model's `$fillable`;
3. if it should appear on the card, extend that resource's `card` closure.

The editor, validation and JSON payload all follow automatically. Columns that
need the generic editor (uploads, JSON blobs the console does not model) should
stay out of the field list and be documented as advanced fields.

## Definition hooks beyond fields

A definition is an array, and a few keys change how the shared controller and
`consoles.js` treat a resource:

| Key | Meaning |
| --- | --- |
| `creatable` / `editable` / `deletable` | `false` hides the button and makes the matching endpoint answer `403` (sponsored submissions are read-only) |
| `search_scope` | `fn (Builder $query, string $term)` replaces the default column `like` loop when the search reaches a relation (a member's name is not a column on the submissions table) |
| `delete_blocker` | `fn (Model $model): ?string` — a non-empty string refuses deletion with `409` and that message |
| `delete_blocked` (+ `delete_blocked_reason`) | per-card flag that renders the Delete button disabled with the reason on hover |
| `actions[...]['handler']` | `fn (Model $model, string $value, ?string $reason, ?Admin $admin): string` runs instead of the column write when a choice is more than one column (a sponsored-task verdict pays a wallet and notifies the member) |
| `proof` | `{url, label, meta}` renders the `TLProof` preview button for an uploaded image |

`status` on a card drives the status/decision dialog; `admin-dialogs.md`
describes the `dialog` and `prompt` keys it understands.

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
