<?php

namespace App\Features\AppUsage\Application;

use App\Models\UserAppSession;
use Illuminate\Http\Request;

/**
 * Works out which client a request came from.
 *
 * The app is one Flutter codebase shipped three ways — Android, iOS and the
 * browser — and they all speak the same API, so the server has to be told which
 * one is calling. Two signals, in this order:
 *
 *   1. `X-App-Platform` / `X-App-Version`, which the app sets on every request
 *      (`review/lib/services/auth_api.dart`). Exact: android, ios, web, desktop.
 *   2. The `User-Agent`, for builds already in the field that predate the
 *      header. Dart's mobile client sends `Dart/3.x (dart:io)`, the web build
 *      sends a browser user agent, and anything else is left unclassified
 *      rather than guessed wrong.
 *
 * A Dart mobile user agent cannot say whether it is Android or iOS, so it is
 * recorded as `mobile` — still counted as the installed app, just without the
 * store-level split. Those older builds migrate to an exact platform on their
 * next update, and the console says so.
 */
final class ClientProfile
{
    /**
     * @return array{platform: string, version: string|null}
     */
    public static function for(Request $request): array
    {
        return [
            'platform' => self::platform($request),
            'version' => self::version($request),
        ];
    }

    public static function platform(Request $request): string
    {
        $declared = self::normalise((string) $request->header('X-App-Platform', ''));
        if ($declared !== null) {
            return $declared;
        }

        return self::fromUserAgent((string) $request->userAgent());
    }

    public static function version(Request $request): ?string
    {
        $version = trim((string) $request->header('X-App-Version', ''));
        if ($version === '') {
            return null;
        }

        // Build strings are short; anything longer is not a version.
        return mb_substr(preg_replace('/[^0-9A-Za-z._+-]/', '', $version) ?: '', 0, 24) ?: null;
    }

    public static function fromUserAgent(string $userAgent): string
    {
        $agent = mb_strtolower(trim($userAgent));
        if ($agent === '') {
            return UserAppSession::PLATFORM_UNKNOWN;
        }

        // A Dart client reports the OS when it can. Order matters: the web build
        // can also say `dart:html`, and a browser user agent must not be read as
        // the installed app.
        $dart = str_contains($agent, 'dart/') || str_contains($agent, 'dart:');
        if ($dart) {
            if (str_contains($agent, 'dart:html') || str_contains($agent, 'dart:js')) {
                return UserAppSession::PLATFORM_WEB;
            }

            if (str_contains($agent, 'android')) {
                return UserAppSession::PLATFORM_ANDROID;
            }

            if (str_contains($agent, 'iphone') || str_contains($agent, 'ipad') || str_contains($agent, 'ios')) {
                return UserAppSession::PLATFORM_IOS;
            }

            return UserAppSession::PLATFORM_MOBILE;
        }

        foreach (['mozilla', 'applewebkit', 'chrome/', 'safari/', 'firefox/', 'edg/', 'okhttp'] as $browser) {
            if (str_contains($agent, $browser)) {
                return UserAppSession::PLATFORM_WEB;
            }
        }

        return UserAppSession::PLATFORM_UNKNOWN;
    }

    /** Header aliases mapped onto the stored platform values. */
    private static function normalise(string $value): ?string
    {
        return match (mb_strtolower(trim($value))) {
            'android', 'android-app' => UserAppSession::PLATFORM_ANDROID,
            'ios', 'iphone', 'ipad', 'ios-app' => UserAppSession::PLATFORM_IOS,
            'web', 'browser', 'pwa', 'flutter-web' => UserAppSession::PLATFORM_WEB,
            'desktop', 'macos', 'windows', 'linux' => UserAppSession::PLATFORM_DESKTOP,
            'mobile', 'flutter-mobile' => UserAppSession::PLATFORM_MOBILE,
            'unknown', 'other' => UserAppSession::PLATFORM_UNKNOWN,
            default => null,
        };
    }
}
