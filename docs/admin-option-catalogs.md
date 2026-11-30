# Admin option catalogs: deposit methods & withdrawal methods

`/admin/modules/payment-options` and `/admin/modules/withdrawal-options` were
generic CRUD tables whose two most important columns were raw JSON textareas:
the accounts a user pays into (`payment_options.addresses`) and the payout
details a method asks for (`withdrawal_options.fields`). Both now have their own
pages, with real editors and jQuery/AJAX for every create, edit, toggle and
delete.

| Page | Route | Legacy URL |
| --- | --- | --- |
| Deposit methods | `/admin/payment-options` | `/admin/modules/payment-options` → 302 |
| Withdrawal methods | `/admin/withdrawal-options` | `/admin/modules/withdrawal-options` → 302 |

`…/create` forwards to the page (the drawer handles creation) and
`…/{record}/edit` forwards with `?edit={id}`, which opens that record straight in
the drawer.

JSON endpoints on both pages:

```
GET    /admin/{catalog}/data          rows, meta, stats, status_counts, filters, currencies
GET    /admin/{catalog}/{id}          one record, typed, for the editor
POST   /admin/{catalog}               create
PATCH  /admin/{catalog}/{id}          update
POST   /admin/{catalog}/{id}/toggle   availability switch
DELETE /admin/{catalog}/{id}          delete (audited)
```

`super_admin`, `admin` and `finance` may open and edit both; other roles get a
403. Writes are throttled to 30 a minute and every change writes an audit entry
(`payment_option.created|updated|toggled|deleted`,
`withdrawal_option.*`) against `entity_type` `payment_option` /
`withdrawal_option`.

## Deposit methods (`payment_options`)

These are the ways a user hands money to the platform outside a gateway — a bank
account, a mobile-money number, a PayPal address, a crypto wallet.

* Cards show the logo, name, method key, code, currency, the exchange rate
  (`1 USD = 1,500 NGN`), the charge (`No extra charge`, `2% + $1`), the display
  order and the deposit accounts.
* **The JSON column is a repeatable list now.** "Add account" appends a row;
  each row is one line shown to the user exactly as typed
  (`0508466528 - ODEI ROSE BIANTEY - VODAFONE`). Blank rows are dropped before
  validation, and at least one account is required — a method with nowhere to pay
  is useless.
* The editor computes the charge live: `USD 100.00 → 150,000.00 NGN + 0.00 NGN
  charge = 150,000.00 NGN`.
* The availability switch pauses a method without deleting it; paused methods
  disappear from the funding screen (the public `/spotlights` payload reads the
  same table, so nothing else needed changing).
* Delete removes the method and its accounts after a confirmation.

## Withdrawal methods (`withdrawal_options`)

These are the payout routes plus the platform's cut: `tax` is the fee percentage
kept from every withdrawal, `min_withdrawal` the smallest request allowed.

* Cards show the icon, name, key, currency, the service fee, the minimum, how
  many payout fields the method asks for, how many requests have used it and a
  worked example: `100 USD → 90 USD after the 10% fee`.
* **The JSON column is a field builder now.** Every payout field the app already
  labels (`bank_name`, `account_number`, `account_name`, `phone_number`,
  `provider`, `paypal_email`, `wallet_address`, `network`, …) is a toggle, and
  any custom key can be added. Selected fields are listed in order with a ✕, and
  the order is what the user's payout form follows. Keys are lower-cased and
  de-duplicated before validation; at least one field is required.
* Keys that mean something to the app — `bank_transfer`, `mobile_money`,
  `paypal`, `crypto` — are called out in the drawer, because the mobile payout
  form keys off them.
* The availability switch pauses a method; `DELETE` refuses with `409` while any
  withdrawal request or saved payout profile still references it (the database
  also restricts that delete), and the dialog shows the refusal inline. Pause
  instead.

## Code map

* `app/Features/Admin/Http/Controllers/Web/PaymentOptionAdminController.php`
* `app/Features/Admin/Http/Controllers/Web/WithdrawalOptionAdminController.php`
* `resources/views/admin/options/_styles.blade.php` — shared styles
* `resources/views/admin/payment-options/index.blade.php`
* `resources/views/admin/withdrawal-options/index.blade.php`
* `public/js/admin/options.js` — one shell for both catalogs (`TL_OPTIONS.kind`)
* `tests/Feature/AdminOptionCatalogTest.php`
