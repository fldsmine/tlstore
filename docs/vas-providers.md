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
provider does not sell (for example Spectranet data and Showmax are VTpass-only, so a
VTU.ng installation shows MTN/Glo/Airtel/9mobile/Smile data and DStv/GOtv/StarTimes TV).
The catalogue speaks its own ids (`9mobile`, `etisalat-data`, `ikeja-electric`,
`waec-registration`); each provider maps them to whatever the upstream calls them.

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
  `ikeja-electric`, …) to VTU.ng slugs (`mtn`, `t2mobile`, `ikedc`, …); unmapped
  ids are reported as unsupported and hidden from the catalogue.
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

## VTU.ng request contract

These are the shapes the API reference documents and the shapes this code sends.
A live key answers a wrong field name with a 422 that names the field, which is
how the `disco_slug` bug surfaced — **Verify Recipient** on the electricity
screen failed with *"The disco slug field is required"* because the request sent
`provider`.

| Service | Endpoint | Body sent |
| --- | --- | --- |
| Airtime | `POST /v1/bills/airtime` | `network` (`mtn,glo,airtel,t2mobile`), `phone`, `amount` |
| Data | `POST /v1/bills/data` | `network`, `phone`, `<VTU_NG_PLAN_FIELD>` (code from `/v1/bills/data-plans`); no `amount` |
| Cable TV | `POST /v1/bills/cable-tv` | `provider` (`dstv,gotv,startimes`), `smartcard_number`, `<VTU_NG_PLAN_FIELD>`, `subscription_type` (`renew|change`), `amount`, `quantity` (1–3) |
| Electricity | `POST /v1/bills/electricity` | **`disco_slug`**, `meter_number`, `meter_type` (`prepaid|postpaid`), `amount` |
| Education | `POST /v1/bills/education` | `provider` (`waec|jamb`), `service_type` (`result_checker|registration|jamb`), `<VTU_NG_PLAN_FIELD>`, `amount`, and `profile_id` for JAMB / `phone` for WAEC |

Verification bodies (nothing is charged for these):

| Service | Endpoint | Body sent |
| --- | --- | --- |
| Electricity | `POST /v1/bills/electricity/verify-meter` | **`disco_slug`**, `meter_number`, `meter_type` |
| Cable TV | `POST /v1/bills/cable-tv/verify-smartcard` | `provider`, `smartcard_number` |
| Education (JAMB) | `POST /v1/bills/education/verify-jamb` | `profile_id`, `variation_code` (the JAMB item being bought), `provider` |

A successful purchase answers `{"message": …, "transaction": {…}}`, and what the
member paid for is *inside* it: a prepaid meter's token in
`transaction.metadata.electricity_token` (with `electricity_units`), and exam
PINs in `transaction.education_exam_pins.pins[]` (`{serial, pin}`). Both are
lifted into the order's `token` field by `VtuNgClient::fulfilmentToken()`, so the
purchase receipt shows the token / PINs instead of an empty box.

Plan lists: `GET /v1/bills/data-plans?network=…`,
`GET /v1/bills/cable-packages?provider=…`,
`GET /v1/bills/education-plans?provider=…&service_type=…`. A successful
verification answers `{"message": …, "verification": {"customer_name": …}}`, which
is where the app reads the account name from.

### Slugs the catalogue must map

`VtuNgProvider::PROVIDER_IDS` is the single place these live; the app never sees
them.

| Catalogue id | VTU.ng slug |
| --- | --- |
| `9mobile` (airtime), `etisalat-data` | `t2mobile` |
| `smile-direct` | `smile` |
| `ikeja-electric` | `ikedc` |
| `eko-electric` | `ekedc` |
| `abuja-electric` | `aedc` |
| `kano-electric` | `kedco` |
| `kaduna-electric` | `kaedco` |
| `portharcourt-electric` | `phed` |
| `jos-electric` | `jed` |
| `ibadan-electric` | `ibedc` |
| `enugu-electric` | `eedc` |
| `benin-electric` | `bedc` |
| `waec` / `waec-registration` | `waec` (+ `service_type` `result_checker` / `registration`) |
| `jamb` | `jamb` (+ `service_type` `jamb`) |

Showmax, Spectranet and any other biller missing from the map are hidden from the
catalogue while VTU.ng is active rather than sent as a request that cannot work.

## Checking a live configuration

`php artisan vas:check` walks every visible biller of every service against the
active provider and prints a table. It only calls read-only endpoints (plan lists
and recipient verification), so it is safe on production and moves no money:

```bash
php artisan vas:check                                   # plan lists only
php artisan vas:check --service=electricity --meter=12345671234
php artisan vas:check --meter=12345671234 --smartcard=10001234 --profile=12341234
```

Verification needs a real meter / smartcard / JAMB profile, so those checks are
opt-in and reported as `SKIP` until the matching option is passed. Airtime has no
read-only endpoint; it is proven by a real top-up. The command exits non-zero if
any check fails, which makes it usable from a deploy script.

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
- Sandbox plan codes come back with an `sbx_` prefix, so codes cached from a
  sandbox key will not match live rows — expected after swapping the key.
- Rejections reach the member verbatim: a 422's `error.message`, or the first
  entry of its `errors` map, is what the app shows under the field. "The disco
  slug field is required" on the electricity screen is therefore an upstream
  contract complaint, not a client bug.
