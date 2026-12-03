<?php

namespace App\Features\System\Http\Controllers\Web;

use App\Models\AppVersion;
use Illuminate\View\View;

final class LandingPageController
{
    public function __invoke(): View
    {
        $publishedVersions = AppVersion::query()
            ->where('is_active', true)
            ->whereNotNull('published_at')
            ->where('published_at', '<=', now())
            ->orderByDesc('build_number')
            ->get()
            ->unique('platform')
            ->keyBy('platform');

        $android = $publishedVersions->get('android');
        $ios = $publishedVersions->get('ios');

        return view('landing', [
            'appName' => config('app.name', 'TLStore'),
            'webAppUrl' => rtrim(config('app.web_url', 'https://web.tlstore.org'), '/'),
            // Prefer the store/direct listing; when the build is only available as
            // an uploaded APK, point at the stable /download/android link rather
            // than the raw storage URL (it serves the same file as tlstore.apk
            // with the right headers and keeps working if the file moves).
            'androidUrl' => $android?->play_store_url
                ?: $android?->direct_download_url
                ?: ($android?->direct_download_path ? route('download.show', 'android') : null),
            'iosUrl' => $ios?->app_store_url,
        ]);
    }
}
