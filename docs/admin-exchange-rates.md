# Exchange-rate console

`/admin/exchange-rates` replaced the generic `/admin/modules/exchange-rates`
grid. It shows the rate the store is actually using for every pair, lets an
operator **reload the live feed** on demand, and — when the feed is late, down or
simply wrong — lets them **type the rate themselves**.

The module key is gone from `config/admin.php` and
`config/admin_permissions.php`; the console has its own area
(`exchange-rates`, group *Money*, roles `super_admin` and `admin`, the same roles
that could edit the module before). The old URLs 302 to the new page.

## How rates are stored

Every rate is a row in `exchange_rate_snapshots` (`base_currency`,
`quote_currency`, `rate`, `source`, `is_fallback`, `fetched_at`, `note`,
`updated_by_admin_id`). `CurrencyConverter` always reads **the newest row per
pair**, so:

* a live reload writes one row per tracked currency, stamped now;
* a manual override writes one row for one pair, stamped now;
* whichever was written last wins, and nothing is ever overwritten in place —
  the history stays available in the drawer.

A live reload therefore naturally supersedes an older manual override, which is
the behaviour an operator expects when they say "try the feed again".

## The board

Four tiles (pairs tracked, fresh rates, manual overrides, stale pairs), then one
tile per currency:

* `1 USD = 1,500.00 NGN` plus the inverse;
* the source badge — `Live · open.er-api.com`, `Manual override`, `Fallback seed`;
* age, the operator who edited it and their note;
* a red `⚠ stale` flag when the row is older than `EXCHANGE_RATE_STALE_HOURS`
  (default 24) or is a fallback seed.

Status banner: healthy when the newest live row is within the window, amber when
it is older, red when no feed is configured or the last reload failed. It always
carries a *Reload now* button.

Filters: search (currency, note, operator), source chips with counts
(all / feed / manual / fallback), sort (currency, highest rate, recently
updated) and a base-currency switch in the header.

## Reload live rates

`POST /admin/exchange-rates/refresh` (`throttle:6,1`) →

1. `ExchangeRateProvider` calls `EXCHANGE_RATE_ENDPOINT` (default
   `https://open.er-api.com/v6/latest/{base}`, no API key), 10s timeout;
2. rates are normalised to the requested base if the feed answers in another
   one (divide by the feed's own rate for the requested base);
3. only tracked currencies are written — the config list, every currency already
   in the table, and the default currencies of available countries;
4. one snapshot per currency is written with `source = <provider>`,
   `is_fallback = false`, `source_published_at` from the feed, plus an audit row
   (`exchange_rate.live_refresh`).

The response carries `updated` / `skipped` counts, and the toast reads
"20 live rates refreshed from open.er-api.com.".

If the feed cannot be used the endpoint answers **502** with
`manual_available: true` and the reason (`HTTP 503`, timeout, no rates, empty
feed). The page shows that reason in a red banner and keeps the manual form
available — this is the "live rate did not update" path.

## Manual override

`POST /admin/exchange-rates/manual` (`throttle:60,1`) with
`{base, quote, rate, note?}`:

* `rate` must be greater than zero, `quote` must be tracked and different from
  the base (**422** otherwise);
* a snapshot is written with `source = manual_admin`, `updated_by_admin_id` and
  the note;
* the previous rate and source are recorded in the audit entry
  (`exchange_rate.manual_update`).

The drawer (open a tile) shows the current rate, the inverse, the change versus
the previous snapshot and the newest live rate for comparison, then the form and
the last 30 snapshots. `GET /admin/exchange-rates/{base}/{quote}` powers it.

## Configuration

| Env | Default | Meaning |
| --- | --- | --- |
| `EXCHANGE_RATE_PROVIDER` | `open.er-api.com` | label stored on live rows |
| `EXCHANGE_RATE_ENDPOINT` | `https://open.er-api.com/v6/latest/{base}` | feed URL, `{base}` substituted |
| `EXCHANGE_RATE_TIMEOUT` | `10` | seconds |
| `EXCHANGE_RATE_BASE` | `USD` | default base of the console |
| `EXCHANGE_RATE_STALE_HOURS` | `24` | freshness window |

Any JSON feed with a `rates` object works: `rates_path`, `base_path` and
`published_at_path` in `config/exchange_rates.php` point at the right keys.

## Files

| Path | Role |
| --- | --- |
| `app/Features/Admin/Http/Controllers/Web/ExchangeRateAdminController.php` | board, pair history, manual write, reload |
| `app/Application/Money/ExchangeRateProvider.php` | feed client + normalisation to one base |
| `app/Application/Money/ExchangeRateFetchException.php` | "feed unusable" reason shown in the UI |
| `app/Application/Actions/Money/RefreshExchangeRates.php` | live snapshots + audit |
| `app/Application/Actions/Money/RecordManualExchangeRate.php` | manual snapshot + audit |
| `resources/views/admin/exchange-rates/index.blade.php` | board, status banner, drawer |
| `public/js/admin/exchange-rates.js` | filters, drawer, manual save, reload |
| `config/exchange_rates.php` | feed, freshness window, tracked currencies |
| `tests/Feature/AdminExchangeRatesTest.php` | module retirement, roles, latest-per-pair, staleness, manual save + converter, reload success/failure/normalisation |

## Tests

`AdminExchangeRatesTest` (14 tests) covers the behaviours above, using
`Http::fake()` for the feed — no network access is needed in CI.

The JS is covered by the jsdom harness `run12.js` (58 assertions): board render,
filters, drawer, client validation before posting, manual payload and re-render,
the 422 path, new-pair mode, reload success/failure banners and button recovery,
base switching and Escape.
