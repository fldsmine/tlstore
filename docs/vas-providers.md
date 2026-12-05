# VAS providers (VTpass and VTU.ng)

The app sells airtime, data bundles, cable TV, electricity and education pins
("VAS"). Two upstreams can fulfil those purchases:

| Provider | Key | Credentials (`.env`) | Docs |
| --- | --- | --- | --- |
| VTpass | `vtpass` | `VTPASS_API_KEY`, `VTPASS_PUBLIC_KEY`, `VTPASS_SECRET_KEY`, `VTPASS_WEBHOOK_SECRET`, `VTPASS_BASE_URL`, `VTPASS_TIMEOUT` | https://vtpass.com/documentation |
| VTU.ng | `vtu_ng` | `VTU_NG_API_KEY`, `VTU_NG_WEBHOOK_SECRET`, `VTU_NG_BASE_URL`, `VTU_NG_TIMEOUT`, `VTU_NG_PLAN_FIELD` | https://developer.vtu.ng/docs |

## Choosing the active provider

1. Save the keys under **Settings → API keys & secrets → Value-added services**.
   `VTU_NG_BASE_URL` must match the key: `vtu_sk_test_…` only works against
   `https://sandbox.vtu.ng/v1`, `vtu_sk_live_…` against `https://api.vtu.ng/v1`.
   The keys need the `bills:read` (catalog + verification) and `bills:write`
   (purchases) scopes, plus VTU.ng KYC Tier 2 and an active Agent Tier.
2. Open **Settings → VAS → Active provider** (`vas.provider`). Only providers
   whose required keys are present are listed, so a half-configured upstream can
   never take a customer's money. With no provider configured the field is read
   only and says so.
3. `POST /api/v1/vas/purchases` and the app's VAS screens route to that provider
   immediately. There is no per-user or per-service override.

`GET /api/v1/vas/catalog` reports `provider`, `provider_label`,
`provider_ready` and the selectable `available_providers`, and it hides billers the active
provider does not sell (for example Smile and Spectranet data are VTpass-only, so
VTU.ng installations see MTN/Glo/Airtel/9mobile data only).

If the saved provider loses its credentials later, traffic falls back to the
first configured provider instead of turning the VAS store off. Pending orders
are never re-routed: `vtu_orders.provider` pins the upstream that accepted them
and reconciliation always goes back through that same driver.

## How the two APIs differ (and where the code hides it)

| Concern | VTpass | VTU.ng |
| --- | --- | --- |
| Transport | form post, `api-key`/`secret-key`/`public-key` headers | JSON, `Authorization: Bearer <secret key>`, `/v1` prefix |
| Purchase | `POST api/pay` with `request_id`, `serviceID`, `billersCode`, `variation_code` | `POST /v1/bills/{airtime,data,electricity,cable-tv,education}` with `network`/`provider`, `phone`, `amount`, plan code |
| Idempotency | none; reconcile with `request_id` | mandatory `Idempotency-Key` header (UUID v4); reconcile with `GET /v1/transactions/{key}?type=bill_payment` |
| Plans | `GET api/service-variations?serviceID=` | `GET /v1/bills/data-plans`, `/cable-packages`, `/education-plans` |
| Verification | `POST api/merchant-verify` | `POST /v1/bills/electricity/verify-meter`, `/cable-tv/verify-smartcard`, `/education/verify-jamb` |
| Statuses | `000` delivered, `016` failed, `040` reversed | `completed`, `processing`, `pending`, `refunded`, `failed`, `cancelled` |
| Webhook | `X-Webhook-Secret` header | `X-VTU-Signature-256: sha256=<hmac of raw body>` |
| Amounts | major units in payloads | major units in payloads and responses |

Layout:

- `app/Features/Vas/Infrastructure/Providers/VasProvider.php` — the contract
  (`key`, `label`, `configured`, `providerId`, `plans`, `verify`, `purchase`,
  `requery`). Add a third upstream by implementing it and registering it in
  `AppServiceProvider`.
- `VtpassProvider` / `VtuNgProvider` — catalogue-id mapping, payload translation
  and status normalisation. All request shapes live in one `payload()` method
  per provider.
- `VtuNgClient` / `VtpassClient` — HTTP only. `VtuNgProvider::PROVIDER_IDS`
  maps the app's catalogue ids (`mtn-data`, `etisalat-data`, `dstv`,
  `ikeja-electric`, …) to VTU.ng slugs (`mtn`, `9mobile`, …); unmapped ids are
  reported as unsupported and hidden from the catalogue.
- `App\Features\Vas\Application\VasProviderRegistry` — resolves the configured
  providers and the active one from the `vas.provider` system setting.

## Reconciliation

1. Every order stores `meta.provider_request_key` (a UUID). VTU.ng uses it as the
   purchase `Idempotency-Key`; VTpass ignores it and reconciles by `request_id`.
2. `vas:reconcile-pending` dispatches `ReconcileVasOrderJob` for pending orders
   whose provider is currently configured, and the job asks that provider for the
   authoritative status before any wallet or status change (`SettleVasOrder`).
3. VTU.ng answers: `completed` → delivered (debit posted), `processing`/`pending`
   → unchanged, `refunded` → reversed (reserved debit released), `failed`/
   `cancelled` → failed. A `404` on the transaction lookup means the write never
   landed; it is treated as *still pending*, never as a failure, because releasing
   a reservation while a purchase is in flight would double-spend the wallet.
4. A `4xx` on the purchase itself (`422 validation_failed`,
   `403 kyc_tier_insufficient`, `422 insufficient_funds`, …) created no
   transaction, so the order fails and the reserved funds are released at once.
   `409 idempotency_request_in_progress` and `429 rate_limit_exceeded` stay
   pending.

## Webhooks

- VTpass: `POST {APP_URL}/api/v1/webhooks/vtpass`, shared secret in
  `X-Webhook-Secret`.
- VTU.ng: `POST {APP_URL}/api/v1/webhooks/vtu-ng`, HMAC-SHA256 of the raw body
  in `X-VTU-Signature-256` (`sha256=<digest>`), configured on the Developer tab
  of the VTU.ng profile (up to three endpoints, sandbox endpoints fire only for
  sandbox traffic). Secret: `VTU_NG_WEBHOOK_SECRET`.

Both controllers treat the payload as a lookup hint only and re-query the
provider before touching an order.

## Field names worth a one-time check

`sandbox.vtu.ng` is fully simulated, so the first sandbox purchase is the
cheapest way to confirm the request shapes below against the account's copy of
the reference (the interactive schemas on developer.vtu.ng are client-rendered
and were not machine-readable when this was written):

| Service | Endpoint | Body sent |
| --- | --- | --- |
| Airtime | `POST /v1/bills/airtime` | `network`, `phone`, `amount` (the shape shown on vtu.ng) |
| Data | `POST /v1/bills/data` | `network`, `phone`, `<VTU_NG_PLAN_FIELD>` (plan code from `/v1/bills/data-plans`) |
| Cable TV | `POST /v1/bills/cable-tv` | `provider`, `smartcard_number`, `<VTU_NG_PLAN_FIELD>`, `subscription_type` |
| Electricity | `POST /v1/bills/electricity` | `provider`, `meter_number`, `meter_type`, `amount` |
| Education | `POST /v1/bills/education` | `provider`, `profile_id`, `phone`, `<VTU_NG_PLAN_FIELD>` |

Everything is built in one method per provider
(`VtuNgProvider::payload()` / `VtpassProvider::payload()`), and the plan-code
field name is configurable, so a rename is a two-line change rather than a
refactor. Verification endpoints: `verify-meter` (`provider`,
`meter_number`, `meter_type`), `verify-smartcard` (`provider`,
`smartcard_number`), `verify-jamb` (`provider`, `profile_id`).

Sandbox plan codes come back with a `sbx_` prefix; live codes will not match the
sandbox rows, which is expected.

## Environment notes

- VTU.ng sandbox: fixed ₦1,000,000 wallet, 10 requests/minute, transactions are
  not persisted (a transaction lookup there always returns `404`), and outcomes
  are driven by the last four digits of the customer identifier (`0000` →
  refunded, `9999` → stuck processing, anything else → completed). Published
  test ids: phone `09012341234`, meter `12345671234`, smartcard `10001234`,
  JAMB profile `12341234`.
- Live keys require VTU.ng KYC Tier 2 and an Agent Tier; a `403
  kyc_tier_insufficient` / `agent_tier_required` on purchase means the account,
  not the code, needs attention.
- `VTU_NG_PLAN_FIELD` (default `variation_code`) is the request field that
  carries the data/TV/education plan code. It exists so a field rename on
  VTU.ng's side is an `.env` change rather than a deploy.
