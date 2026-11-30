# Admin campaign requests workspace

`/admin/modules/campaign-orders` was a generic CRUD table: it could flip a
status column, showed the campaign currency without the wallet debit, never
explained what a rejection refunds and reloaded the page for every decision. It
is gone. Campaign requests now have their own review queue at
`/admin/campaigns`, modelled on the Flutter screen
(`review/lib/screens/admin/admin_campaign_orders_screen.dart`) and driven
entirely over jQuery/AJAX.

| Route | Name | Purpose |
| --- | --- | --- |
| `GET /admin/campaigns` | `admin.campaigns.index` | Shell: hero, stat strip, filters, table, drawer, confirm dialog |
| `GET /admin/campaigns/data` | `admin.campaigns.data` | Queue JSON (rows, meta, stats, `status_counts`, filters) |
| `GET /admin/campaigns/{order}` | `admin.campaigns.show` | Drawer JSON (order, wallet, requester history, audit activity) |
| `POST /admin/campaigns/{order}/decide` | `admin.campaigns.decide` | `approved` or `rejected` via `DecideCampaignOrder` |
| `GET /admin/modules/campaign-orders` | `admin.modules.campaign-orders` | 302 to the queue, so old bookmarks keep working |

The module is no longer in `config/admin.php`, the module picker, the decide
form, the dashboard quick links or the sidebar, so nothing points at the old
screen. The API (`GET/POST /api/v1/admin/campaign-orders…`) is unchanged.

## Roles

`super_admin`, `admin` and `moderator` may open the queue and decide requests —
the same set that had the module before. Finance and content admins get a 403,
guests are sent to the admin login. Decisions are throttled to 30 posts a
minute.

## Page behaviour

* Hero with links to the live campaigns console and campaign pricing, then four
  stat cards recomputed on every call: awaiting decision (count + charged
  value), approved in the last 30 days (count + campaign budget), rejected in
  the last 30 days (count + refunded value) and service fees retained over the
  same window.
* Search (debounced, 280 ms) matches the campaign name, target link, platform,
  order number, and the requester's name, username or email.
* Status chips (`All`, `Awaiting decision`, `Approved`, `Rejected`) carry live
  counts from `status_counts`.
* Optional filters: platform (database values plus every platform configured in
  `campaign.services`), requested from/to dates, sort (`newest`, `oldest`,
  `amount`, `amount_low`) and page size (25/50/100). Invalid values fall back to
  the defaults server-side instead of leaking into the query.
* Rows show the order number, requester, campaign (name, action × quantity,
  target link), the charged total with the budget/fee split, the status badge,
  the request time and relative age, plus *Review* / *Approve* / *Reject*.
* Pagination, the reset link and row actions update the queue in place — no page
  reloads anywhere.

## Approval and rejection

Both actions post to the same confirm dialog and then to
`App\Application\Actions\Campaigns\DecideCampaignOrder`, so the web console, the
API and the Flutter app cannot drift apart.

**Approved** — creates the live `Ad` from the order (budget funds the task
rewards, the service fee is retained), sets `reviewed_by_admin_id` /
`reviewed_at` / `admin_note`, moves the original charge to `approved`, writes an
in-app notification and audits `campaign_order.approved`. The drawer then links
straight to the ad in the ads console.

**Rejected** — a reason is required. It is stored as `admin_note`, sent to the
user in their notification and kept in the audit entry. The refund is:

* **the task budget only** — `quantity × unit price`;
* **to the top-up fund wallet** in the currency that was actually debited;
* **the service fee is non-refundable** — it is the platform's charge for
  reviewing and preparing the campaign.

The refund is taken proportionally out of `debited_amount_minor` (an order
priced in another currency was converted once at checkout, and converting again
at refund time would move money with the FX rate), so
`refund_minor + retained_service_fee_minor = debited_amount_minor` always holds.
Both halves are written into the ledger entry's `metadata` and the audit entry,
the credit is idempotent (`campaign-order:{id}:refund`), and the original charge
moves to `rejected` while the refund projects as a separate `completed` row.

Orders that are no longer `pending` answer `422` with the action's message, and
the dialog shows it inline without closing.

## Drawer

Clicking a row (or **Review**) slides in a panel with:

* the budget breakdown — unit price × quantity, campaign budget, service fee
  (with the percentage), charged total and the actual wallet debit;
* the refund preview (or the recorded refund once rejected): what returns to the
  top-up wallet and what the platform keeps;
* request facts: platform, action, quantity, target link, instructions,
  timestamps, reviewer, admin note and the idempotency key;
* the live ad once approved, with a deep link into the ads console;
* the requester: contact details, top-up wallet balance and their campaign
  history (requests, approved, rejected, refunded);
* administrator activity from `AuditLog` (`entity_type = user_campaign_order`).

`Esc` or the backdrop closes the drawer; `Esc` closes the confirm dialog first.

## Code map

* `app/Features/Admin/Http/Controllers/Web/CampaignOrderAdminController.php`
* `app/Application/Campaigns/CampaignOrderRefund.php` — the refund/fee split
* `app/Application/Actions/Campaigns/DecideCampaignOrder.php`
* `resources/views/admin/campaigns/index.blade.php`
* `public/js/admin/campaigns.js`
* `tests/Feature/AdminCampaignOrdersAreaTest.php`
