# Withdrawal payouts (auto pay providers)

The withdrawals console can pay a request through a payout provider instead of a
human making the bank transfer. One provider is **active** at a time, chosen in
System settings → Withdrawals; **Bachs** is the only driver implemented today.

Auto pay is deliberately narrow:

| Rule | Why |
| --- | --- |
| Method **Bank transfer** only | It is the only rail the provider can be handed an account number for. Mobile money, crypto and PayPal stay manual. |
| Currency **NGN** only | Bachs pays NGN bank accounts today (USDT rails exist but are not offered to members). |
| Request must be **`processing`** | `pending` has not been claimed by finance yet. `processing` means "this payout is being made"; it does **not** mean the money moved. |
| One provider at a time | The console never picks a provider per request, so support can always answer "who paid this?" — and the answer is stored on the request (`auto_provider`). |

## Settings

| Key | Shape | Meaning |
| --- | --- | --- |
| `withdrawals.auto_pay_enabled` | `true` / `false` | Turns the console's auto-pay actions off without removing the provider. Absent means **on**. |
| `withdrawals.auto_provider` | `"bachs"` | The active provider. Only providers with credentials are offered in the picker; a saved choice without keys falls back to the first configured provider, so a key rotation does not silently break the console. |

Both are seeded by `2026_12_10_000003_seed_withdrawal_auto_pay_settings.php` and
edited on the **Withdrawals** tab (`SystemSettingsSchema`). The provider key
itself is a secret and lives on **API keys & secrets** (`BACHS_API_KEY` →
`payment_gateways.bachs.secret_key`).

## Code map

| Piece | Where |
| --- | --- |
| Contract every driver implements | `app/Application/Withdrawals/AutoWithdrawalProvider.php` |
| Registry (active/selected/eligibility) | `app/Application/Withdrawals/WithdrawalProviders.php` (singleton in `AppServiceProvider`) |
| Bachs driver | `app/Application/Withdrawals/Providers/BachsPayoutProvider.php` |
| HTTP plumbing (bearer, `X-Account-Id`, idempotency, amounts, errors) | `app/Application/Payments/BachsApi.php` |
| What will be sent (bank code, account, payout amount) | `app/Application/Withdrawals/PayoutInstruction.php` |
| Attempt record | `app/Application/Withdrawals/AutoPayResult.php` |
| One payout | `app/Application/Actions/Moderation/AutoPayWithdrawal.php` |
| Post-release status pull | `app/Application/Actions/Moderation/RefreshWithdrawalPayoutStatus.php` |
| Cached payee ids | `app/Models/WithdrawalPayoutRecipient.php` |
| Provider list/config | `config/trustlens.php` → `withdrawal_providers` |

A driver answers five questions — `key`, `label`, `configured`, `refusal()`
(why this request cannot be paid, in words an operator can act on) and `pay()` —
plus `status()` for payouts already released. Adding another provider means a new
driver class, a `config/trustlens.php` entry and one line in
`AppServiceProvider`; the settings picker offers it as soon as its keys exist and
nothing else in the console changes.

## The Bachs flow

Bachs pays out from an account's **own** balance to that account holder's
verified destination ("a destination must belong to you"), so paying a member is
the Connect flow, not one call:

1. **Open a recipient account** for the member — `POST /v1/accounts` with
   `entity_type: individual` and `capabilities.payouts/transfers.requested`.
2. **Submit the account holder** — `POST /v1/accounts/{acct}` with
   `fields.persons` (representative). Required before money can move.
3. **Register the bank account** — `POST /v1/accounts/{acct}` with
   `fields.payout_destination`. NGN bank destinations auto-approve when the
   account resolves; otherwise they stay `pending_review`.
4. **Fund it** — `POST /v1/transfers` from the platform balance into the
   recipient account, for the payout **plus Bachs's fee**
   (`POST /v1/payouts/estimate` → `gross_from_amount`).
5. **Pay out** — `POST /v1/payouts` on the recipient account with
   `destination`, `amount` and `reference` (`WD-{request id}`).

Steps 1–3 are onboarding and run **once per member + bank account**; the ids are
cached in `withdrawal_payout_recipients` (`acct_…`, `pd_…`, status, last error).
Steps 4–5 run for every payout, each with its own idempotency key
(`withdrawal-{id}-funding`, `withdrawal-{id}`), so a retry cannot pay twice. A
retry also checks the recipient account's balance first and skips funding when it
already covers the payout.

**Payouts are asynchronous.** `POST /v1/payouts` answering `201` means the payout
was *accepted* (status `pending`/`processing`), not that the bank delivered the
money; Bachs reports `completed`/`failed` later. The console therefore stores the
provider reference as the request's `provider_reference` and marks it paid, and
**Payout status** in the drawer pulls the provider's latest answer.

## Why a row says it cannot be auto paid

Auto pay needs four things a request may simply not have: a bank transfer
method, NGN, an account number, and a **provider bank code**. The console shows
that reason on the row (under the status), in the button's tooltip, in the drawer
and in the batch bar, because a missing option with no explanation is
indistinguishable from a broken feature.

The bank code is resolved in this order:

1. `payout_details.bank_code` (the app copies it from the member's saved payout
   profile when it has one);
2. `payout_details.bank_id` → that `banks` row (`code`, then `institution_code`);
3. the bank's **name**, matched against the directory: exact, then the `tag`
   column (`gtbank`, `firstbank`, `uba` — what members type), then a
   spacing/punctuation-insensitive comparison (`GTBank` = `GT BANK`,
   `Guaranty Trust Bank Plc`);
4. the member's saved payout profile for that withdrawal method.

A name that matches two banks equally well resolves to **nothing** and says so:
paying the wrong bank is worse than asking an operator. Every unresolved case
names the bank and the screen that fixes it — **Admin → Banks** (`code` is the NIP
bank code; the directory is seeded from `database/data/bank-list.json`). If that
table is empty, the message says the directory is empty instead of blaming the
request.

## What a refusal looks like

A refusal never moves money and never closes the request:

* the provider's own words are stored in `failure_reason` (and
  `auto_pay_message`), truncated to the column width;
* `auto_pay_status` becomes `failed` (or `pending_review` when the provider is
  still reviewing the payee — not an error, just a wait);
* `auto_pay_attempts` and `auto_pay_attempted_at` record the try, so a retry is
  visible in the drawer and in `AuditLog`;
* the request **stays in `processing`**, so the operator can retry, fix the bank
  details, or pay/mark paid by hand.

Eligibility problems (wrong method, wrong currency, no bank code, bank code
missing on the `banks` row) are caught before the provider is called and reported
the same way, with `audit action = withdrawal.auto_pay_failed`.

Banks need a provider code: the payout details' `bank_code` if present, otherwise
`banks.code` for the bank named in the details. A member whose bank is not in the
`banks` table cannot be auto paid until the code is added — the message says so.

## Late failures

A payout released and then reported `failed` by the provider is **not** silently
unpaid: a `paid` request has already posted its ledger reservation, and reversing
that is a finance decision. The console records the failure
(`auto_pay_status = failed`, message kept) and audits
`withdrawal.payout_failed_after_payment`, which is the queue to reconcile.

## Bachs setup checklist

1. Save the secret key (`sk_…`) on **API keys & secrets**; `BACHS_API_KEY`
   still works for `config:cache` deployments.
2. Enable the **payouts** capability on the platform account. Until it is active
   Bachs answers `FORBIDDEN`, which the console surfaces verbatim.
3. Fund the platform balance — the funding transfer debits it, and Bachs charges
   its fee on top of the payout amount.
4. Keep the `banks` table current for NGN banks (`code` is the NIP bank code,
   the same list as `GET /v1/reference/banks?country=NG`).
5. Sandbox: set `BACHS_BASE_URL=https://sandbox-api.bachs.io/v1`. The first
   payout to a new recipient account may be held by Bachs for a one-time review;
   that shows up as `pending_review`, and the retry succeeds once it clears.
