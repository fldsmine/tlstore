# Admin review campaigns

`/admin/modules/review-campaigns` was a generic CRUD table whose most important
fields were raw ids and raw minor units: `Published question version ID`,
`Owner ID`, `App ID`, `Budget (minor units)`, `Currency` (free text),
`Location` (free text). An administrator had to know the id of the questionnaire
they wanted, and a single typo in `location` broke the campaign silently.

The module is gone. Review campaigns now have a card grid with a full report per
campaign, and create/edit are real pages whose pickers load what the platform
actually knows about.

| Page | Route | Legacy URL |
| --- | --- | --- |
| Campaign grid | `/admin/review-campaigns` | `/admin/modules/review-campaigns` → 302 |
| New campaign | `/admin/review-campaigns/create` | `/admin/modules/review-campaigns/create` → 302 |
| Edit campaign | `/admin/review-campaigns/{id}/edit` | `/admin/modules/review-campaigns/{id}/edit` → 302 |

`super_admin`, `admin` and `content_admin` may open the workspace and use every
endpoint; `moderator` and `finance` get a 403 and guests are redirected to the
admin login. The sidebar link sits under *Marketplace → Review campaigns*.

Custom JavaScript: `public/js/admin/review-campaigns.js` (grid + dialogs) and
`public/js/admin/review-campaign-form.js` (create/edit).

## Endpoints

```
GET    /admin/review-campaigns/data                     rows, meta, stats, status_counts, filters, currencies, apps
GET    /admin/review-campaigns/{id}/report              the campaign report, as an HTML fragment (dialog)
GET    /admin/review-campaigns/{id}/reviews/{review}    one review's report, as an HTML fragment (dialog)
POST   /admin/review-campaigns                          create               (throttle 30/min)
PATCH  /admin/review-campaigns/{id}                     update               (throttle 30/min)
POST   /admin/review-campaigns/{id}/toggle              pause / resume       (throttle 30/min)
GET    /admin/review-campaigns/lookups/apps?q=          live app listings    (throttle 120/min)
GET    /admin/review-campaigns/lookups/owners?q=        registered users     (throttle 120/min)
```

`…/data` accepts `q` (campaign key, location, currency, app name/developer, owner
name/username), `status`, `currency`, `app_id`, `sort` (`newest`, `oldest`,
`app`, `budget`, `reward`, `slots`), `page` and `per_page` (12/24/48). Unknown
values fall back to the defaults.

A row carries the app (name, store, developer, icon), the owner, the attached
questionnaire (`Simple Review · v1`), the status and its tone, the budget and
reward in major units plus minor units, `maximum_review`, `completed_reviews`,
`reserved_reviews`, `slots_left`, `progress_pct`/`progress_label`, `spent`,
the location label (`Nigeria (NG)`, `West Africa · region`, `Global`), the
schedule label, `reviews_count` and `can_toggle`/`can_edit`.

## The campaign report dialog

Pressing **Report** on a card fetches
`GET /admin/review-campaigns/{id}/report` over jQuery and injects the returned
fragment into a dialog — no page reload, and the browser back button still takes
an administrator out of the grid, not into a half-loaded dialog.

The report shows:

* the listing, status, campaign key, location and currency, with the start/end
  schedule;
* money: budget, reward per review, paid out (completed × reward), remaining,
  and the reserved amount in open slots;
* slots: claimed/limit, in progress, approved, rejected, awaiting a decision —
  as bars with counts — plus the approval rate, average completion time, the
  attached questionnaire and the owner;
* every review submitted for that campaign (latest 50): reviewer, status,
  decision reason code, submission time, duration, reward and risk-signal count.

Clicking a review row loads `…/reviews/{review}` into a second dialog: the
reviewer's identity, submission facts, the moderation decision (outcome, reason
code, notes, deciding administrator), any risk signals, and the full answer set
grouped by questionnaire step. Each answer shows the question's type, whether it
hit a **flagged option** (`risk_option_indexes`), and whether it passed its
**attention check** — the same comparison the auto-approval command uses, so the
report and the automation agree.

A review that belongs to a different campaign is a 404, so the dialog URLs
cannot be used to read other campaigns' answers.

## The create/edit page

Not a dialog: `/admin/review-campaigns/create` and `…/{id}/edit` are full pages,
so an editor can be bookmarked, refreshed and opened in a new tab.

| Field | Source |
| --- | --- |
| App listing | Live (`status = active`) apps, searched over AJAX on demand (`lookups/apps`); the first 20 are rendered with the page, and only live listings can be picked |
| Owner | Registered users, searched over AJAX — **only when Search is pressed**, never while typing (`lookups/owners`); optional |
| Published question version | Every `status = published` version, labelled `Template · vN (X questions) · published`; optional, and the claim flow falls back to the newest published version |
| Currency | `CurrencyCatalog` — the same system-supported list the other catalogs use, each option carrying its symbol and precision |
| Location | The supported countries and regions plus *Global*; the server normalises a country code (`ng` → `NG`) and rejects anything else |
| Budget / reward | Typed in **major units** and converted with `CurrencyMinorUnits::toMinor()`; the page previews *needed for all slots*, *left after all slots* and *how many slots the budget buys* |
| Maximum reviews | Integer; must be at least the slots already claimed |
| Starts / ends | `datetime-local`; the end must be after the start |
| Status | Draft, active, paused, ended, archived — plus the record's own status when an action has parked it elsewhere |

Saving goes through jQuery/AJAX (`POST`/`PATCH`) and redirects back to the grid.
Validation failures are listed in the page, field by field. Until slots are
claimed the currency and reward stay editable; after the first claim they are
locked (the claim and moderation flows already reference them) and the inputs are
disabled with an explanation.

Both the create and the update keep the app listing's denormalised campaign
fields (`paid_amount`, `review_reward`, `maximum_review`, `location`,
`currency`) in step, exactly as the API's create/update do, and forget the
`api:spotlight:v2` cache so the storefront picks up the change.

## Availability

The switch on a card toggles between *active* and *paused*. Resuming a draft or
paused campaign refuses with a readable message when the end date has passed,
when every slot has been claimed, when the budget cannot cover another review, or
when no published questionnaire exists at all. Statuses written by the domain
(`pending`, `under_review`, `exhausted`, `rejected`) cannot be toggled — they are
shown but the switch is hidden.

## Auditing

Every write is audited as `app_review_campaign.created|updated|toggled` with
`entity_type` `app_review_campaign`, the acting administrator as
`actor_admin_id`, and before/after values (money in minor units, status strings).

## Files

| Path | Role |
| --- | --- |
| `app/Features/Admin/Http/Controllers/Web/ReviewCampaignAdminController.php` | grid/data, report + review fragments, create/edit, store/update, toggle, lookups, validation |
| `resources/views/admin/review-campaigns/index.blade.php` | hero, stats, filters, card grid, report + review dialogs, toast |
| `resources/views/admin/review-campaigns/form.blade.php` | the create/edit page: pickers, money maths, summary, checks |
| `resources/views/admin/review-campaigns/partials/report.blade.php` | campaign report fragment |
| `resources/views/admin/review-campaigns/partials/review.blade.php` | single review report fragment |
| `public/js/admin/review-campaigns.js` | grid, filters, toggle, report/review dialogs |
| `public/js/admin/review-campaign-form.js` | pickers, money preview, client checks, AJAX save |
| `tests/Feature/AdminReviewCampaignsTest.php` | legacy forwarding, roles, rows/filters/sort/pagination, report + review fragments, toggle guards, page pickers, create/update money handling and validation, lookups |

Moderation of the reviews themselves happens in the dedicated queue at
`/admin/reviews` ([admin-moderation-queues.md](admin-moderation-queues.md)),
which the page header and the review dialog link to.
