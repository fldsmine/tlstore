<?php

namespace App\Features\AppUsage\Application;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Keeps "when did this member last use which client" up to date.
 *
 * Called from the `app.usage` middleware on every authenticated API request.
 * Two upserts, both keyed on a unique index, so concurrent requests cannot
 * duplicate a row:
 *
 *   - `user_app_daily` — the day's presence, which is what DAU/WAU/MAU and the
 *     trend are counted from;
 *   - `user_app_sessions` — the member's last sighting on that platform.
 *
 * Writing on every request would be wasteful, so a short cache lock means one
 * write per member, per platform, per minute. The lock is only an optimisation:
 * if the cache is unavailable the write still happens, and the first request of
 * the minute always lands.
 */
final class RecordAppActivity
{
    /** Seconds between two writes for the same member and platform. */
    public const THROTTLE_SECONDS = 60;

    /**
     * @param  array{platform: string, version: string|null, ip: string|null}  $profile
     */
    public function handle(User $user, array $profile): void
    {
        $platform = $profile['platform'];

        if (! $this->shouldWrite($user, $platform)) {
            return;
        }

        $now = now();
        $version = $profile['version'] ?? null;
        $ip = isset($profile['ip']) ? mb_substr((string) $profile['ip'], 0, 45) : null;

        DB::table('user_app_daily')->upsert(
            [[
                'user_id' => $user->id,
                'activity_date' => $now->toDateString(),
                'platform' => $platform,
                'app_version' => $version,
                'first_seen_at' => $now,
                'last_seen_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]],
            ['user_id', 'activity_date', 'platform'],
            ['last_seen_at', 'updated_at', 'app_version'],
        );

        DB::table('user_app_sessions')->upsert(
            [[
                'user_id' => $user->id,
                'platform' => $platform,
                'app_version' => $version,
                'ip_address' => $ip,
                'first_seen_at' => $now,
                'last_seen_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]],
            ['user_id', 'platform'],
            ['last_seen_at', 'updated_at', 'app_version', 'ip_address'],
        );
    }

    /**
     * A cached "already written recently" flag, so a burst of requests from one
     * screen costs one write. A cache failure must not cost the fact itself.
     */
    private function shouldWrite(User $user, string $platform): bool
    {
        try {
            return Cache::add('app-usage:'.$user->id.':'.$platform, 1, self::THROTTLE_SECONDS);
        } catch (\Throwable) {
            return true;
        }
    }
}
