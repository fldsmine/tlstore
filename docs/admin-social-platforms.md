# Admin social platforms

`/admin/modules/social-handles` was a generic CRUD table where the two columns
that matter most were raw numbers: the reward was edited in **minor units** and
the currency was free text, so `50` could silently mean fifty naira or fifty
dollars. The module is gone; social platforms now have their own page with a
card grid, real filters and a jQuery/AJAX editor that takes the reward in major
units and picks the currency from a dialog.

| Page | Route | Legacy URL |
| --- | --- | --- |
| Social platforms | `/admin/social-platforms` | `/admin/modules/social-handles` → 302 |

`/admin/modules/social-handles/create` forwards to the page (the drawer handles
creation) and `/admin/modules/social-handles/{record}/edit` forwards with
`?edit={id}`, which opens that platform straight in the drawer.

Custom JavaScript lives in `public/js/admin/social-platforms.js`; the shared
`opt-` stylesheet comes from `resources/views/admin/partials/card-catalog-styles.blade.php`,
the same partial the deposit/withdrawal catalogs use.

## JSON endpoints

```
GET    /admin/social-platforms/data            rows, meta, stats, status_counts, filters, currencies
GET    /admin/social-platforms/{id}            one record (reward in major units) for the editor
POST   /admin/social-platforms                 create            (throttle 30/min)
PATCH  /admin/social-platforms/{id}            update
POST   /admin/social-platforms/{id}/toggle     availability switch
DELETE /admin/social-platforms/{id}            delete, or 409 when rewards were claimed
```

`…/data` accepts `q`, `status` (`all`/`active`/`paused`), `currency` and `sort`
(`order`, `name`, `reward`, `reward_low`, `followers`, `newest`). Unknown values
fall back to the defaults instead of erroring. Search spans name, platform key,
channel URL and currency.

A row carries `id, name, key, channel_url, icon, reward_minor, reward, currency,
currency_label, active, status_label, status_tone, sort_order, followers,
can_delete, updated_at`; the editor record adds `reward_amount` in major units.
Stats are Platforms (with a paused count), Live rewards (per-follow rewards, up
to three currencies), Follows claimed and Rewards paid.

## Reward, currency and minor units

The form asks for `reward_amount` in major units and a three-letter ISO
`currency`. The server uppercases the code and converts the amount with
`CurrencyMinorUnits::toMinor()`, so `1.25` in `NGN` is stored as `125` while
`15.4` in `JPY` — a currency without minor units — is stored as `15`. Reading
back uses `fromMinor()`, so the editor always shows `0.50` rather than `50`.

The currency `<select>` is populated by
`App\Features\Admin\Support\CurrencyCatalog::options()`, which assembles the
list from the currencies countries default to, the currencies already stored on
social handles, a short fallback, and the labelled codes in
`config/trustlens.currency_minor_units`. Each option carries
`data-symbol`/`data-precision` so the drawer can preview the formatted reward
without another round trip. There is no `currencies` table to join against, and
a missing table (fresh install) must not break the page, so database reads are
wrapped in `try/catch`.

## Platform key

`handle_key` identifies the platform to the mobile app; the API keeps serving
`/api/v1/me/social-handles`. It is required, `alpha_dash`, at most 64 characters
and unique. The controller lowercases it (`TikTok` → `tiktok`) and stores the
trimmed value, and edits ignore the record's own key.

## Deleting

`user_social_follows.social_handle_id` is `restrictOnDelete`, and those rows
are the record of rewards already paid. The page therefore refuses to delete a
platform that has follows: `DELETE` answers **409** with a message asking the
administrator to pause it instead. `can_delete` in each row is `false` in that
case, so the button does not appear. Deletes that are allowed are audited
before the row disappears.

## Roles and auditing

`super_admin`, `admin` and `content_admin` may open the page and use every
endpoint; `moderator` and `finance` get a 403 and guests are redirected to the
admin login. All writes are audited as
`social_handle.created|updated|toggled|deleted` with `entity_type`
`social_handle`, the acting administrator as `actor_admin_id`, and before/after
values (rewards recorded in minor units).

The module also left the sidebar and the module picker
(`config('admin.modules.social-handles')` is gone); the navigation entry lives
under *Configuration → Social platforms* and points at the new page, and
`content_admin` keeps access through `admin.social-platforms.index`.

## Files

| Path | Role |
| --- | --- |
| `app/Features/Admin/Http/Controllers/Web/SocialPlatformAdminController.php` | index + JSON endpoints, validation, minor-unit conversion, stats, audit |
| `app/Features/Admin/Support/CurrencyCatalog.php` | the currency picker options shared by admin forms |
| `resources/views/admin/social-platforms/index.blade.php` | hero, stats, toolbar, card grid, drawer, confirm modal, toast |
| `public/js/admin/social-platforms.js` | jQuery layer: load/render, filters, drawer, toggle, delete, toasts |
| `tests/Feature/AdminSocialPlatformsTest.php` | roles, legacy redirects, filters/sort, currency precision, validation, unique key, toggle, delete rules, audit |

The follow-reward queue itself (who claimed what) stays on
*Moderation → Social follow rewards* (`/admin/modules/social-follow-activity`),
which the page header links to.
