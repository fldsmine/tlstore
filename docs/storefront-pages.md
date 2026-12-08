# Storefront pages

The public marketing site: the landing page, the legal pages and the contact
form. All three share one Blade layout, so the header, footer, design tokens and
icon sprite exist once.

| Route | View | Purpose |
| --- | --- | --- |
| `GET /` (`frontend`) | `resources/views/landing.blade.php` | Landing page. On the Flutter web-app host (`WEB_APP_URL`) this route serves `public/web/index.html` instead — that host's document root is `public/web`, and the bundle is never served under a `/web/` path on any host. An `?impersonation=` hand-off that reaches any other host is redirected to `WEB_APP_URL` (see `routes/web.php`). |
| `GET /privacy` (`legal.privacy`) | `resources/views/legal/show.blade.php` | Privacy policy, rendered from `legal_documents` |
| `GET /terms` (`legal.terms`) | `resources/views/legal/show.blade.php` | Terms of service, same view, same table |
| `GET /contact` (`contact.show`) | `resources/views/contact.blade.php` | Guest support form (`POST /contact`, same action as `POST /api/v1/guest-support`) |
| `GET /download/{platform?}` (`download.show`) | no view — file or `302` | App download: the uploaded APK on Android, the App Store on iOS; see [app-downloads.md](app-downloads.md) |

## Layout and partials

```
resources/views/frontend/layout.blade.php            head, meta, header, footer, shared scripts
resources/views/frontend/partials/base-styles.blade.php   tokens + chrome CSS (one <style> block)
resources/views/frontend/partials/icon-sprite.blade.php   the <symbol> sprite used by every page
resources/views/frontend/partials/header.blade.php        fixed header + mobile menu
resources/views/frontend/partials/footer.blade.php        sitemap footer (legal links point at the routes above)
resources/views/frontend/partials/scripts.blade.php       header state, mobile menu, scroll reveals, TOC spy
```

A page extends the layout and pushes only what it needs:

```blade
@extends('frontend.layout')

@section('title', 'Page title — '.$appName)
@section('description', 'Meta description')

@push('head')  <style>/* page CSS, layered after base-styles */</style> @endpush

@section('content') <main id="main"> … </main> @endsection

@push('scripts') <script>/* page behaviour */</script> @endpush
```

`@yield`/`@section` keys honoured by the layout: `title`, `description`,
`robots`, `canonical`, `og_type`, `og_image`, `body_class`, `content`; stacks:
`head`, `scripts`.

Shared components available on every page: `.wrap`, `.section`,
`.section-head`, `.eyebrow(--on-dark)`, `.btn` (`--primary`, `--lime`,
`--ghost`, `--outline`, `--sm`), `.surface`, `.page-hero` (+ `.crumbs`,
`.meta`), `.page-shell(--wash)`, `.reveal`, and the design tokens in `:root`
(`--ink`, `--forest`, `--emerald`, `--emerald-2`, `--lime`, `--line`,
`--muted`, `--r-*`, `--shadow-*`, `--font`, `--display`).

Everything is inline SVG + CSS keyframes — no CDN script, icon font or remote
image — so the pages render offline and under a strict CSP. Google Fonts is
progressive enhancement; every rule falls back to `system-ui`.
`prefers-reduced-motion` disables all animation.

## Legal documents

`/privacy` and `/terms` read the `legal_documents` row with that slug and
`is_published = true`. The same row feeds the mobile app through
`GET /api/v1/legal/{slug}`, so publishing in the admin console updates both.

- Only the `privacy` and `terms` slugs are routable; anything else is a 404.
- Unpublished or missing documents are a **404** — the storefront never presents
  a document it cannot back with published content.
- `sections` is a JSON list of `{heading, body?, items?}`. `body` renders as a
  paragraph, `items` as a checklist; either can be omitted. Sections with no
  heading, body or items are dropped, and a heading-less section is numbered
  (`Section 04`).
- The page shows the version, `last_updated` (formatted), a sticky table of
  contents with the current section highlighted, a sibling-document link, a
  print button and print styles.

### Publishing the copy

Seeded copy lives in `Database\Seeders\LegalDocumentSeeder`; it only runs
outside production, so production content must be published from the console
(`/admin/modules/legal-documents`).

`/admin/modules/legal-documents/{id}/edit` used to ask for `sections` as a raw
JSON textarea. It is a repeatable editor now:

- One card per section with **Heading**, **Body** and optional **Bullets**
  (one bullet per line). Order on the page is the order of the cards.
- **+ Add section** appends a card, **↑ / ↓** move it, **Remove** deletes it.
  A card with nothing typed in it is not saved, and removing every card and
  saving clears the column (the pages then show their "sections are being
  finalised" state) — the save is not a partial merge.
- The server normalises the posted rows back into the stored shape: `heading`
  is always kept (as a string), `body` and `items` are only written when they
  are not empty, blank bullets are dropped and bullets keep their typed order.
  Keys the editor does not model survive through a hidden `extra` field, so
  re-saving never drops them.
- Heading is capped at 200 characters, body and bullets at 20 000, so a
  pasted document is rejected with a per-row error instead of a silent
  truncation.
- The editor is a `sections` module field type
  (`config/admin.php` → `legal-documents`), handled by
  `AdminConsoleController::normaliseSections()`; add/remove/reorder live in
  `public/js/admin/module-form.js`. Without JavaScript the rows are still
  editable and saveable — only the buttons need it.

## Tests

- `tests/Feature/LegalPagesTest.php` — published content, per-slug isolation,
  404s for unpublished/missing/unknown slugs, empty and partial sections, the
  sibling links, storefront links pointing at the local routes (not the Flutter
  web app) and parity with the mobile API payload.
- `tests/Feature/AdminLegalDocumentEditorTest.php` — the module editor renders
  section cards instead of a JSON textarea, saving round-trips heading / body /
  bullets in row order, blank rows are dropped, clearing every row empties the
  column, unmodelled keys survive, over-long copy is rejected, and only roles
  with the `content` area may open it.
- `tests/Feature/GuestSupportContactTest.php` — the contact form's validation,
  spam guards and email flow.
- `tests/Feature/LandingPageTest.php` — the landing page and the store-badge
  fallbacks.
