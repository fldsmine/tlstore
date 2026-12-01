# Moderation queues: deposits, app reviews and ad shares

Three purpose-built review screens replaced the generic module CRUD that used to
live at `/admin/modules/{deposit-moderation,review-moderation,share-moderation}`.
The module keys are gone from `config/admin.php` and
`config/admin_permissions.php`; the old URLs 302 to the new pages so bookmarks
and chat links keep working.

| Old URL | New page | Queue for |
| --- | --- | --- |
| `/admin/modules/deposit-moderation` | `/admin/deposits` | `ManualDepositSubmission` where `status = submitted` |
| `/admin/modules/review-moderation` | `/admin/reviews` | `ReviewSubmission` where `status = pending_review` |
| `/admin/modules/share-moderation` | `/admin/ad-shares` | `AdShareEvent` where `status = pending_validation` |

`/admin/modules/subscription-groups` moved as well — see
[admin-subscription-groups.md](admin-subscription-groups.md).

## Shape of each page

All three are the same shell (`admin.partials.moderation-queue-shell`) driven by
one script, `public/js/admin/moderation-queues.js`, with the per-page config in
`window.TL_MOD_QUEUE`:

* four overview tiles (queue length, approvals and rejections in the last 30
  days, value approved);
* a status chip row with live counts, a debounced search box, an optional
  secondary filter (currency for deposits, channel for shares) and a sort;
* a card list — avatar, subject, status badge, risk badge, four facts, reward
  amount, waiting time;
* a right-hand drawer with the full record: the sections the controller
  returns, the proof attachment (opened in a preview dialog, see below), the
  reviewer's answers (reviews only, with the risk-option and attention-check
  flags reused from the campaign report), risk signals and the decision history;
* a confirm dialog with an optional reason code (reviews and shares) and a
  reason that is required when rejecting.

Nothing reloads the page. `GET …/data` returns rows, stats, counts, filters and
lookup values; `GET …/{id}` returns one record; `POST …/{id}/decision` records
the decision and returns the refreshed record, stats and counts.

## Decisions and notifications

The decision endpoints are thin wrappers around the same domain actions the
admin API uses, so the ledger, audit entry and notification stay in one place:

| Page | Action | Approve | Reject |
| --- | --- | --- | --- |
| `/admin/deposits` | `DecideManualDeposit` | intent `paid`, top-up wallet credited, `manual_deposit_decision` notification | intent `failed`, notification with the reason |
| `/admin/reviews` | `DecideReviewSubmission` | task `completed`, review reward credited (plus referral), `review_decision` notification | task `cancelled`, notification with the reason |
| `/admin/ad-shares` | `DecideAdShare` | task `completed`, share reward credited, `ad_share_decision` notification | task `cancelled`, notification with the reason |

The notification is written inside the same database transaction as the status
change and uses a deterministic `notification_key`
(`manual-deposit-decision-<id>`, `review-decision-<id>`,
`ad-share-decision-<id>`), so a retried decision can never double-notify. The
`NotificationObserver` then fans the row out to FCM push and the template
email — the pages do not send anything themselves.

A decision on an already-decided record returns **422** with the action's own
message ("This deposit has already been reviewed.", "This review has already
been decided.", "This share has already been decided."). Rejections without a
reason fail validation (**422**, `required_if:decision,rejected`).

## Proofs

* `GET /admin/deposits/{deposit}/proof` streams `proof_storage_path` from the
  `local` disk.
* `GET /admin/ad-shares/{event}/proof` streams `evidence.screenshot_path`.

Both 404 when the file is missing and 403 for roles outside the area. The old
`/admin/modules/{module}/{record}/proof` route was removed with the modules.

Proofs are **previewed in place**, not downloaded: the routes answer with
`Content-Disposition: inline` by default (the browser would otherwise save the
image the moment it opened) and only become an attachment when the URL carries
`?download=1`. The record payload advertises both, built by
`App\Features\Admin\Support\ProofPreview`:

```json
{
  "label": "Payment proof",
  "url": "…/admin/deposits/12/proof",
  "download_url": "…/admin/deposits/12/proof?download=1",
  "type": "image",
  "mime": "image/png",
  "size": "812 KB"
}
```

The drawer's Evidence panel and its footer **View proof** button both carry
`data-proof-url` / `data-proof-download` / `data-proof-type`, which
`public/js/admin/proof-preview.js` turns into the preview dialog (zoom, *Save
image*, open in a new tab). Non-images and broken images fall back to a message
with the same save/open actions. The same component handles the Telegram
announcement images (`admin.telegram.image`, also inline with `?download=1`).
See [admin-dialogs.md](admin-dialogs.md).

## Roles

| Page | Area | Roles |
| --- | --- | --- |
| `/admin/deposits` | `moderation.deposits` | super_admin, admin, finance |
| `/admin/reviews` | `moderation.reviews` | super_admin, admin, moderator |
| `/admin/ad-shares` | `moderation.social` | super_admin, admin, moderator |

The area is enforced twice, deliberately: `admin.role:` on every route and
`AdminPermissions::allows()` at the top of every controller method, matching the
rest of the console.

## File map

| Path | Role |
| --- | --- |
| `app/Features/Admin/Http/Controllers/Web/DepositModerationController.php` | deposits: index, data, show, decide, proof, stats |
| `app/Features/Admin/Http/Controllers/Web/ReviewModerationController.php` | reviews: index, data, show, decide, stats, reason codes |
| `app/Features/Admin/Http/Controllers/Web/AdShareModerationController.php` | shares: index, data, show, decide, proof, stats |
| `app/Features/Admin/Support/ReviewAnswerPresenter.php` | shared answer rendering (also used by the campaign report) |
| `resources/views/admin/partials/moderation-queue-shell.blade.php` | shared page shell |
| `resources/views/admin/partials/moderation-queue-styles.blade.php` | shared `mq-*` styles |
| `resources/views/admin/{deposits,reviews,ad-shares}/index.blade.php` | per-page view (shell include + config) |
| `public/js/admin/moderation-queues.js` | list, filters, drawer, decision dialog |
| `tests/Feature/AdminModerationQueuesTest.php` | module retirement, roles, rows/filters/stats, approvals and rejections with notifications, proofs, double decisions |

## Tests

`AdminModerationQueuesTest` (19 tests) is the source of truth for the
behaviour above. Run it with:

```
php vendor/phpunit/phpunit/phpunit --no-coverage --filter AdminModerationQueuesTest
```

The JS is covered by the jsdom harness `run11.js` used during the build
(77 assertions across both new scripts).
