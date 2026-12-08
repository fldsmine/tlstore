# Package add-on free trials

A member who joins a subscription plan that carries a **package add-on** gets one
free trial of that add-on: a fixed number of days of proxy access, worth the
add-on's discounted price pro-rated to the trial, and nothing more.

The trial is not a discount code and not wallet money. It is a **voucher** that
can be redeemed once, for that one add-on, ever.

```
plan activates ──▶ voucher granted ──▶ member redeems it ──▶ trial runs N days
                        │                                          │
                        │  (2 days out: "ends soon" notice) ────────┤
                        │                                          ▼
                        └──────────── only once per add-on ──▶ trial ends
                                                                  │
                                              "buy or renew" notice from the
                                              scheduler + the review gate
```

## Where it lives

| Piece | Path |
| --- | --- |
| Voucher row | `user_package_addon_credits` (`App\Models\UserPackageAddonCredit`) |
| Trial entitlement | `user_package_addons` with `is_trial = true` |
| Trial arithmetic | `App\Application\Support\PackageAddonTrial` |
| Grant | `GrantPackageAddonTrialCredit`, called by `ActivateSubscription` |
| Redeem | `RedeemPackageAddonTrialCredit` → `POST /api/v1/package-addons/{addon}/trial` |
| Purchase clears the voucher | `ActivatePackageAddon` |
| Notices | `NotifyPackageAddonTrials` (`app:notify-package-addon-trials`) |
| App prompt | `ProxyAddonsDialog` + `ProxyPromptPlan.trial*` in `review/lib/widgets/proxy_prompt_dialog.dart` |

## The rules

1. **One per member per add-on, forever.** The unique index
   `user_package_addon_credit_once` on `(user_id, package_addon_id)` is the rule
   itself; renewing, re-subscribing or upgrading never creates a second voucher.
2. **Only while the plan is active.** Redeeming calls the same eligibility check
   as buying (`PurchasePackageAddon::assertEligible`), so a lapsed package cannot
   spend a voucher it earned. The voucher survives the lapse: renew and it is
   still there (if it was never used).
3. **Not spendable.** It cannot pay part of a purchase, be transferred, or be
   converted to wallet funds. Its `amount_minor` is only what the trial is worth.
4. **Buying clears it.** A direct purchase of the add-on marks an untouched
   voucher `cleared`. A voucher that was already redeemed stays `used` — buying
   afterwards just starts a paid term after the trial ends.
5. **No second entitlement.** If the add-on is already active when the member
   taps the trial button, the request is refused instead of stacking a second
   trial (a repeated tap on the *same* voucher returns the trial it created).
6. **No retroactive grants.** Only activations from this release onward hand out
   vouchers; existing subscribers are not back-filled.

## Trial length and what it is worth

`package_addons.trial_days` is the configured length; `0` means the add-on offers
no trial (the pre-existing behaviour). The value is capped at one paid term.

The credit is derived, never configured:

```
credit = round(discounted payable price ÷ term days × trial days)   // minor units
```

clamped to `[1, payable]`. Term days come from the billing interval
(`weekly` 7, `monthly` 30, `quarterly` 90, `yearly` 365) × `duration_count`.

The shipped add-ons (monthly, 30-day term):

| Add-on | Price | Discount | Payable | Trial | Credit |
| --- | --- | --- | --- | --- | --- |
| Playstore | 750 | 2% | 735 | 7 days | **172** ($1.72) |
| Galaxy | 850 | 5% | 808 | 10 days | **269** ($2.69) |
| Apple | 1150 | 10% | 1035 | 10 days | **345** ($3.45) |

`trial_days` is copied onto the voucher at grant time, so editing the add-on
later cannot change a voucher that already exists. Both seeded values are
back-filled by the migration (`playstore` 7, `galaxy` 10, `apple` 10) for
installations that already carry those rows.

## API

### `POST /api/v1/package-addons/{addon}/trial`

Redeems the member's voucher. No money moves and no payment intent is written:
the response is a normal entitlement, shaped exactly like a purchase so clients
can treat them the same.

```json
{
  "data": { "id": 91, "package_addon_id": 3, "is_trial": true, "status": "active",
            "starts_at": "2026-12-07T09:00:00Z", "ends_at": "2026-12-17T09:00:00Z",
            "addon": { "...": "..." }, "plan": { "...": "..." } },
  "message": "Free trial started. It runs until 2026-12-17; buy or renew the add-on after that to keep reviewing."
}
```

`201` on success. `422` (on the `trial` field) when there is nothing to redeem:

| Case | Message |
| --- | --- |
| already used | already been used — buy or renew to keep going |
| cleared by a purchase | cleared when the add-on was purchased |
| nothing granted | granted once when you join its package |
| an entitlement is already live | already active on your account |

A repeated tap on the same voucher returns the entitlement it already created
(`201`) instead of an error, so a retried request is harmless.

### The `trial` payload

Attached to every add-on the member can act on: `GET /package-addons` (one per
active package) and `GET /review-tasks/{task}/addon-check` (the prompt shown
before a review is submitted).

```json
"trial": {
  "offered": true, "days": 7, "credit_minor": 172, "credit_currency": "USD",
  "credit_minor_units": 2, "credit_label": "1.72 USD",
  "available": true, "status": "available",
  "granted_at": "2026-12-07T08:58:00Z", "used_at": null, "entitlement": null
}
```

`available` is what the app keys its “start free trial” button on. `status` says
why it is not available (`used`, `cleared`) so the UI can explain itself.

## Notices

| Moment | Type | When |
| --- | --- | --- |
| Voucher granted | `package_addon_trial_credit` | `ActivateSubscription`, once per voucher |
| Trial started | `package_addon_trial_started` | `RedeemPackageAddonTrialCredit` |
| Ends in 2 days | `package_addon_trial_ending` | `app:notify-package-addon-trials --notice-days=2` |
| Ended | `package_addon_trial_ended` | same command; also closes the row (`status = expired`) |

Every notice is created with `firstOrCreate` on a key that carries the row id
(`package-addon-trial-ending-{entitlement}`, …), so an hourly schedule never
repeats itself. All four fall under the **payments** notification preference
category, which members can mute.

The command runs hourly in `routes/console.php`. `--notice-days` and `--limit`
are for testing; the production cadence is unchanged.

## After the trial

Nothing new blocks the member: the existing rule already does. The review
submission prompt says the proxy is inactive and offers the paid add-on, and any
review submitted without an active add-on is still auto-rejected. The trial only
changes the wording of that rejection — when the last entitlement was a trial
that has lapsed, `AutoApproveAppReviews` says so:

> Your free Playstore proxy trial ended on 2026-12-17 and no active add-on was
> found. Buy or renew the proxy to have your reviews approved.

## Admin

The add-on console (`/admin/console/package-addons`) has a **Free trial (days)**
field next to the price fields, and each card shows the trial length and how many
vouchers have been issued. Setting it to `0` withdraws the offer for new
activations; vouchers that already exist keep the length frozen at their grant.

## Known gap

Add-on `features` are still a static JSON blob — the platform does not provision
real proxy credentials (`docs/incomplete-implementations.md`). A trial therefore
grants the entitlement, the review-gate access and the app’s trial cards, but not
a working proxy connection. That is the same gap a paid add-on has today; the
trial does not widen it.

## Checking it

```bash
php artisan migrate
php artisan test --filter=PackageAddonTrial
php artisan app:notify-package-addon-trials --notice-days=2   # dry read of the two passes
```
