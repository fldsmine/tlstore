<?php

namespace App\Features\Admin\Support;

/**
 * Where the admin console lives in the URL.
 *
 * Route *names* stay `admin.*` — `route('admin.users.index')`, `route('admin.login')`
 * and every redirect in the app keep working — but the path segment comes from
 * `ADMIN_PATH`, so a deployment can serve the console somewhere other than
 * `/admin` without touching a view, a controller or a JavaScript file.
 *
 * `ADMIN_PATH` accepts a nested path ("manage/console"). Values that cannot be a
 * path (empty, whitespace, "..", characters that would need encoding) fall back
 * to the default instead of registering a broken route, so a typo in `.env`
 * leaves the console reachable rather than taking the whole app down.
 *
 * This is address customisation, not a security boundary: authorisation stays on
 * the `admin` guard, `EnsureAdminWebAccount` and the `admin.role:<area>` checks.
 */
final class AdminPath
{
    public const DEFAULT = 'admin';

    /** Turn the raw `ADMIN_PATH` value into a usable, slash-free prefix. */
    public static function normalise(?string $value): string
    {
        $path = preg_replace('#/+#', '/', trim((string) $value)) ?? '';
        $path = trim($path, '/');

        if ($path === '' || str_contains($path, '..')) {
            return self::DEFAULT;
        }

        // One or more path segments: letters, digits, dot, underscore, tilde, hyphen.
        if (preg_match('#^[A-Za-z0-9._~-]+(?:/[A-Za-z0-9._~-]+)*$#', $path) !== 1) {
            return self::DEFAULT;
        }

        return $path;
    }

    /** Root-relative base of the console, e.g. "/admin" (no trailing slash). */
    public static function base(): string
    {
        return '/'.self::normalise(config('admin.path'));
    }
}
