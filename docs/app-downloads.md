# App releases: APK uploads and the public download link

Two surfaces, one set of data (`app_versions`):

| Surface | What it does |
| --- | --- |
| `/admin/console/app-versions` | card grid + slide-over editor; New/Edit release attaches the signed APK |
| `/admin/api/v1/admin/app-versions` | the Flutter admin screen (`admin_app_versions_screen.dart`); same upload, same folder |
| `GET /download/{platform}` | public link: serves the APK on Android, forwards iOS to the App Store |

## Attaching an APK in the console

The **Android APK** control sits in the editor's *Distribution* group, right
below *Direct download URL*, and is only shown while the platform is Android.

* **New release.** Pick the `.apk` (max 200 MB); it uploads and saves with the
  rest of the drawer in one request.
* **Edit release.** The attached build is listed with its file name, size and an
  *Open* link, plus **Remove attached file**. Choosing another file replaces it;
  the old file is deleted once the row has saved, so a failed save never leaves
  the release pointing at a file that is already gone.
* Leaving the picker empty keeps the attached build. Removing it clears
  `direct_download_path` and deletes the file from disk.
* Deleting a release deletes its APK too (the admin API does the same).

The upload goes to the `public` disk under `app-releases/` — the same folder and
limit the admin API uses, so a build uploaded from either screen is served by
both `/download/android` and the in-app update check
(`POST /api/v1/app/version-check`). The file is *never* a column of its own: the
field writes the stored path into `direct_download_path`, which is what the
storefront, the update check and the download route read.

### The stored file keeps its `.apk` name

`$file->store()` names a file after the extension PHP *sniffs* from its bytes,
not the name it arrived with. An APK is a ZIP container, so a host whose
`fileinfo` reports `application/zip` (common — the APK only sniffs as
`application/vnd.android.package-archive` when libmagic looks past the zip
header for `AndroidManifest.xml`) used to save a good `tlstore.apk` as
`4f2c….zip`, and every link to the release then offered people a zip their phone
would not install.

Uploads therefore go through `App\Application\Support\Uploads`:

* `Uploads::storeApk()` / `storeWithExtension()` store `app-releases/<random>.apk`
  — the name is still random (no user-supplied paths, no overwritten releases),
  but the extension is declared instead of guessed.
* The gate is `Uploads::apkRules()`: the client name must end in `.apk`
  (`extensions:apk`) and the bytes must be a ZIP container (`mimetypes:` one of
  the APK/ZIP/java-archive types). `mimes:apk` is deliberately *not* used: it
  compares the sniffed extension against `apk`, so it rejects the exact builds
  it should accept on hosts that call an APK a ZIP.

Both surfaces use it: the console (`ModuleConsoleController`, through a file
field's `extension` option) and the admin API (`AppVersionController`).

Releases uploaded before this change may still point at a `*.zip` path. They are
served correctly by `/download/android` (which always answers as `tlstore.apk`
with the APK content type); re-uploading the build once gives it the `.apk`
name on disk as well.

The drawer saves with `multipart/form-data` for this console (a `File` cannot
travel in JSON) and spoofs `_method=PATCH` on an update, because PHP only fills
`$_POST`/`$_FILES` for POST requests. Every other console keeps posting JSON.

## `GET /download/{platform}`

Registered in `routes/web.php` as `download.show`, served by
`app/Features/System/Http/Controllers/Web/DownloadController.php`.

| Request | Response |
| --- | --- |
| `/download` or `/download/android` | the newest **published** Android build's APK, as `tlstore.apk` |
| `/download/android` with no uploaded build | `302` → `direct_download_url` → `play_store_url` → `PLAY_STORE_URL` |
| `/download/android` when the file vanished from disk | falls through to the redirect chain above |
| `/download/ios` | `302` → newest published iOS build's `app_store_url` → `APP_STORE_URL` |
| any other platform (`/download/windows`) | `404` |
| nothing published and no configured listing | `404` with a readable message |

Details that matter:

* Only **published** releases count — `is_active`, `published_at` not null and in
  the past — newest `build_number` first. That is the same rule the in-app update
  check uses, so a scheduled rollout cannot be downloaded early.
* The APK response carries
  `Content-Type: application/vnd.android.package-archive`, a
  `Content-Disposition: attachment; filename="tlstore.apk"` header and
  `X-Content-Type-Options: nosniff`.
* When the `public` disk cannot hand out a local path (an S3-backed disk, for
  instance) the route falls back to the redirect chain instead of erroring.
* No rate limit: a download is one large response that phones retry on flaky
  networks, and a resume is a second request.

The landing page's Android badge uses this link whenever the published build is
only available as an upload (no Play Store URL and no direct URL), so the badge
never points at a raw `/storage/...` path that a renamed file would break.

Fallback store URLs live in `config/trustlens.php` under `app_stores`
(`PLAY_STORE_URL`, `APP_STORE_URL` in `.env`). Leave them empty if no listing
exists yet — the route then answers `404` rather than guessing.

## Tests

* `tests/Feature/AdminModuleConsoleTest.php` —
  `test_a_release_apk_can_be_uploaded_replaced_and_removed` (upload, size in the
  drawer, card link, replace deletes the old file, keep, remove, delete) and
  `test_an_apk_upload_must_be_an_apk` (422).
* `tests/Feature/ApkUploadTest.php` — a build that the server sniffs as
  `application/zip` is still stored as `*.apk` from the console (create and
  replace) and from the admin API, and a `release.zip` upload is refused without
  leaving a file behind.
* `tests/Feature/AppDownloadTest.php` — APK download headers and bytes, newest
  published build wins, drafts/scheduled/inactive ignored, missing file falls
  back, Play Store / direct URL / configured fallbacks, iOS forwarding, `404`s,
  and unknown platforms.
