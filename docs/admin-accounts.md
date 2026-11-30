# Admin accounts

`/admin/modules/admins` was a generic CRUD table that exposed the password
column, stored roles as free text in a dropdown, and let a super administrator
deactivate or delete the only account able to sign back in. Administrator
accounts now have their own page — card grid, filters, drawer editor, jQuery/AJAX
for every action — with guards that keep the console reachable.

| Page | Route | Legacy URL |
| --- | --- | --- |
| Admin accounts | `/admin/admins` | `/admin/modules/admins` → 302 |

`/admin/modules/admins/create` forwards to the page (the drawer handles
creation) and `/admin/modules/admins/{record}/edit` forwards with `?edit={id}`,
which opens that account straight in the drawer.

The page is **super administrator only**. `admin`, `content_admin`, `moderator`
and `finance` get a 403 on the page and on every endpoint; guests are redirected
to the console login. The sidebar link sits under *Workspace → Admin accounts*
and is only rendered for `super_admin`.

Custom JavaScript lives in `public/js/admin/admin-accounts.js`; the shared `opt-`
stylesheet comes from `resources/views/admin/partials/card-catalog-styles.blade.php`.

## JSON endpoints

```
GET    /admin/admins/data            rows, meta, stats, status_counts, filters, roles, me
GET    /admin/admins/{id}            one record for the editor
POST   /admin/admins                 create                (throttle 20/min)
PATCH  /admin/admins/{id}            update (role changes revoke tokens)
PATCH  /admin/admins/{id}/role        change the role only (super administrators)
POST   /admin/admins/{id}/toggle     activate / deactivate (throttle 20/min)
DELETE /admin/admins/{id}            delete, or 422 when the guards refuse
```

`…/data` accepts `q` (name or email), `status` (`all`/`active`/`inactive`),
`role` and `sort` (`newest`, `name`, `login`). Unknown values fall back to the
defaults.

A row carries `id, name, email, initials, role, role_label, role_tone, status,
status_label, status_tone, active, is_self, last_login, last_login_ago,
created_at, can_delete, can_deactivate`; the editor record adds the `roles` and
`statuses` maps so the drawer can build its selects. `me` is the signed-in
administrator's id, which is how the UI marks *You* and hides the actions that
the guards would reject anyway.

## Managing roles

Every card carries a role selector and an **Apply** button. Applying posts
`PATCH /admin/admins/{account}/role` with `{role}`:

* the role must be one of `AdminRole::values()` (`422` otherwise);
* the lockout guards run first — you cannot change your own role, and the last
  active super administrator cannot be demoted;
* the account's **API tokens are revoked** (the response says so), because the
  token kept its access after the role changed before this;
* an `admin_account.role_changed` audit row records the before/after role and
  how many tokens were revoked;
* picking the current role is a no-op — nothing is revoked, no audit row.

The drawer editor changes the role as part of a full edit and now also revokes
tokens when the role differs from the stored one.

The **Roles & permissions** button opens a read-only panel generated from
`config/admin_permissions.php`: a card per role (label, summary, how many
accounts hold it), the capability matrix and the module-screen matrix. The deep
link `?view=roles` opens it directly. The whole policy is documented in
[admin-roles.md](admin-roles.md).

## Roles and statuses

`super_admin`, `admin`, `content_admin`, `moderator` and `finance` are the five
values in `AdminAccountAdminController::ACCOUNT_ROLES`. Status is `active` or
`inactive`. New accounts default to the `admin` role and the `active` status in
the drawer. What each role may actually open and change — and where that is (and
is not) enforced — is mapped in [admin-roles.md](admin-roles.md).

Emails are lowercased and trimmed, and must be unique across `admins`.
Passwords are hashed by the model's `hashed` cast; the page never sends a
password back to the browser.

## Passwords and tokens

Passwords must be at least **14 characters**. On create the field is required;
on edit it is optional and blank means "leave it alone". Changing a password
deletes the account's Sanctum tokens, so the old password cannot be used by a
token issued earlier. Deactivating an account (through the switch or the edit
form) and deleting an account revoke tokens the same way.

Audit entries record that a password changed (`after_values.password =
"changed"`) and never the value itself.

## Lockout guards

Every mutating endpoint runs `guardLockout()` and answers **422** with a readable
message when a change would lock the installation out:

| Situation | Message |
| --- | --- |
| Demote or deactivate yourself | *You cannot remove your own super administrator access or deactivate yourself.* |
| Delete yourself | *You cannot delete the account you are signed in with.* |
| Remove the last active super administrator | *This is the last active super administrator. Promote another account first so the console stays reachable.* |

The third branch is the safety net for callers that are not the account being
edited — a stale session, a console command, a future bulk action. Through the
page it is unreachable, because the page refuses self-demotion first.

`can_delete` is `false` for your own row and `can_deactivate` is `false` for your
own row and for accounts that are already inactive, so the UI never offers an
action the server would reject.

## Auditing

All writes are audited as `admin_account.created|updated|toggled|deleted` with
`entity_type` `admin` and the acting administrator as `actor_admin_id`. Deletes
are audited before the row disappears; `audit_logs.actor_admin_id` and the other
`*_admin_id` columns are `nullOnDelete`, so the history of a deleted account
survives.

The module left the sidebar and the module picker
(`config('admin.modules.admins')` is gone) and was dropped from the
`content_admin`/`admin` role lists, which never allowed it anyway.

## Files

| Path | Role |
| --- | --- |
| `app/Features/Admin/Http/Controllers/Web/AdminAccountAdminController.php` | index + JSON endpoints, role/status maps, guards, token revocation, audit |
| `resources/views/admin/admin-accounts/index.blade.php` | hero, stats, toolbar, card grid, drawer, confirm modal, toast |
| `public/js/admin/admin-accounts.js` | jQuery layer: load/render, filters, drawer, password reveal, toggle, delete |
| `tests/Feature/AdminAccountsTest.php` | super-admin gate, legacy redirects, filters/sort, password rules, token revocation, guards, rate limit, audit |
