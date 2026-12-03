# Asset versioning (cache busting)

Browsers and CDNs cache `/js/**` and `/css/**` aggressively, which means a fixed
file like `/js/admin/consoles.js` can keep running yesterday's code for hours
after a deploy. The app solves that with one global version string:

| Where | What |
| --- | --- |
| `config/assets.php` → `version` | the single source of truth (`ASSET_VERSION` in `.env` overrides it) |
| `$assetVersion` | the same value, shared with **every** Blade view by `AppServiceProvider` |
| `asset_version()` | helper that returns the value |
| `versioned_asset('js/admin/x.js')` | `asset()` plus `?ver=<value>` |

`versioned_asset()` is used by every local `<script src="…">` and every
`<link rel="icon">` in `resources/views`, so a bump reaches all of them at once:

```blade
<script src="{{ versioned_asset('js/admin/consoles.js') }}"></script>
{{-- renders: <script src="https://tlstore.org/js/admin/consoles.js?ver=7"></script> --}}
```

Hand-written tags can use the shared variable directly — the same output:

```blade
<link rel="stylesheet" href="{{ asset('css/admin.css') }}?ver={{ $assetVersion }}">
```

The version is also printed as `<meta name="asset-version" content="…">` in the
admin, front-end and admin-login layouts, so you can verify at a glance which
asset generation a page is running.

## Changing it

1. Set `ASSET_VERSION` in `.env` (or edit `version` in `config/assets.php` when
   the deployment's `.env` is not writable).
2. Refresh the cached config, otherwise the old value is baked in:

   ```bash
   php artisan config:clear
   php artisan config:cache
   ```

   Nothing else is needed: no files are renamed, so old and new copies can be
   served side by side while clients roll over.
3. Reload any admin page — every script URL now carries the new `?ver=`.

Leave the value untouched between deploys and the URLs stay identical, so the
cache keeps doing its job.

## Notes

* Remote assets are left alone: the Telegram widget, Google Fonts and Vite
  bundles (`@vite`) already carry their own versioning.
* Content images (`<img src>`, `og:image`) are **not** versioned — they are
  referenced from posts, e-mails and social previews, and a stale image is
  harmless compared with a stale script.
* `versioned_asset()` keeps an existing query string, so
  `versioned_asset('js/x.js?v=1')` becomes `…/js/x.js?v=1&ver=<version>`.
* Setting the version to an empty string disables the query parameter entirely
  (useful for tests).
* The string is URL-encoded, so values like `2025-11-27T10:12` or a commit SHA
  are safe to use.
* `ASSET_VERSION` is not the app version shown to users; use the release/build
  columns for that.
