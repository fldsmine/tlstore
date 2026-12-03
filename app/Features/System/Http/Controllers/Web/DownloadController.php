<?php

namespace App\Features\System\Http\Controllers\Web;

use App\Models\AppVersion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Public download endpoint: `/download/android` and `/download/ios`.
 *
 * One stable URL the marketing site, emails and QR codes can point at, without
 * waiting for a store review or knowing which build is current:
 *
 *  - **Android** — serves the APK uploaded from the admin console
 *    (`app_versions.direct_download_path`, stored on the public disk under
 *    `app-releases/`) as `tlstore.apk`. When the release has no uploaded build
 *    the request falls through to its direct-download URL, then the Play Store
 *    listing, then the store URL configured in `trustlens.app_stores`.
 *  - **iOS** — Apple does not allow sideloading, so this is always a 302 to the
 *    App Store listing: the release's `app_store_url`, then the configured
 *    fallback.
 *
 * Only *published* releases are considered (`is_active`, `published_at` in the
 * past), newest build first — the same rule the in-app update check uses, so a
 * staged release cannot be downloaded before its rollout time. When nothing is
 * published and no fallback URL is configured the answer is a 404 with a
 * readable message rather than a redirect loop or an empty file.
 */
final class DownloadController
{
    private const PLATFORMS = ['android', 'ios'];

    /** The name browsers save the APK as. */
    private const APK_FILENAME = 'tlstore.apk';

    public function show(string $platform = 'android'): BinaryFileResponse|RedirectResponse
    {
        $platform = strtolower(trim($platform));
        abort_unless(in_array($platform, self::PLATFORMS, true), 404);

        $release = $this->latestRelease($platform);

        if ($platform === 'ios') {
            return $this->redirectTo($release?->app_store_url ?: config('trustlens.app_stores.ios'), $platform);
        }

        $apk = $this->apkResponse($release?->direct_download_path);
        if ($apk instanceof BinaryFileResponse) {
            return $apk;
        }

        return $this->redirectTo(
            $release?->direct_download_url
                ?: $release?->play_store_url
                ?: config('trustlens.app_stores.android'),
            $platform,
        );
    }

    private function latestRelease(string $platform): ?AppVersion
    {
        return AppVersion::query()
            ->where('platform', $platform)
            ->where('is_active', true)
            ->whereNotNull('published_at')
            ->where('published_at', '<=', now())
            ->orderByDesc('build_number')
            ->first();
    }

    /**
     * Stream the uploaded APK, or null when there is no file to serve: nothing
     * was uploaded, the file was deleted from the disk, or the disk cannot hand
     * out a local path. The caller then continues down the redirect chain (a
     * direct download URL, the Play Store, then the configured listing).
     */
    private function apkResponse(?string $path): ?BinaryFileResponse
    {
        if ($path === null || trim($path) === '') {
            return null;
        }

        try {
            $disk = Storage::disk('public');

            if (! $disk->exists($path)) {
                return null;
            }

            return response()->download($disk->path($path), self::APK_FILENAME, [
                'Content-Type' => 'application/vnd.android.package-archive',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (\Throwable) {
            return null;
        }
    }

    private function redirectTo(?string $url, string $platform): RedirectResponse
    {
        if (! is_string($url) || trim($url) === '') {
            abort(404, $platform === 'ios'
                ? 'No App Store listing is configured yet.'
                : 'No Android download is available yet.');
        }

        return redirect()->away($url);
    }
}
