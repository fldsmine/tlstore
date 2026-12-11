# Sponsored tasks

A sponsored task is a share task the **platform** runs itself. It belongs to no
advertiser and needs no package: every registered member may do it, and the
reward is paid into the **bonus wallet**. It exists for the days when the
marketplace has nothing to hand out — the app still has something to offer.

The screens are `admin/console/sponsored-tasks` (create, edit, status) and, in the
app, the dashboard strip plus `/sponsored-tasks/<id>`.

The strip renders each task with its `share_image` — the poster the member is
asked to post — as the card artwork: the photo fills the card, a dark scrim keeps
the white title, platform pill and reward readable, and a card whose task has no
poster (or whose poster fails to load) falls back to the light card or the brand
tint. That makes the dashboard preview the campaign itself rather than another
row of text.

## The one rule that shapes everything: today

A task is offered on its `publish_date`, and the feed only answers with tasks
published **today** (`SponsoredTask::scopePublishedOn()`). Yesterday's task stops
matching on its own, so nothing has to expire it and no scheduler has to tidy up.

A task leaves a member's strip only when **a proof has been uploaded** for it:
`SponsoredTaskFeed::forUser()` excludes tasks whose submission has a
`proof_uploaded_at`, and nothing else. Opening a task is not finishing it — a
member who tapped a card and walked away still has it in front of them, and the
card taps straight back into the page with the upload form open. That matters
because `sponsored_task_submissions` has a unique `(sponsored_task_id, user_id)`
index: once a row exists the task can never be started again, so hiding it on
`opened` would strand the member with a task they can no longer reach. (The
predicate also excludes a row that moved past `opened` some other way, so a
missing-proof rejection cannot reappear as if untouched.) `open` stays
idempotent — a second visit keeps the first `opened_at`, so the time-on-task
rule cannot be reset by leaving and coming back.

**My sponsored tasks** (`/my-sponsored-tasks`, linked from the strip header as
*My submissions*, which stays visible — with a paused note — even while the
switch is off, so history is never locked away) is the other half: it lists every
submission grouped as still to finish (`opened`, no proof yet), waiting for a
decision (`pending`) and decided (`approved`/`rejected`). Each card opens a sheet
with the full record —
opened/proof/decision timestamps, time on task, the reward offered, what the
bonus wallet received, the decision code and its reason — and an `opened` row
whose task is still live on its publish day carries a **Complete task** button
that reopens the task page with the upload form.

`GET /api/v1/me/sponsored-task-submissions` backs the page and answers
`can_submit_proof` per row with the same rules `SubmitSponsoredTask` enforces
(feature on, task live, published today), so the button is never offered for a
door the server would close. `GET /api/v1/sponsored-tasks/{task}` returns the
same flag for the task page itself, which is what stops an unfinished task from
being reported as "proof received".

## Data

| Table | What it holds |
| --- | --- |
| `sponsored_tasks` | The task: title, `task_type` (facebook, telegram, instagram, tiktok, whatsapp, x, youtube), `instruction`, `share_message`, `share_image`, `task_url`, `currency`, `task_reward`, `total_share` (approved proofs), `maximum_share` (null = unlimited), `publish_date`, `status` |
| `sponsored_task_submissions` | One row per member per task: `status` (`opened` → `pending` → `approved`/`rejected`), `opened_at`, `proof_uploaded_at`, `spent_seconds`, `proof_path`, the reward frozen at submission (`reward_minor`, `reward_currency`), what was actually credited (`awarded_minor`, `awarded_currency`), and the decision (`decision_code`, `decision_reason`, `decided_at`) |

`status` on a task is `draft` (admin only), `active` (offered), `paused` (hidden,
keeps its approvals) or `completed` (slots gone). The console's status dialog is
the only quick action on the card.

## Time on task

`POST /api/v1/sponsored-tasks/{task}/open` is called when the task page opens and
stamps `opened_at` **on the server**; reopening the page keeps the first stamp, so
closing and coming back cannot reset the clock.

When the proof arrives, `spent_seconds` is the server's measurement
(`proof_uploaded_at - opened_at`). The client's own stopwatch is sent with the
upload and used **only** when the server has no `opened_at` at all — an offline
start, or an open call that never arrived. A member who pays for that gap still
gets judged on the time they reported, which is fairer than rejecting them for a
lost request.

## Approval

`php artisan app:auto-approve-sponsored-tasks` runs every five minutes
(`routes/console.php`) and decides proofs that are older than
`app.auto_approve_sponsor_task.delay_minutes` (0 turns it off):

| Condition | Outcome |
| --- | --- |
| no proof image | rejected, `missing_proof` |
| `spent_seconds` below `app.auto_approve_sponsor_task.spent_time` (seconds) | rejected, `insufficient_time` |
| image **and** enough time | approved, `app_auto_approved` |

Approval credits `WalletType::Bonus` through `CreditUserWallet`, which converts
the task's currency into the member's **wallet currency** and records both sides
in the ledger entry's metadata. The member is notified either way, the queued
`transactions` row moves to `approved`/`rejected`, and `total_share` goes up; the
last slot flips the task to `completed`.

Everything is written to `storage/logs/sponsored-tasks.log`, one report per run.

## Settings

| Key | Default | Where |
| --- | --- | --- |
| `sponsored_tasks.enabled` | on | System settings → **Sponsored tasks** |
| `app.auto_approve_sponsor_task.delay_minutes` | 30 | System settings → **Automation** → Auto-approval |
| `app.auto_approve_sponsor_task.spent_time` | 60 seconds | System settings → **Automation** → Sponsored tasks |

With the switch off, the feed answers `enabled: false` with an empty list, so the
dashboard shows no cards — the strip header stays with a paused note so the
*My submissions* link is not lost — and `/sponsored-tasks/<id>` says the feature
is not available. The approval command keeps running: proofs submitted while the
feature was on are still owed their decision.

## Admin consoles

Both screens use the shared console shell
(`resources/views/admin/consoles/index.blade.php`, `public/js/admin/consoles.js`),
so they are jQuery + JSON endpoints, and both sit in the sidebar under
**Marketplace**, directly below *Ads listings*. Both use the `content`
capability — the same team that runs the rest of the catalog.

**Sponsored tasks** — `/admin/console/sponsored-tasks`. Create, edit, filter,
sort, delete, and the status dialog. Uploads land in
`public/storage/sponsored-tasks` (disk `public`, 10 MB, image only) and are
removed when a task is deleted or its image is replaced.

**Sponsored submissions** — `/admin/console/sponsored-submissions`, the
participants list. One card per member per task: their name, the task, the proof
(thumbnail plus *View proof* for the full image), the reward, the time they spent
on the page, when they submitted, when the verdict landed and what the bonus
wallet actually received.

### Where a member's proof lives

A proof is private evidence. The app uploads it to
`storage/app/private/sponsored-task-proofs/{user_id}/{file}` on the `local`
disk — the controller names the disk instead of inheriting the deployment
default, so a `FILESYSTEM_DISK=public` install cannot publish member uploads into
the web root.

There is therefore **no URL for it**: `/storage/...` only ever serves the
`public` disk, which is why an old preview that used `Media::url()` showed a
broken image. The console streams the file instead, through
`GET /admin/console/sponsored-submissions/{submission}/proof`
(`admin.role:content`, the same capability that opens the console):

| Request | Answer |
| --- | --- |
| the card's thumbnail and *View proof* | the route, `Content-Disposition: inline` |
| *?download=1* (the dialog's **Save image**) | the same route as an attachment |
| the file is not on disk | `404`, and the card advertises no proof at all |

`ProofPreview::disk()` finds the file on the `local` disk first and falls back to
`public`, so rows uploaded while a deployment still used the public disk keep
previewing without a data migration. Deposits and ad-share screenshots go through
the same helper and the same inline-then-download pattern. Search by member name, username, email or task title;
filter by status and by task. A task card links straight here, filtered to that
task, as *Participants (n)*.

The screen is read-only except for the decision: submissions come from the app,
never from an admin, and a decided proof is history. That is also why there is no
create, edit or delete button.

## Manual decisions

The approval command is not the only way a pending proof gets its verdict. A
card for a proof that is still `pending` offers **Decision → Approve / Reject**,
with an optional note to the member. The choice posts to the console's action
endpoint, which runs the very same `DecideSponsoredTaskSubmission` the command
uses — so a manual approval pays the bonus wallet with the same conversion, the
ledger entry, the notification and the `total_share` accounting, and a manual
rejection writes the note into `decision_reason` and the member's notification.
The decision is audited against the admin who made it (`sponsored_task.approved`
/ `sponsored_task.rejected`).

A decided proof keeps its chip but loses the control, and deciding one twice is
refused (`422`). Manual decisions work whether or not the auto-approver is
switched on, which is the escape hatch when a member's proof sits past the wait
window and nobody wants to wait for the next run.

## Deleting a task

A task with a proof still waiting for a verdict cannot be deleted. The console
refuses with the count and points at the submissions screen — deleting it would
strand the member's proof — and the card's Delete button is disabled with that
reason on hover.

Once every proof is decided the task can be deleted, which soft-deletes it: the
submissions, the ledger entries and the audit trail stay where they are, and the
submissions console still shows the participants (its task relation reads
trashed rows too). A task that has any submission at all is never hard-deleted;
`SponsoredTask::booted()` stops a `forceDelete()` so a stray command cannot wipe
the record of who was paid.

## Tests

`tests/Feature/SponsoredTasksTest.php` pins the feed's day/once rules, the feature
switch, a subscription-free open + submit, the image requirement, the
bonus-wallet conversion, both rejection codes, the delay window, and the console
round trip. `tests/Feature/SponsoredSubmissionsConsoleTest.php` covers the
participants list, searching by member and task, manual approve and reject (and
the bonus wallet they pay), refusing a second verdict, the read-only endpoints,
and the delete guards. `tests/Feature/AdminModuleConsoleTest.php` covers the
console shells and role access for both resources.
