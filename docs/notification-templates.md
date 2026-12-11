# Notification templates

Every notification an action writes is delivered through a row in
`notification_templates`, keyed by `act`. The row supplies the email body, the
push (Firebase) body and the per-channel switches; the notification itself
supplies the shortcodes.

- **`email_body` is designed HTML.** Rows are built by
  `Database\Seeders\NotificationTemplateSeeder` from one shared card layout, so
  every email has the same heading, status chip, detail card, "what happens
  next" list and a promotional block with its own button. The header, platform
  prompt and footer come from the shared email layout (`EmailLayout`), so a body
  only ever describes the event.
- **`firebase_body` is plain text.** It is what the push notification shows —
  one or two full sentences with the same facts, never markup.
- **`subject`** is rendered like the body and may use the same shortcodes.

The seeder inserts missing rows only (`insertOrIgnore`), so a template an
administrator has edited is never overwritten; `email_status`,
`firebase_status` and `sms_status` belong to the console.

## Shortcodes

Always available on every notification:

| Shortcode | Value |
| --- | --- |
| `{{fullname}}` | recipient's full name (or `there`) |
| `{{username}}`, `{{email}}` | recipient's username and email address |
| `{{title}}` | the notification title |
| `{{message}}` | the notification body, i.e. the human sentence the action wrote |
| `{{body}}` | same as `{{message}}` |
| `{{site_name}}`, `{{site_url}}` | platform name and URL from config |

Anything else must be a key in the notification's `data` array — an unknown
shortcode renders as an empty string, which shows up as a blank row. The table
below lists the keys each action attaches. `{{site_url}}` is also the only URL
form a seeded body should use: the sanitiser keeps a link written as a bare
token and validates the substituted URL when the mail is rendered.

## The event catalogue

| `act` | Written by | Recipient | Extra shortcodes |
| --- | --- | --- | --- |
| `welcome` | `NotifyNewRegistration` (registration, social first login) | the new member | `referral_code` |
| `referral_signup` | `NotifyNewRegistration` | the member whose code was used | `referred_name`, `referred_username`, `joined_at`, `referral_code` |
| `review_submitted` | `SubmitReview` | reviewer | `app_name`, `app_id`, `status`, `review_submission_id` |
| `review_decision` | `DecideReviewSubmission` | reviewer | `app_name`, `status`, `reason`, `decided_at`, `review_submission_id` |
| `ad_share_submitted` | `SubmitAdShareEvidence` | sharer | `ad_title`, `channel`, `status`, `ad_id`, `ad_share_event_id`, `ad_share_task_id` |
| `ad_share_decision` | `DecideAdShare` | sharer | `ad_title`, `status`, `reason`, `decided_at`, `ad_id`, `ad_share_event_id` |
| `subscription_activated` | `ActivateSubscription` | subscriber | `plan_name`, `ends_at`, `group_key`, `subscription_plan_id`, `user_subscription_id` |
| `withdrawal_requested` | `RequestWithdrawal` | member | `amount`, `amount_minor`, `currency`, `reference`, `wallet`, `wallet_type`, `status`, `withdrawal_id` |
| `withdrawal_decision` | `SettleWithdrawal` | member | `amount`, `amount_minor`, `currency`, `reference`, `wallet`, `wallet_type`, `reason`, `processed_at`, `status`, `withdrawal_id` |
| `manual_deposit_submitted` | `SubmitManualDeposit` | member | `amount`, `amount_minor`, `currency`, `reference`, `status`, `manual_deposit_id`, `payment_intent_id` |
| `manual_deposit_decision` | `DecideManualDeposit` | member | `amount`, `amount_minor`, `currency`, `reference`, `reason`, `status`, `manual_deposit_id` |
| `topup_completed` | `ProcessGatewayWebhook` | member | `amount`, `amount_minor`, `currency`, `reference`, `status`, `payment_intent_id` |
| `payment_verified` / `payment_rejected` | `SettleGatewayPaymentManually` | member | `amount`, `amount_minor`, `currency`, `reference`, `provider`, `status`, `note`, `payment_intent_id` |
| `support_ticket_reply` | API and admin support consoles | ticket owner | `ticket_number`, `ticket_subject`, `reply`, `support_ticket_id` |
| `campaign_decision` | `DecideCampaignOrder` | advertiser | `campaign_name`, `platform`, `status`, `campaign_order_id`, `refund_minor`, `retained_service_fee_minor`, `currency` |
| `admin_message` | admin user console | any member | `sent_by_admin_id` |
| `package_addon_trial_credit` | `GrantPackageAddonTrialCredit` | package member | `package_addon_name`, `credit_label`, `trial_days`, `credit_currency`, `credit_minor` |
| `package_addon_trial_started` | `RedeemPackageAddonTrialCredit` | package member | `package_addon_name`, `trial_days`, `ends_on`, `ends_at` |
| `package_addon_trial_ending` / `_ended` | `app:notify-package-addon-trials` | package member | `package_addon_name`, `ends_on`, `ends_at`, `is_trial` |
| `password_reset` | `NotificationTemplateService::sendPasswordReset` | account owner | `code`, `expires_in_minutes` |

## Design rules for a body

The template sanitiser keeps a fixed set of tags (`table`, `tr`, `td`, `p`,
`div`, `ul`, `li`, `a`, `h2`, …) and inline declarations (`color`,
`background-color`, `padding`, `border`, `border-radius`, `font-size`,
`font-weight`, `line-height`, `margin`, `text-align`, `text-decoration`,
`width`, `vertical-align`). Everything else — scripts, classes, external
stylesheets, `url(...)`, event handlers — is removed on save **and** again on
render, so keep bodies table-based with inline styles.

The palette follows the workspace tokens:

| Use | Colour |
| --- | --- |
| Headings, amounts | `#0b3d2c` |
| Body text | `#132d23` / `#4b5f55` |
| Muted labels | `#7b8c83` |
| Green (active, paid, approved) | `#08734f` on `#e7f5ee` |
| Accent button | `#21a976` |
| Gold (waiting) | `#8a5a00` on `#fdf4e3` |
| Red (needs action) | `#b42318` on `#fdeceb` |
| Card tint / border | `#f4faf6` / `#dce6df` |

Each body ends with one promotional block whose button links to
`{{site_url}}`. Because it is a static template, a block must not promise
something that only applies to one outcome — write approvals and rejections
inside the note (that is what `{{message}}` carries) and keep the detail card to
facts that are true for the event either way. `password_reset` carries no
promotional block: it is a security mail.

## Adding or changing an event

1. Write the notification from the action (`Notification::query()->firstOrCreate`
   with a stable `notification_key`) and put every fact the copy needs into
   `data`.
2. Add the row to `NotificationTemplateSeeder` — subject, designed
   `email_body`, plain-text `firebase_body`. Shortcodes are derived from the
   bodies, so nothing else needs registering.
3. If the row must also reach databases that already ran the seeder, add a
   guarded migration like
   `2026_12_11_090000_refresh_notification_template_bodies.php`: it only touches
   rows whose `email_body` still holds the shipped plain text, leaving edited
   templates and channel switches alone.
4. Add the shortcodes to the table above and extend
   `tests/Feature/NotificationTemplateBodiesTest.php`.
