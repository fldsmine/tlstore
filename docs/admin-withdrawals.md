# Admin withdrawals workspace

`/admin/modules/withdrawal-moderation` was a generic CRUD screen: it could edit
a status column, ignored the ledger, skipped the reservation release and needed a
full reload for every action. It is gone. Withdrawals now have their own queue at
`/admin/withdrawals`, modelled on the Flutter moderation screen
(`review/lib/screens/admin/admin_moderation_screen.dart` → `_ModerationQueue.withdrawals`)
and driven entirely over jQuery/AJAX.

| Route | Name | Purpose |
| --- | --- | --- |
| `GET /admin/withdrawals` | `admin.withdrawals.index` | Shell: hero, stat strip, filters, table, drawer, confirm dialog |
| `GET /admin/withdrawals/data` | `admin.withdrawals.data` | Queue JSON (rows, meta, stats, `status_counts`, filters) |
| `GET /admin/withdrawals/{withdrawal}` | `admin.withdrawals.show` | Drawer JSON (request detail, ledger, audit activity, context) |
| `POST /admin/withdrawals/{withdrawal}/settle` | `admin.withdrawals.settle` | `paid` or `rejected` via `SettleWithdrawal` |
| `GET /admin/modules/withdrawal-moderation` | `admin.modules.withdrawals` | 302 to the queue, so old bookmarks keep working |

The module is no longer in `config/admin.php`, the module picker, the dashboard
quick links or the sidebar, so nothing points at the old screen.

## Roles

`super_admin`, `admin` and `finance` may open the queue and settle requests;
every other admin role gets a 403 and guests are sent to the admin login.
Settlement itself is throttled to 30 posts a minute.

## Page behaviour

* Hero with a live summary, then four stat cards recomputed on every call:
  awaiting decision (count + reserved volume), in progress, settled in the last
  30 days, and the currency mix.
* Search (debounced, 280 ms) matches request id, provider reference, idempotency
  key, and the requester's name, username or email.
* Status chips (`All`, `Awaiting decision`, `Processing`, `Paid`, `Rejected`,
  `Failed`, `Cancelled`) carry live counts from `status_counts`.
* Optional filters: payout method (withdrawal option id), currency, requested
  from/to dates, sort (`newest`, `oldest`, `amount`, `amount_low`) and page size
  (25/50/100). Invalid values fall back to the defaults server-side instead of
  leaking into the query.
* Pagination, the reset link and row actions all update the queue in place — no
  page reloads anywhere.
* Each row shows the payout (amount − fee), the fee, the method, the source
  wallet, the status badge, the request time and its relative age.

## Settlement

Row actions and the drawer both open the same confirm dialog:

* **Mark paid** — optional provider reference; posts the reservation, records
  `processed_by_admin_id`/`processed_at`, notifies the user and writes
  `withdrawal.paid` to the audit log.
* **Reject** — a reason is required; it is sent to the user in their
  notification and stored as `failure_reason`. The reservation is released with
  an idempotent `withdrawal-release:{id}` credit so funds return to the wallet
  exactly once.

Both paths call the existing domain action
(`app/Application/Actions/Moderation/SettleWithdrawal.php`), so the web console,
the API and the Flutter app cannot drift apart: the ledger, the user
notification, the Telegram job and the audit entry are produced in one place.
Requests that are no longer `pending` answer `422` with the action's message, and
the dialog shows it inline without closing.

## Drawer

Clicking a row (or **Review**) slides in a panel with:

* Payout facts: payout, amount, fee, method, wallet, wallet balance, the package
  snapshot at request time and the requester's withdrawal history.
* Request facts: requested/processed timestamps, the administrator, provider
  reference, rejection reason and the idempotency key.
* Payout details labelled from the withdrawal option's field names
  (`Account number`, `Bank`, …).
* The ledger entries attached to the request (reservation, release) with
  direction, amount and status, plus the administrator activity from
  `AuditLog` (`entity_type = withdrawal_request`).

`Esc` or the backdrop closes the drawer; `Esc` closes the confirm dialog first.

## Code map

* `app/Features/Admin/Http/Controllers/Web/WithdrawalAdminController.php`
* `resources/views/admin/withdrawals/index.blade.php`
* `public/js/admin/withdrawals.js`
* `tests/Feature/AdminWithdrawalsAreaTest.php`

The old module is still referenced by name only in the legacy redirect route.
