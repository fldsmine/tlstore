# Admin confirmation dialog

Every confirmation in the admin backend goes through one component:
`public/js/admin/dialogs.js` (`window.TLDialog`). It is loaded by
`resources/views/admin/layout.blade.php` before `@stack('scripts')`, so it is
available on every page — including the ones that do not load jQuery — and its
styles live in the layout's inline `<style>` block (`.tl-dialog*`).

Native `window.confirm()` and inline `onsubmit="return confirm(…)"` are gone:
they cannot be styled, cannot carry an input, and read differently on every
platform.

## Declarative use (forms and links)

```blade
<form method="POST" action="…" data-uw-action
      data-confirm="Sign this user out on every device?"
      data-confirm-title="Revoke sessions"
      data-confirm-label="Revoke sessions"
      data-confirm-tone="danger">
```

| Attribute | Meaning |
| --- | --- |
| `data-confirm` | the dialog's message (presence of the attribute is what triggers the dialog) |
| `data-confirm-title` | heading, defaults to “Please confirm” |
| `data-confirm-detail` | optional smaller second paragraph |
| `data-confirm-label` | the confirming button's label, defaults to “Confirm” |
| `data-confirm-cancel` | the cancel button's label, defaults to “Cancel” |
| `data-confirm-tone` | `danger` paints the confirming button red (`alertdialog` role), anything else is the primary button |
| `data-confirm-password` | asks for a new password **and** its confirmation before submitting |

The listener runs in the document's capture phase, so the page's own submit
handler (jQuery delegation, plain `addEventListener`) stays silent until the
admin answers. On confirm the collected values are appended to the form as
hidden inputs, the form is resubmitted once, and those hidden inputs are then
scrubbed — a password never sits in the DOM after it was sent. Links
(`<a data-confirm>`) are asked about the same way and follow only on confirm.

## Programmatic use

```js
TLDialog.confirm('Delete this record?').then(function (ok) {
    if (!ok) return;
    // …
});

TLDialog.confirm({
    title: 'Delete record',
    message: 'Delete “' + title + '”? This cannot be undone.',
    confirmLabel: 'Delete record',
    tone: 'danger'
}).then(…);

TLDialog.open({
    title: 'Insert link',
    message: 'Where should the selected text point?',
    confirmLabel: 'Insert link',
    fields: [{ name: 'url', label: 'Link URL', required: true }]
}).then(function (values) {   // null when cancelled
    document.execCommand('createLink', false, values.url);
});
```

Dialog options beyond the confirm text: `content` (a DOM node appended to the
body, as the proof viewer does), `wide: true` (up to ~1080px, for attachments)
and `confirmLabel: null` (informational dialogs — only Cancel/Close is drawn).

`fields[]` supports `type` (`text` or `password`), `label`, `help`,
`placeholder`, `autocomplete`, `required`, `minLength` and `match` (name of
another field the value must equal) plus `matchMessage`. Validation happens in
the dialog: required/minLength/mismatch messages are printed under the field,
the field is marked `.is-invalid`, and the dialog stays open. `TLDialog.passwordFields()`
returns the two-field password set used by `data-confirm-password`.

Keyboard: focus moves to the first field (or the confirm button), Tab cycles
inside the dialog, Escape cancels, and focus returns to the element that opened
it. Clicking the backdrop cancels; only one dialog is ever open (opening a
second resolves the first as cancelled).

### Rich console choices

The status dialog in `public/js/admin/consoles.js` is driven entirely by the
card's `status` object, so a console can reshape it without touching the JS:

| Key | Meaning |
| --- | --- |
| `options[]` | the choices; an empty list turns the chip into a static label (a decided verdict, for instance) |
| `dialog.title` / `dialog.message` / `dialog.detail` / `dialog.confirm` / `dialog.cancel` | the dialog's own words |
| `prompt` | adds a note box (`label`, `placeholder`, `max`, `required`); a non-empty note is posted as `reason` |

```php
'status' => [
    'key' => 'decision',
    'label' => 'Decision',
    'value' => $submission->status,
    'value_label' => $submission->statusLabel(),
    'tone' => $submission->statusTone(),
    'options' => [ /* approve, reject */ ],
    'dialog' => ['title' => 'Decide this proof', 'confirm' => 'Save decision'],
    'prompt' => ['label' => 'Note to the member', 'name' => 'reason', 'max' => 190],
],
```

## Proof preview (`TLProof`)

`public/js/admin/proof-preview.js` builds on the dialog: any element carrying
`data-proof-url` (plus optional `data-proof-download`, `data-proof-type`,
`data-proof-label`, `data-proof-meta`) opens the upload in a wide dialog with
zoom, *Save image* and *Open in new tab* — no new window, no forced download.
Proof routes stream **inline** and only answer `Content-Disposition: attachment`
for `?download=1`, which is exactly the Save button. Non-images and images that
fail to load fall back to a message with the same two actions.

```blade
<button type="button" data-proof-url="{{ route('admin.deposits.proof', $d) }}"
        data-proof-download="{{ route('admin.deposits.proof', ['deposit' => $d, 'download' => 1]) }}"
        data-proof-type="image" data-proof-label="Payment proof">Payment proof</button>
```

While a dialog is open it also swallows Escape, so the moderation drawer behind
it does not close at the same time.

## Where it is used

- Users workspace: ban, reset password (`data-confirm-password`), revoke
  sessions, soft delete, revoke device, panel-level “revoke every session”.
- Module consoles, catalog and admin-account drawers: delete a record.
- Legacy `/admin/modules/{module}` index: remove a record.
- Review templates: publish a version.
- Notifications editor: insert-link prompt (was `window.prompt`).
- Moderation queues (deposits, ad shares), sponsored submissions and the
  Telegram history: proof / announcement image preview instead of a
  `target="_blank"` download.

## Verifying changes

`node --check public/js/admin/dialogs.js` for syntax, and exercise the flows in
jsdom (open → cancel → confirm, password mismatch, delegated listeners,
scrubbing) before committing — a headless browser is not needed for any of it.
