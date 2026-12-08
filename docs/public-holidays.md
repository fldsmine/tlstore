# Public-holiday break for tasks

Members can be told "no tasks today" on a public holiday without anyone
switching the marketplace off. The break applies to **app reviews and ad
shares only** — sponsored tasks, subscriptions, wallets and every admin flow are
untouched.

Two surfaces change:

| Screen | On a holiday |
| --- | --- |
| `review/lib/screens/daily_tasks_screen.dart` | The task list is **empty**. The usual "no tasks" promotion is replaced by the holiday notice: the holiday name, what the day stands for, the message and the time to come back. |
| `review/lib/screens/listings_screen.dart` | Listings still appear (members can browse, and the campaigns are still there tomorrow), but pressing **Start** opens a dialog with the same holiday message instead of claiming a task. |

Nothing is deleted, hidden or expired: a task claimed before the holiday can
still be submitted, because the gate sits on **claim**, not on submit.

## The two halves

The feature is deliberately split, because a day is a record and the wording is
copy:

| Half | Stored in | Edited on |
| --- | --- | --- |
| **Which days** | `holidays` table (one row per day) | **Admin → Public holidays** (`/admin/holidays`) |
| **What members read, when tasks resume, on/off** | `system_settings` under `holidays.*` | **System settings → Public holidays** (`/admin/settings?tab=holidays`) |

Both halves meet in `App\Application\Holidays\HolidayCalendar`, which is the only
reader of either. The API, the claim gates and the console preview all call it,
so the string an operator sees on the holidays page is the string a member
receives.

## One row, three shapes

A holiday is a single row and the *columns set* decide what it means — this is
what makes "every Sunday", "1 October 2026 only" and "1 October, every year" the
same feature rather than three:

| Console choice (`kind`) | Columns | Meaning |
| --- | --- | --- |
| **Every week** (`weekly`) | `weekday` (`0` = Sunday … `6` = Saturday); `observed_on` null | The board closes on that weekday, every week. |
| **One-off day** (`once`) | `observed_on`; `recurs_annually` false | That date only, e.g. a one-off declared holiday. |
| **Every year** (`annual`) | `observed_on`; `recurs_annually` true | The month and day recur — the stored year is ignored (that is how one import covers future calendars). |

Every row also carries `name`, `note` ("what the day stands for") and
`is_active`. Unticking *Observed* keeps a row on file without closing anything;
`is_active` is also what the row-level **Ignore / Observe** button flips.

Matching lives in `Holiday::matchesOn()`; matching is on the current day only —
no time windows, no half days — and it honours `is_active`.

## The message

`HolidayCalendar::status()` returns one payload, always with every key present, so
the app never guards for a shape change:

```json
{
  "active": true,
  "title": "Public holiday",
  "holiday": {
    "name": "Independence Day",
    "note": "Marks independence from Britain in 1960.",
    "date": "2026-10-01",
    "kind": "Every year",
    "repeat": "1 October (every year)"
  },
  "message": "Today, 1 October 2026, is Independence Day — a public holiday. …",
  "date": "2026-10-01",
  "date_label": "Thursday, 1 October 2026",
  "resume_at": "2026-10-02T08:00:00+00:00",
  "resume_day": "Friday, 2 October 2026",
  "resume_time": "8:00 AM",
  "applies_to": ["reviews", "ad_shares"],
  "checked_at": "2026-10-01T09:30:00+00:00"
}
```

On a working day `active` is `false` and `holiday`, `message`, `date`,
`date_label`, `resume_at`, `resume_day` and `resume_time` are all `null`.

`resume_at` is the **next open day** — not "tomorrow": a weekly break makes those
different, so a closed Sunday whose Monday is also a holiday returns Tuesday.
`nextOpenDay()` walks up to 60 days and then gives up rather than loop.

### Settings and placeholders

| Key | Default | Notes |
| --- | --- | --- |
| `holidays.enabled` | `true` | Master switch. While it is off every day is a working day and the message is never shown. The switch defaults to on but **no day exists until one is added**, so a fresh install changes nothing. |
| `holidays.title` | `Public holiday` | The headline above the message (`{title}`). |
| `holidays.resume_time` | `08:00` | 24-hour `HH:MM`. Anything unparseable falls back to `08:00` instead of failing. |
| `holidays.message` | see below | The sentence members read. Empty falls back to the built-in wording. |

Placeholders available in `holidays.message`: `{holiday}`, `{note}`, `{date}`
(e.g. *1 October 2026*), `{day}` (*Thursday*), `{resume_day}`, `{resume_time}`,
`{title}`. Runs of spaces are collapsed and each line is trimmed, so a template
that uses `{note}` on a day without a note does not leave a gap.

The default message:

> Today, {date}, is {holiday} — a public holiday. There are no app review or ad
> share tasks today. Please check back on {resume_day} at {resume_time}.

## The API

| Surface | Behaviour |
| --- | --- |
| `GET /api/v1/platform-holiday` | The payload above. The app asks before a claim so a tap shows the dialog. |
| `GET /api/v1/me/daily-tasks/{apps\|ads}` | On a holiday: `{"data": [], "meta": {"type": "apps", "reason": "platform_holiday", "holiday": {…}}}` — the same payload, before any subscription or limit check. |
| `POST /api/v1/review-campaigns/{campaign}/claim` | **423** `{"message": "…", "code": "platform_holiday", "holiday": {…}}` |
| `POST /api/v1/ads/{ad}/claim` | **423**, same body. |
| submit endpoints | **Not gated.** Work claimed earlier can still be finished. |

The 423 code is the authority; the app's pre-check is only there to avoid a
pointless round trip and to show the dialog without an error banner. A failed
pre-check is ignored on purpose — a flaky network must not stop a legitimate
task, and the server refuses the claim anyway.

In Flutter: `AuthApi.platformHoliday(token)` reads the endpoint;
`PlatformHoliday.fromPayload()` in
`review/lib/features/holidays/platform_holiday.dart` returns `null` on a working
day; `showPlatformHolidayDialog()` renders it; `daily_tasks_screen.dart` builds
the notice from `meta.holiday`; and `listings_screen.dart` checks before
`_claimTask()`.

## The console page

`/admin/holidays` (area `holidays`, group *Configuration*, roles `developer`,
`super_admin`, `admin`) is one page:

* **Today** — the live status. Closed today shows the holiday, the exact message
  and the resume day/time; open shows the *next* break and its repeat rule.
* **Add a holiday / Edit** — name, repeat kind (the form shows the weekday picker
  for *Every week* and the date picker otherwise), "what the day stands for",
  and the *Observed* tick. `?edit={id}` loads a row into the same form.
* **Weekly breaks** and **One-off & yearly days** — two tables with Edit,
  Ignore/Observe and Delete.
* **Import the national calendar** — a year, one button (below).

Every write is a plain form post and a redirect, so the page works with
JavaScript off; `public/js/admin/holidays.js` only switches the kind's fields
(hidden controls are disabled so they cannot block the submit).

Audit events (`AdminAuditLogger`, entity `Holiday`): `holiday.created`,
`holiday.updated`, `holiday.toggled`, `holiday.imported`, `holiday.deleted`.
Routes are throttled (12/min for the import, 60/min for the rest).

`GET …/holidays/preview?date=YYYY-MM-DD` returns the same JSON the app would read
for that date, so Christmas can be checked in October. The page has **no sidebar
entry**: the dashboard carries the shortcut directly below *AI listing
generator*, for roles with the `holidays` area.

Refusals are inline validation errors: `name` is required (max 120), `note`
max 500, `kind` must be one of the three, `weekday` is required only for
`weekly` (0–6) and `observed_on` only for the dated kinds (`Y-m-d`).

## Importing the calendar

`HolidayCatalog` holds the recognised Nigerian public holidays:

| Day | Kind | Source |
| --- | --- | --- |
| New Year's Day (1 Jan), Workers' Day (1 May), Democracy Day (12 Jun), Independence Day (1 Oct), Christmas (25 Dec), Boxing Day (26 Dec) | every year | fixed dates |
| Good Friday, Easter Monday | one-off per year | computed — Gregorian computus in pure PHP, so `ext-calendar` is not needed |
| Eid al-Fitr, Eid al-Adha, Eid al-Maulud | one-off per year | published federal dates for 2025–2027, each note saying the date follows the moon sighting |

`php artisan db:seed --class=HolidayCalendarSeeder` imports **this year and
next**. The seeder is deliberately not part of `DatabaseSeeder`: a seeded
calendar closes the member boards on real holidays, and that should be a
decision, not a side effect of an install or a test run.

The import is idempotent: an annual day is matched by name, a dated one by name
and date, so importing 2027 keeps 2026's Eid rows and re-running adds nothing.
Rows an operator edited (a renamed day, an ignored day) are never touched — which
also means a renamed imported day is simply imported again under its original
name.

**Yearly chore:** the fixed dates need no attention, but Easter and the Islamic
days are per-year facts. Once a year, press *Import calendar* with the next year
(preferably in December) or re-run the seeder. Holidays for a year that has not
been imported simply do not exist, so the board stays open.

## Tests

`tests/Feature/PlatformHolidayTest.php`:

* the status payload on a working day (and that it needs a member);
* an annual day composing the message, the resume day and the resume time —
  including crossing into the next year;
* a weekly break repeating, and `nextOpenDay()` skipping a closed tomorrow;
* an ignored day and the master switch both opening the board;
* settings-driven title, resume time and template, with a malformed time falling
  back to `08:00`;
* the daily board empty with `reason: platform_holiday` for both task types;
* claims refused with **423** for a review campaign and an ad, and *not* refused
  the next day;
* the console listing, creating and auditing a day, the moderator `403`, the
  import's idempotency and cross-year behaviour, the Easter computation, the
  preview endpoint, the settings tab and the dashboard link order.

## Known edges

* A holiday does **not** stop a member from opening an already-claimed task, and
  does not refund or extend anything.
* A break that would run past 60 days makes `nextOpenDay()` answer "tomorrow"
  rather than hang; that is a configuration mistake, not a supported mode.
* The note is member-facing copy: keep it a sentence, not internal shorthand.
