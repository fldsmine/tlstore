<?php

namespace App\Features\Admin\Http\Controllers\Web;

use App\Features\AppUsage\Application\AppUsageReport;
use App\Models\UserAppSession;
use App\Models\UserLoginEvent;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Console → App usage: who is using the product, on what, and when.
 *
 * The question this screen exists to answer is "how many members use the phone
 * app versus the web app?", which no single table could answer before: the API
 * serves both builds, and `user_devices` only knows about members who allowed
 * push. Every authenticated request is now a heartbeat (`app.usage` middleware),
 * and this page adds it up.
 *
 * Everything is a link-filtered GET: `?days=7` and `?platform=web`, so the page
 * can be bookmarked, opened from the dashboard and printed without JavaScript.
 */
final class AppUsageAdminController
{
    public function index(Request $request): View
    {
        // Query strings are user input: a list (`?days[]=7`) must fall back to
        // the default rather than reaching the report as an array.
        $requestedDays = $request->query('days');
        $report = AppUsageReport::make(is_numeric($requestedDays) ? (int) $requestedDays : 30);

        $requestedPlatform = $request->query('platform');
        $platform = is_string($requestedPlatform) ? $requestedPlatform : '';
        if (! array_key_exists($platform, UserAppSession::PLATFORM_LABELS)) {
            $platform = '';
        }

        $logins = UserLoginEvent::query()
            ->with('user:id,full_name,username,email,avatar')
            ->when($platform !== '', fn ($query) => $query->where('platform', $platform))
            ->latest()
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        return view('admin.app-usage.index', [
            'title' => 'App usage',
            'report' => $report,
            'days' => $report->days(),
            'ranges' => AppUsageReport::RANGES,
            'summary' => $report->summary(),
            'platforms' => $report->platforms(),
            'daily' => $report->daily(),
            'methods' => $report->loginMethods(),
            'versions' => $report->versions(),
            'devices' => $report->devices(),
            'revokedDevices' => $report->revokedDevices(),
            'logins' => $logins,
            'platformFilter' => $platform,
            'platformLabels' => UserAppSession::PLATFORM_LABELS,
            'rangeLabel' => $report->rangeLabel(),
        ]);
    }
}
