<?php

namespace App\Features\AppUsage\Application;

use App\Models\User;
use App\Models\UserAppSession;
use App\Models\UserLoginEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Every number the App usage console prints.
 *
 * Kept out of the controller so the same figures can be asserted in tests and
 * reused (the dashboard shows one of them). Everything is counted from the
 * three activity tables, never from a request log:
 *
 *   - "users" is always `count(distinct user_id)`, so one member on two phones
 *     is one user and two devices;
 *   - a member on both the phone and the web is one user in the total and one
 *     in each split, which is why "on both" is reported separately instead of
 *     being added to the two halves.
 */
final class AppUsageReport
{
    /** Ranges the console offers, in days. */
    public const RANGES = [7, 30, 90];

    public function __construct(private readonly int $days = 30) {}

    public static function make(int $days): self
    {
        return new self(in_array($days, self::RANGES, true) ? $days : 30);
    }

    public function days(): int
    {
        return $this->days;
    }

    public function rangeStart(): CarbonImmutable
    {
        return CarbonImmutable::today()->subDays($this->days - 1);
    }

    public function rangeLabel(): string
    {
        return 'Last '.$this->days.' days';
    }

    /**
     * The headline tiles.
     *
     * @return array<string, int|float>
     */
    public function summary(): array
    {
        $from = $this->rangeStart()->toDateString();
        $today = CarbonImmutable::today()->toDateString();
        $weekAgo = CarbonImmutable::today()->subDays(6)->toDateString();

        $members = User::query()->count();

        return [
            'members' => $members,
            'new_members' => User::query()->where('created_at', '>=', $this->rangeStart())->count(),
            'app_users' => $this->distinctUsers($from),
            'app_users_today' => $this->distinctUsers($today),
            'app_users_week' => $this->distinctUsers($weekAgo),
            'mobile_users' => $this->distinctUsers($from, UserAppSession::MOBILE_PLATFORMS),
            'web_users' => $this->distinctUsers($from, [UserAppSession::PLATFORM_WEB]),
            'both_users' => $this->bothUsers($from),
            'logins' => $this->loginQuery($from)->count(),
            'login_users' => $this->loginQuery($from)->distinct()->count('user_id'),
            'logins_today' => $this->loginQuery($today)->count(),
            'ever_seen' => DB::table('user_app_sessions')->distinct()->count('user_id'),
            'push_devices' => DB::table('user_devices')->whereNull('revoked_at')->count(),
            'push_members' => DB::table('user_devices')->whereNull('revoked_at')->distinct()->count('user_id'),
        ];
    }

    /**
     * One row per platform: who used it in the range, who ever used it, and when
     * it was last seen — the mobile-versus-web table.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function platforms(): Collection
    {
        $from = $this->rangeStart()->toDateString();

        $inRange = DB::table('user_app_daily')
            ->where('activity_date', '>=', $from)
            ->select('platform')
            ->selectRaw('count(distinct user_id) as users')
            ->selectRaw('count(distinct activity_date) as active_days')
            ->groupBy('platform')
            ->get()
            ->keyBy('platform');

        $ever = DB::table('user_app_sessions')
            ->select('platform')
            ->selectRaw('count(*) as members')
            ->selectRaw('max(last_seen_at) as last_seen_at')
            ->groupBy('platform')
            ->get()
            ->keyBy('platform');

        $logins = DB::table('user_login_events')
            ->where('created_at', '>=', $this->rangeStart())
            ->select('platform')
            ->selectRaw('count(*) as logins')
            ->groupBy('platform')
            ->get()
            ->keyBy('platform');

        $total = (int) $inRange->sum('users');

        $rows = collect(UserAppSession::PLATFORM_LABELS)
            ->map(function (string $label, string $platform) use ($inRange, $ever, $logins, $total): array {
                $range = $inRange->get($platform);
                $member = $ever->get($platform);
                $signIns = $logins->get($platform);
                $users = (int) ($range->users ?? 0);

                return [
                    'platform' => $platform,
                    'label' => $label,
                    'users' => $users,
                    'share' => $total > 0 ? (int) round($users / $total * 100) : 0,
                    'active_days' => (int) ($range->active_days ?? 0),
                    'members' => (int) ($member->members ?? 0),
                    'last_seen_at' => $member->last_seen_at ?? null,
                    'logins' => (int) ($signIns->logins ?? 0),
                    'mobile' => in_array($platform, UserAppSession::MOBILE_PLATFORMS, true),
                ];
            })
            ->filter(fn (array $row): bool => $row['users'] > 0 || $row['members'] > 0 || $row['logins'] > 0)
            ->sortByDesc('users')
            ->values();

        return $rows;
    }

    /**
     * The daily trend: one point per day, with the mobile and web halves.
     *
     * @return Collection<int, array{date: string, label: string, users: int, mobile: int, web: int}>
     */
    public function daily(?int $days = null): Collection
    {
        $days = $days ?? min($this->days, 21);
        $from = CarbonImmutable::today()->subDays($days - 1);

        $mobile = $this->inList(UserAppSession::MOBILE_PLATFORMS);

        $rows = DB::table('user_app_daily')
            ->where('activity_date', '>=', $from->toDateString())
            ->selectRaw('activity_date')
            ->selectRaw('count(distinct user_id) as users')
            ->selectRaw('count(distinct case when platform in ('.$mobile.') then user_id end) as mobile')
            ->selectRaw("count(distinct case when platform = '".UserAppSession::PLATFORM_WEB."' then user_id end) as web")
            ->groupBy('activity_date')
            ->orderBy('activity_date')
            ->get()
            ->keyBy(fn ($row): string => (string) $row->activity_date);

        // Every day is printed, including quiet ones: a trend with holes in it
        // reads as missing data rather than as no activity.
        return collect(range($days - 1, 0))
            ->map(function (int $ago) use ($rows): array {
                $date = CarbonImmutable::today()->subDays($ago);
                $key = $date->toDateString();
                $row = $rows[$key] ?? null;

                return [
                    'date' => $key,
                    'label' => $date->format('j M'),
                    'weekday' => $date->format('D'),
                    'users' => (int) ($row->users ?? 0),
                    'mobile' => (int) ($row->mobile ?? 0),
                    'web' => (int) ($row->web ?? 0),
                ];
            });
    }

    /**
     * How members signed in: password, social provider, two-factor.
     *
     * @return Collection<int, array{method: string, label: string, total: int, users: int}>
     */
    public function loginMethods(): Collection
    {
        return DB::table('user_login_events')
            ->where('created_at', '>=', $this->rangeStart())
            ->select('method')
            ->selectRaw('count(*) as total')
            ->selectRaw('count(distinct user_id) as users')
            ->groupBy('method')
            ->orderByDesc('total')
            ->get()
            ->map(fn ($row): array => [
                'method' => (string) $row->method,
                'label' => UserLoginEvent::METHOD_LABELS[$row->method]
                    ?? ucfirst(str_replace(['_', ':'], ' ', (string) $row->method)),
                'total' => (int) $row->total,
                'users' => (int) $row->users,
            ]);
    }

    /**
     * Which build each platform is running, newest first. Only clients that send
     * `X-App-Version` appear here, so an empty table means "no build reporting"
     * rather than "nobody uses the app".
     *
     * @return Collection<int, array{platform: string, label: string, version: string, users: int}>
     */
    public function versions(int $limit = 10): Collection
    {
        return DB::table('user_app_sessions')
            ->whereNotNull('app_version')
            ->select('platform', 'app_version')
            ->selectRaw('count(*) as users')
            ->groupBy('platform', 'app_version')
            ->orderByDesc('users')
            ->limit($limit)
            ->get()
            ->map(fn ($row): array => [
                'platform' => (string) $row->platform,
                'label' => UserAppSession::labelFor((string) $row->platform),
                'version' => (string) $row->app_version,
                'users' => (int) $row->users,
            ]);
    }

    /**
     * Push registration, which is the only place the OS is recorded for certain:
     * the app registers android, ios or web when the member allows notifications.
     *
     * @return Collection<int, array{platform: string, label: string, devices: int, users: int}>
     */
    public function devices(): Collection
    {
        return DB::table('user_devices')
            ->whereNull('revoked_at')
            ->select('platform')
            ->selectRaw('count(*) as devices')
            ->selectRaw('count(distinct user_id) as users')
            ->groupBy('platform')
            ->orderByDesc('devices')
            ->get()
            ->map(fn ($row): array => [
                'platform' => (string) $row->platform,
                'label' => UserAppSession::labelFor((string) $row->platform),
                'devices' => (int) $row->devices,
                'users' => (int) $row->users,
            ]);
    }

    /** Registered devices that were revoked (a member who uninstalled or opted out). */
    public function revokedDevices(): int
    {
        return DB::table('user_devices')->whereNotNull('revoked_at')->count();
    }

    /** Distinct members seen on any client since `$from`. */
    private function distinctUsers(string $from, ?array $platforms = null): int
    {
        $query = DB::table('user_app_daily')->where('activity_date', '>=', $from);
        if ($platforms !== null) {
            $query->whereIn('platform', $platforms);
        }

        return $query->distinct()->count('user_id');
    }

    /** Members who used the phone app *and* the web app in the range. */
    private function bothUsers(string $from): int
    {
        return DB::table('user_app_daily')
            ->where('activity_date', '>=', $from)
            ->whereIn('platform', UserAppSession::MOBILE_PLATFORMS)
            ->whereIn('user_id', function ($query) use ($from): void {
                $query->select('user_id')
                    ->from('user_app_daily')
                    ->where('activity_date', '>=', $from)
                    ->where('platform', UserAppSession::PLATFORM_WEB);
            })
            ->distinct()
            ->count('user_id');
    }

    private function loginQuery(string $from): Builder
    {
        return DB::table('user_login_events')->where('created_at', '>=', $from.' 00:00:00');
    }

    /** Quoted list for a `case when platform in (...)` expression. */
    private function inList(array $platforms): string
    {
        return collect($platforms)
            ->map(fn (string $platform): string => "'".str_replace("'", '', $platform)."'")
            ->implode(', ');
    }
}
