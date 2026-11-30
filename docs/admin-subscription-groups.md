# Subscription groups workspace

`/admin/subscription-groups` is the group manager **and** the overview report
for the package catalog. It replaced the generic
`/admin/modules/subscription-groups` CRUD screen, whose module key is no longer
in `config/admin.php` or `config/admin_permissions.php`. Plans themselves stay
in the subscription-plans console, which still references a group by
`subscription_group_id`.

## What the page shows

Four report tiles:

| Tile | Meaning |
| --- | --- |
| Groups | total groups, with the number that are active |
| Plans | total plans, with the number that are active |
| Active members | `user_subscriptions` with `status = active` |
| Monthly value | active subscriptions normalised to a month, per currency |

Below them, one card per group: name, key, status, display order, description,
plans/active-plans counts, member count, price range and monthly value, plus the
plan list (price, interval, special/off badges).

Weekly plans are normalised with `× 52 / 12` and quarterly plans with `÷ 3`, so
the monthly figure is comparable across billing intervals. Amounts stay per
currency — nothing is converted.

## Create, edit, toggle, delete

* `POST /admin/subscription-groups` — `group_key` (lowercase, digits, `-`, `_`,
  max 32, unique), `name` (max 80), `description`, `sort_order`, `is_active`.
  The key is lowercased before validation, so `VIP` and `vip` cannot coexist.
* `PATCH /admin/subscription-groups/{group}` — same fields; the key stays
  unique against every other group.
* `POST /admin/subscription-groups/{group}/toggle` — flips activation.
* `DELETE /admin/subscription-groups/{group}` — only for empty groups. A group
  that still has plans returns **409** ("This group still has N plan(s)…"), the
  same guard the other workspaces use, so plans are never orphaned by accident.

Validation errors come back as **422** with `errors` and the first message in
`message`; the dialog keeps the entered values so the operator can fix them.

## Roles

The page is part of the `content` area: `super_admin`, `admin` and
`content_admin`. `moderator` and `finance` receive **403** on the page and on
every JSON endpoint. The route uses `admin.role:content` and the controller
re-checks `AdminPermissions::allows()`.

## Files

| Path | Role |
| --- | --- |
| `app/Features/Admin/Http/Controllers/Web/SubscriptionGroupAdminController.php` | report data, CRUD, member and monthly-value queries |
| `resources/views/admin/subscription-groups/index.blade.php` | shell, stats, filters, card grid, form and confirm dialogs |
| `public/js/admin/subscription-groups.js` | grid, filters, create/edit form, toggle, delete |
| `tests/Feature/AdminModerationQueuesTest.php` | module retirement, role gate, report maths, CRUD, delete guard |

## Endpoints

| Method | Path | Returns |
| --- | --- | --- |
| GET | `/admin/subscription-groups` | the page |
| GET | `/admin/subscription-groups/data` | rows, stats, counts, filters (no pagination — group counts are small) |
| GET | `/admin/subscription-groups/{group}` | one record with its plans |
| POST | `/admin/subscription-groups` | **201** `{message, record, stats}` |
| PATCH | `/admin/subscription-groups/{group}` | `{message, record, stats}` |
| POST | `/admin/subscription-groups/{group}/toggle` | `{message, record, stats}` |
| DELETE | `/admin/subscription-groups/{group}` | `{message, stats}` or **409** |

Legacy URLs forward with a 302: `/admin/modules/subscription-groups`,
`…/create` and `…/{record}/edit` (the edit redirect passes `?edit={id}`, which
the page opens in its form dialog).
