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
| `POST /admin/withdrawals/bulk/processing` | `admin.withdrawals.bulk.processing` | Claim selected `pending` requests as `processing` |
| `POST /admin/withdrawals/bulk/reject` | `admin.withdrawals.bulk.reject` | Reject selected open requests with one reason (funds released) |
| `POST /admin/withdrawals/bulk/paid` | `admin.withdrawals.bulk.paid` | Mark selected open requests `paid` (one optional shared reference) |
| `POST /admin/withdrawals/bulk/download` | `admin.withdrawals.bulk.download` | Excel payout sheet, optionally marking the selection `processing` or `paid` |
| `POST /admin/withdrawals/{withdrawal}/auto-pay` | `admin.withdrawals.auto_pay` | Pay one `processing` request through the active provider |
| `POST /admin/withdrawals/auto-pay` | `admin.withdrawals.auto_pay.all` | Auto pay a selection (up to 10 per run) |
| `GET /admin/withdrawals/{withdrawal}/payout-status` | `admin.withdrawals.payout_status` | Pull the provider's latest answer for a released payout |
| `GET /admin/modules/withdrawal-moderation` | `admin.modules.withdrawals` | 302 to the queue, so old bookmarks keep working |

The module is no longer in `config/admin.php`, the module picker, the dashboard
quick links or the sidebar, so nothing points at the old screen.

## Roles

`super_admin`, `admin` and `finance` may open the queue, run batches and settle
requests; every other admin role gets a 403 and guests are sent to the admin
login. Every endpoint is throttled: 30/min for claims and settlement, 20/min for
rejections and downloads, 10/min for a whole auto-pay run and 60/min for a single
payout or status pull.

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
Both `pending` and `processing` requests can be paid or rejected — `processing`
still holds the reservation, so rejecting it releases the money. Anything later
(`paid`, `rejected`, `failed`, `cancelled`) answers `422` with the action's
message ("This withdrawal is no longer open for settlement.") and the dialog shows
it inline without closing.

## Batch payout run

Selecting rows reveals the batch bar, which only offers what the selection can
actually do — no "mark paid" for rows that are already closed, no "auto pay"
when nothing selected is payable:

| Selection | Actions |
| --- | --- |
| anything open | **Download Excel** (no status change), **Mark paid**, **Reject** |
| has `pending` | **Mark processing**, **Download & mark processing** |
| has `processing` | **Download & mark paid**, **Auto pay all** |

* **Mark processing** claims the run (`MarkWithdrawalsProcessing`): the request
  moves to `processing`, an audit entry (`withdrawal.processing`) is written and
  the wallet reservation is untouched. Only `pending` rows move; the rest are
  reported back with a reason ("Only an awaiting request can be marked as
  processing.") instead of failing the batch.
* **Mark paid** settles every selected request through `SettleWithdrawal` (an
  optional shared bank/reference is stored as the provider reference). Use it
  after the transfers have actually been made: it posts reservations and
  notifies members.
* **Reject** asks for one reason, then settles every selected request through
  `SettleWithdrawal` — the reservation is posted, a release credit returns the
  money to the withdrawal wallet, the member is notified and
  `withdrawal.rejected` is audited, exactly as a single rejection.
* Batches are capped at 100 selections, and every batch is audited
  (`entity_type = withdrawal_batch`, the workbook file name as `entity_id`).

`processing` is not `paid`: it only says finance is paying this run. The money
moves when the request is paid — by hand or by the provider.

## Excel payout sheet

**Download**, **Download & mark processing** and **Download & mark paid** build
one `.xlsx` workbook (`WithdrawalPaymentSheet` + `XlsxWriter`, no spreadsheet
dependency): request, member, username, email, bank, bank code, account number,
account name, method, requested amount, fee, payout, currency, status at export,
requested at and the request's note. Amounts are written as numbers in major units with the
currency in its own column, so a run can be totalled in Excel.

Rows that cannot be in a payout sheet (not a bank transfer, not NGN) or cannot be
moved by the requested action are listed on a second sheet, **Not payable**, with
the reason — a selection of twelve that yields eleven rows says why.

The workbook is built *before* any status changes, and the file is POSTed back as
a blob (the download changes statuses, so it must carry the CSRF token). The
response headers `X-Download-Filename`, `X-Withdrawal-Rows`,
`X-Withdrawal-Marked` and `X-Withdrawal-Skipped` tell the console what happened,
and the toast repeats it.

## Auto pay

`processing` rows also offer **Auto pay** per row and **Auto pay all** for the
selection. Both call the active payout provider (see
[withdrawal-payouts.md](withdrawal-payouts.md)); Bachs is the only driver today
and only **Bank transfer** in **NGN** is eligible.

* **Accepted** — the provider took the payout and returned its own reference. The
  request is settled through `SettleWithdrawal` (ledger, notification, Telegram,
  `withdrawal.paid`), the provider id becomes `provider_reference`, and
  `auto_provider` / `auto_pay_status` / `auto_pay_reference` /
  `auto_pay_attempts` record the attempt.
* **Refused** — the provider's words go into `failure_reason` (and the drawer's
  Auto pay panel), the request **stays in `processing`**, and the operator can
  retry, fix the bank details or mark it paid by hand. A refusal never releases
  the reservation and never notifies the member.
* **Pending review** — the provider is still validating the payee; the request
  also stays in `processing`, with the provider's message.
* **Blocked before it starts** — every `processing` row shows **Auto pay**, even
  when the request cannot be paid yet: the button is dashed/disabled-looking, the
  first reason sits under the status, and clicking it shows the whole reason
  (also in the drawer). The batch bar says the same for a selection with nothing
  payable. The reasons are the ones in
  [withdrawal-payouts.md](withdrawal-payouts.md#why-a-row-says-it-cannot-be-auto-paid):
  another method, another currency, no account number, no provider bank code.

`Auto pay all` attempts at most **10** requests per run (each payout can be
several provider calls on first use) and reports the remainder as *left for the
next run*. A refusal on one request never stops the others.

The drawer's **Payout status** button pulls the provider's latest answer for a
released payout. A late `failed` is recorded and audited
(`withdrawal.payout_failed_after_payment`) but does **not** demote a `paid`
request — reversing a posted reservation is a finance decision.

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
* An **Auto pay** panel for `processing` requests and anything the provider has
  touched: provider, provider status, provider payout id, attempts with the last
  timestamp, and the provider's own message. The footer offers **Auto pay**
  (only when the provider can pay this request, with the reason as a tooltip)
  and **Payout status** (once there is a payout to check).

`Esc` or the backdrop closes the drawer; `Esc` closes the confirm dialog first.

## Code map

* `app/Features/Admin/Http/Controllers/Web/WithdrawalAdminController.php`
* `resources/views/admin/withdrawals/index.blade.php`
* `public/js/admin/withdrawals.js`
* `app/Application/Actions/Moderation/{SettleWithdrawal,MarkWithdrawalsProcessing,AutoPayWithdrawal,RefreshWithdrawalPayoutStatus}.php`
* `app/Application/Export/{XlsxWriter,WithdrawalPaymentSheet}.php`
* `app/Application/Withdrawals/*` and [withdrawal-payouts.md](withdrawal-payouts.md)
* `tests/Feature/AdminWithdrawalsAreaTest.php`

The old module is still referenced by name only in the legacy redirect route.
