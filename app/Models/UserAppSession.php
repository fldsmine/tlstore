<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One member on one platform, kept up to date as they use the app.
 *
 * `first_seen_at` answers "when did this member first use the mobile build?",
 * `last_seen_at` drives "active today". There is one row per (member, platform)
 * so a member who uses both the phone and the web shows up in both, which is
 * what the mobile-vs-web split is counted from.
 */
class UserAppSession extends Model
{
    public const PLATFORM_ANDROID = 'android';
    public const PLATFORM_IOS = 'ios';
    public const PLATFORM_MOBILE = 'mobile';
    public const PLATFORM_WEB = 'web';
    public const PLATFORM_DESKTOP = 'desktop';
    public const PLATFORM_UNKNOWN = 'unknown';

    /** Platforms that count as "the installed app" in the console. */
    public const MOBILE_PLATFORMS = [self::PLATFORM_ANDROID, self::PLATFORM_IOS, self::PLATFORM_MOBILE];

    /** Platform => label the console prints. */
    public const PLATFORM_LABELS = [
        self::PLATFORM_ANDROID => 'Android app',
        self::PLATFORM_IOS => 'iOS app',
        self::PLATFORM_MOBILE => 'Mobile app (OS not reported)',
        self::PLATFORM_WEB => 'Web app',
        self::PLATFORM_DESKTOP => 'Desktop app',
        self::PLATFORM_UNKNOWN => 'Unclassified client',
    ];

    protected $fillable = [
        'user_id', 'platform', 'app_version', 'ip_address', 'first_seen_at', 'last_seen_at',
    ];

    protected $casts = [
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function labelFor(string $platform): string
    {
        return self::PLATFORM_LABELS[$platform] ?? ucfirst($platform);
    }
}
