# Storefront pages

The public marketing site: the landing page, the legal pages and the contact
form. All three share one Blade layout, so the header, footer, design tokens and
icon sprite exist once.

| Route | View | Purpose |
| --- | --- | --- |
| `GET /` (`frontend`) | `resources/views/landing.blade.php` | Landing page. On the Flutter web-app host this route serves `public/web/index.html` instead, and an `?impersonation=` hand-off that reaches any other host is redirected to `WEB_APP_URL` (see `routes/web.php`). |
| `GET /privacy` (`legal.privacy`) | `resources/views/legal/show.blade.php` | Privacy policy, rendered from `legal_documents` |
| `GET /terms` (`legal.terms`) | `resources/views/legal/show.blade.php` | Terms of service, same view, same table |
| `GET /contact` (`contact.show`) | `resources/views/contact.blade.php` | Guest support form (`POST /contact`, same action as `POST /api/v1/guest-support`) |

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

Seeded copy lives in `Database\Seeders\LegalDocumentSeeder`; it only runs
outside production, so production content must be published from the console
(`/admin/modules/legal-documents`).

## Tests

- `tests/Feature/LegalPagesTest.php` — published content, per-slug isolation,
  404s for unpublished/missing/unknown slugs, empty and partial sections, the
  sibling links, storefront links pointing at the local routes (not the Flutter
  web app) and parity with the mobile API payload.
- `tests/Feature/GuestSupportContactTest.php` — the contact form's validation,
  spam guards and email flow.
- `tests/Feature/LandingPageTest.php` — the landing page and the store-badge
  fallbacks.
