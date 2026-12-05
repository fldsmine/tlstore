<?php

namespace App\Features\Admin\Http\Controllers\Web;

use App\Application\Identity\AdminImpersonation;
use App\Application\Money\CurrencyConverter;
use App\Application\Money\CurrencyMinorUnits;
use App\Enums\NotificationDeliveryStatus;
use App\Enums\SubscriptionStatus;
use App\Exceptions\ImpersonationUnavailable;
use App\Enums\UserStatus;
use App\Features\Admin\Support\AdminAuditLogger;
use App\Features\Admin\Support\AdminPermissions;
use App\Models\AuditLog;
use App\Models\Country;
use App\Models\ExchangeRateSnapshot;
use App\Models\LedgerEntry;
use App\Models\Notification;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Dedicated Users area of the admin console.
 *
 * The generic module CRUD could only edit a handful of profile columns, so this
 * controller owns the account list, the account workspace (overview, wallet,
 * tasks, withdrawals, referrals, notifications, activity) and every account
 * action the console can take.
 */
final class UserAdminController
{
    /** Roles allowed to open the section at all. */
    private const AREA = 'users';

    public function __construct(private readonly AdminAuditLogger $audit) {}

    /** Filter options for the account state chips. */
    private const STATES = [
        '' => 'Any state',
        'active' => 'Active & not banned',
        'banned' => 'Banned only',
        'verified' => 'Email verified',
        'unverified' => 'Email unverified',
        'subscribed' => 'Has an active package',
        'no_subscription' => 'No active package',
        'with_balance' => 'Holds a wallet balance',
    ];

    private const SORTS = [
        'newest' => 'Newest first',
        'oldest' => 'Oldest first',
        'name' => 'Name (A–Z)',
        'active' => 'Recently active',
    ];

    /** Tabs the account workspace can render (`tab` route constraint). */
    public const TABS = ['overview', 'wallet', 'tasks', 'withdrawals', 'referrals', 'notifications', 'activity'];

    public function index(): View
    {
        $this->authorizeAccess();

        return view('admin.users.index', [
            'title' => 'Users',
            'statuses' => UserStatus::cases(),
            'countries' => Country::query()->orderBy('name')->get(['code', 'name']),
            'directory' => [
                'endpoints' => ['data' => route('admin.users.data')],
                'states' => self::STATES,
                'sorts' => self::SORTS,
                'statuses' => collect(UserStatus::cases())
                    ->mapWithKeys(fn (UserStatus $status) => [$status->value => str($status->value)->replace('_', ' ')->title()])
                    ->all(),
            ],
        ]);
    }

    /**
     * Account list for the directory. The page renders the filter bar once; every
     * table update (search, chips, sorting, paging) is a call to this endpoint.
     */
    public function data(Request $request): JsonResponse
    {
        $this->authorizeAccess();

        $filters = $this->filters($request);
        $query = $this->queryFor($filters);

        match ($filters['sort']) {
            'oldest' => $query->orderBy('created_at'),
            'name' => $query->orderByRaw('LOWER(COALESCE(full_name, username, email))'),
            'active' => $query->orderByDesc('devices_max_last_seen_at')->orderByDesc('created_at'),
            default => $query->orderByDesc('created_at'),
        };

        $users = $query->paginate($filters['per_page'])->withQueryString();

        return response()->json([
            'rows' => collect($users->items())->map(fn (User $user) => $this->row($user))->all(),
            'stats' => $this->statCards(),
            'counts' => $this->facetCounts($filters),
            'meta' => [
                'current_page' => $users->currentPage(),
                'last_page' => $users->lastPage(),
                'per_page' => $users->perPage(),
                'total' => $users->total(),
                'from' => $users->firstItem(),
                'to' => $users->lastItem(),
            ],
            'filters' => $filters,
            'states' => self::STATES,
            'sorts' => self::SORTS,
        ]);
    }

    /**
     * One tab of an account workspace, rendered server-side and returned as HTML
     * so the console can swap it in without a page load.
     */
    public function panel(Request $request, int $user, string $tab): JsonResponse
    {
        $account = $this->findUser($user);
        abort_unless(in_array($tab, self::TABS, true), 404);

        $panel = $this->panelPayload($request, $account, $tab);

        return response()->json([
            'tab' => $tab,
            'title' => $panel['title'],
            'html' => view($panel['view'], $panel['data'])->render(),
            'header' => $this->headerHtml($account, $tab),
        ]);
    }

    public function show(Request $request, int $user): View
    {
        return $this->workspace($request, $user, 'overview');
    }

    public function wallet(Request $request, int $user): View
    {
        return $this->workspace($request, $user, 'wallet');
    }

    public function tasks(Request $request, int $user): View
    {
        return $this->workspace($request, $user, 'tasks');
    }

    public function withdrawals(Request $request, int $user): View
    {
        return $this->workspace($request, $user, 'withdrawals');
    }

    public function referrals(Request $request, int $user): View
    {
        return $this->workspace($request, $user, 'referrals');
    }

    public function notifications(Request $request, int $user): View
    {
        return $this->workspace($request, $user, 'notifications');
    }

    public function activity(Request $request, int $user): View
    {
        return $this->workspace($request, $user, 'activity');
    }

    /**
     * The workspace shell: account header, tab strip and the requested tab
     * rendered into the panel (so every tab URL still works without JavaScript).
     */
    private function workspace(Request $request, int $user, string $tab): View
    {
        $account = $this->findUser($user);
        $panel = $this->panelPayload($request, $account, $tab);

        return view('admin.users.workspace', [
            'title' => $panel['title'],
            'account' => $account,
            'tab' => $tab,
            'panelHtml' => view($panel['view'], $panel['data'])->render(),
            'workspace' => [
                'user' => $account->id,
                'tab' => $tab,
                'tabs' => self::TABS,
                'endpoints' => [
                    'panel' => route('admin.users.panel', ['user' => $account->id, 'tab' => '__tab__']),
                ],
            ],
        ]);
    }

    private function headerHtml(User $account, string $tab): string
    {
        return view('admin.users._header', ['account' => $account, 'tab' => $tab])->render();
    }

    /** @return array{title: string, view: string, data: array<string, mixed>} */
    private function panelPayload(Request $request, User $account, string $tab): array
    {
        return match ($tab) {
            'wallet' => $this->walletPayload($request, $account),
            'tasks' => $this->tasksPayload($account),
            'withdrawals' => $this->withdrawalsPayload($account),
            'referrals' => $this->referralsPayload($account),
            'notifications' => $this->notificationsPayload($account),
            'activity' => $this->activityPayload($account),
            default => $this->overviewPayload($account),
        };
    }

    /** @return array{title: string, view: string, data: array<string, mixed>} */
    private function overviewPayload(User $account): array
    {
        return [
            'title' => 'User account',
            'view' => 'admin.users.partials.overview',
            'data' => [
                'account' => $account,
                'tab' => 'overview',
                'subscriptions' => $account->subscriptions()->with('plan.group')->latest()->limit(10)->get(),
                'countries' => Country::query()->orderBy('name')->get(['code', 'name']),
                'counters' => $this->counters($account),
                'recentTransactions' => $account->transactions()->latest()->limit(8)->get(),
                'recentNotifications' => $account->notifications()->latest()->limit(5)->get(),
                'recentAudit' => $this->activityQuery($account)->limit(6)->get(),
                'walletTotals' => $this->walletTotals($account),
            ],
        ];
    }

    /** @return array{title: string, view: string, data: array<string, mixed>} */
    private function walletPayload(Request $request, User $account): array
    {
        $walletIds = $account->wallets->pluck('id');
        $type = (string) $request->query('type', '');

        $entries = LedgerEntry::query()
            ->whereIn('wallet_id', $walletIds)
            ->when($type !== '', fn (Builder $query) => $query->whereHas('wallet', fn (Builder $wallet) => $wallet->where('wallet_type', $type)))
            ->with('wallet')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(30, ['*'], 'ledger_page')
            ->withQueryString();

        return [
            'title' => 'User wallet',
            'view' => 'admin.users.partials.wallet',
            'data' => [
                'account' => $account,
                'tab' => 'wallet',
                'wallets' => $account->wallets->sortBy('wallet_type'),
                'walletTotals' => $this->walletTotals($account),
                'entries' => $entries,
                'typeFilter' => $type,
                'walletTypes' => $account->wallets->pluck('wallet_type')->filter()->unique()->values(),
                'calculator' => $this->walletCalculator($account),
            ],
        ];
    }

    /**
     * Counterpart-currency context for the manual adjustment calculator.
     *
     * Operators type amounts in the wallet's own currency. A Naira wallet shows
     * the dollar equivalent and every other currency shows the Naira
     * equivalent, converted with the newest snapshot the rest of the store uses
     * (CurrencyConverter handles direct, inverted and USD-triangulated pairs).
     *
     * @return array{currency: string, target: string, rate: float|null, pair: string|null, precision: int, step: string, example: string, fresh: string|null, stale: bool}
     */
    private function walletCalculator(User $account): array
    {
        $currency = $this->walletCurrency($account);
        $target = $currency === 'NGN' ? 'USD' : 'NGN';
        $precision = CurrencyMinorUnits::precision($currency);

        try {
            $rate = (float) app(CurrencyConverter::class)
                ->convertMinor(CurrencyMinorUnits::toMinor(1, $currency), $currency, $target)['rate'];
        } catch (ValidationException) {
            // Nothing usable on file: the box says so instead of inventing one.
            $rate = 0.0;
        }

        if ($rate <= 0) {
            $rate = null;
        }

        $snapshot = ExchangeRateSnapshot::query()
            ->whereIn('base_currency', array_unique([$currency, $target, 'USD']))
            ->whereIn('quote_currency', array_unique([$currency, $target, 'USD']))
            ->orderByDesc('fetched_at')
            ->orderByDesc('id')
            ->first();

        return [
            'currency' => $currency,
            'target' => $target,
            'rate' => $rate,
            'pair' => $rate === null
                ? null
                : ($rate >= 1
                    ? '1 '.$currency.' = '.number_format($rate, 2).' '.$target
                    : '1 '.$target.' = '.number_format(1 / $rate, 2).' '.$currency),
            'precision' => $precision,
            'step' => $precision === 0 ? '1' : '0.'.str_repeat('0', max(0, $precision - 1)).'1',
            'example' => number_format(100, $precision),
            'fresh' => $snapshot?->fetched_at?->diffForHumans(),
            'stale' => $snapshot?->fetched_at?->lt(now()->subHours((int) config('exchange_rates.stale_after_hours', 24))) ?? false,
        ];
    }

    /** @return array{title: string, view: string, data: array<string, mixed>} */
    private function tasksPayload(User $account): array
    {
        return [
            'title' => 'User tasks',
            'view' => 'admin.users.partials.tasks',
            'data' => [
                'account' => $account,
                'tab' => 'tasks',
                'counters' => $this->counters($account),
                'submissions' => $account->reviewSubmissions()
                    ->with(['task.campaign.app:id,name'])
                    ->orderByDesc('id')
                    ->paginate(20, ['*'], 'reviews_page'),
                'adShares' => $account->adShareTasks()
                    ->with(['ad:id,title,status'])
                    ->orderByDesc('id')
                    ->paginate(20, ['*'], 'shares_page'),
                'orders' => $account->campaignOrders()->orderByDesc('id')->paginate(20, ['*'], 'orders_page'),
                'vtuOrders' => $account->vtuOrders()->orderByDesc('id')->paginate(20, ['*'], 'vtu_page'),
            ],
        ];
    }

    /** @return array{title: string, view: string, data: array<string, mixed>} */
    private function withdrawalsPayload(User $account): array
    {
        $byStatus = $account->withdrawalRequests()
            ->selectRaw('status, currency, count(*) as total, sum(amount_minor) as amount_minor')
            ->groupBy('status', 'currency')
            ->get();

        return [
            'title' => 'User withdrawals',
            'view' => 'admin.users.partials.withdrawals',
            'data' => [
                'account' => $account,
                'tab' => 'withdrawals',
                'requests' => $account->withdrawalRequests()
                    ->with(['option:id,name', 'wallet:id,wallet_type,currency'])
                    ->orderByDesc('id')
                    ->paginate(25),
                'byStatus' => $byStatus,
                'recentDeposits' => $account->manualDeposits()->orderByDesc('id')->limit(10)->get(),
            ],
        ];
    }

    /** @return array{title: string, view: string, data: array<string, mixed>} */
    private function referralsPayload(User $account): array
    {
        $referralWalletIds = $account->wallets()
            ->where('wallet_type', 'referral')
            ->pluck('id');

        return [
            'title' => 'User referrals',
            'view' => 'admin.users.partials.referrals',
            'data' => [
                'account' => $account,
                'tab' => 'referrals',
                'sent' => $account->sentReferrals()
                    ->with('referredUser:id,username,email,status,created_at')
                    ->orderByDesc('id')
                    ->paginate(25, ['*'], 'sent_page'),
                'received' => $account->referralAttribution()->with('referrer:id,username,email')->first(),
                'earnings' => LedgerEntry::query()
                    ->whereIn('wallet_id', $referralWalletIds)
                    ->with('wallet')
                    ->orderByDesc('id')
                    ->limit(25)
                    ->get(),
                'earningsTotal' => (int) LedgerEntry::query()
                    ->whereIn('wallet_id', $referralWalletIds)
                    ->where('direction', 'credit')
                    ->where('status', 'posted')
                    ->sum('amount_minor'),
                'referredCount' => $account->sentReferrals()->count(),
                'qualifiedCount' => $account->sentReferrals()->whereNotNull('qualified_at')->count(),
            ],
        ];
    }

    /** @return array{title: string, view: string, data: array<string, mixed>} */
    private function notificationsPayload(User $account): array
    {
        return [
            'title' => 'User notifications',
            'view' => 'admin.users.partials.notifications',
            'data' => [
                'account' => $account,
                'tab' => 'notifications',
                'notifications' => $account->notifications()->withCount('deliveries')->orderByDesc('id')->paginate(25),
                'preferences' => $account->notificationPreferences()->orderBy('category')->get(),
                'devices' => $account->devices()->orderByDesc('last_seen_at')->get(),
                'pushAvailable' => (bool) config('services.fcm.enabled'),
            ],
        ];
    }

    /** @return array{title: string, view: string, data: array<string, mixed>} */
    private function activityPayload(User $account): array
    {
        return [
            'title' => 'User activity',
            'view' => 'admin.users.partials.activity',
            'data' => [
                'account' => $account,
                'tab' => 'activity',
                'logs' => $this->activityQuery($account)->paginate(30),
                'tokens' => $account->tokens()->orderByDesc('last_used_at')->get(),
                'devices' => $account->devices()->orderByDesc('last_seen_at')->get(),
                'reports' => $account->appReports()->orderByDesc('id')->limit(10)->get(),
                'tickets' => $account->supportTickets()->orderByDesc('id')->limit(10)->get(),
            ],
        ];
    }

    public function updateProfile(Request $request, int $user): RedirectResponse|JsonResponse
    {
        $account = $this->findUser($user);
        $this->authorizeRole('users.manage');
        abort_if($account->trashed(), 422, 'Restore the account before editing its profile.');

        $data = $request->validate([
            'full_name' => ['required', 'string', 'min:2', 'max:150'],
            'username' => ['required', 'string', 'min:3', 'max:50', 'regex:/^[A-Za-z0-9_.-]+$/', Rule::unique('users', 'username')->ignore($account->id)],
            'email' => ['required', 'email', 'max:190', Rule::unique('users', 'email')->ignore($account->id)],
            'phone' => ['nullable', 'string', 'max:30'],
            'country_code' => ['nullable', 'string', 'size:2', Rule::exists('countries', 'code')],
            'preferred_currency' => ['nullable', 'string', 'size:3'],
            'avatar' => ['nullable', 'url', 'max:500'],
            'cover_image' => ['nullable', 'url', 'max:500'],
            'is_member' => ['nullable', 'boolean'],
        ]);

        $before = $account->only(array_keys($data));
        $data['country_code'] = isset($data['country_code']) ? strtoupper($data['country_code']) : $account->country_code;
        $data['preferred_currency'] = isset($data['preferred_currency']) ? strtoupper($data['preferred_currency']) : $account->preferred_currency;
        $data['is_member'] = $request->boolean('is_member');
        $account->fill($data);
        $account->save();
        $after = $account->only(array_keys($data));
        $this->audit->log('user.profile_updated', $account, $before, $after);

        return $this->respond($request, $account, 'Profile details saved.', 'overview', [], true);
    }

    /**
     * Open the Flutter web app in a new tab, signed in as this account.
     *
     * A single-use code is minted here and the browser is redirected to
     * `/?impersonation=<code>`; the web app redeems it for a short-lived user
     * token. The redirect is returned in a new tab because the form targets one.
     */
    public function impersonate(Request $request, int $user, AdminImpersonation $impersonation): RedirectResponse
    {
        $account = $this->findUser($user);
        $this->authorizeRole('users.impersonate');
        /** @var \App\Models\Admin $admin */
        $admin = Auth::guard('admin')->user();

        try {
            $issued = $impersonation->issue($admin, $account);
        } catch (ImpersonationUnavailable $error) {
            return back()->withErrors(['impersonation' => $error->getMessage()]);
        }

        return redirect()->away($issued['url']);
    }

    public function action(Request $request, int $user, string $action): RedirectResponse|JsonResponse
    {
        $this->authorizeAccess();
        $account = $this->findUser($user);
        $admin = Auth::guard('admin')->user();

        if ($action === 'wallet-adjustment') {
            $this->authorizeRole('users.wallet');
            $data = $request->validate([
                'wallet_type' => ['required', Rule::in(['review', 'review_group_b', 'review_group_c', 'share', 'referral', 'topup_fund', 'bonus'])],
                'direction' => ['required', Rule::in(['credit', 'debit'])],
                // Major units, the way users see money: 200 NGN is "200", not
                // "20000". Minor units are derived from the wallet currency.
                'amount' => ['required', 'numeric', 'gt:0'],
                'reason' => ['required', 'string', 'min:4', 'max:500'],
            ]);
            if ($account->trashed()) {
                throw ValidationException::withMessages(['user' => 'A deleted account cannot be adjusted.']);
            }
            $currency = $this->walletCurrency($account);
            $amountMinor = CurrencyMinorUnits::toMinor($data['amount'], $currency);
            if ($amountMinor < 1) {
                throw ValidationException::withMessages([
                    'amount' => 'Enter at least '.number_format(CurrencyMinorUnits::fromMinor(1, $currency), CurrencyMinorUnits::precision($currency)).' '.$currency.'.',
                ]);
            }
            if ($amountMinor > 100000000000) {
                throw ValidationException::withMessages(['amount' => 'That is more than the console allows for a single adjustment.']);
            }
            DB::transaction(function () use ($account, $admin, $data, $currency, $amountMinor): void {
                $wallet = Wallet::query()->firstOrCreate([
                    'user_id' => $account->id,
                    'wallet_type' => $data['wallet_type'],
                    'currency' => $currency,
                ], ['status' => 'active']);
                $wallet = Wallet::query()->lockForUpdate()->findOrFail($wallet->id);
                $amount = $amountMinor;
                if ($data['direction'] === 'debit' && (int) $wallet->balance_minor < $amount) {
                    throw ValidationException::withMessages(['amount' => 'This wallet does not have enough available funds.']);
                }
                $entry = LedgerEntry::query()->create([
                    'wallet_id' => $wallet->id,
                    'entry_type' => 'admin_adjustment',
                    'direction' => $data['direction'],
                    'amount_minor' => $amount,
                    'status' => 'posted',
                    'source_type' => 'user',
                    'source_id' => $account->id,
                    'idempotency_key' => 'admin-wallet:'.hash('sha256', $admin->id.'|'.$account->id.'|'.Str::uuid()),
                    'description' => $data['reason'],
                    'metadata' => ['admin_id' => $admin->id, 'reason' => $data['reason']],
                    'available_at' => now(),
                    'posted_at' => now(),
                ]);
                $this->audit->log('user.wallet_adjusted', $account, null, [
                    'wallet_id' => $wallet->id,
                    'wallet_type' => $data['wallet_type'],
                    'direction' => $data['direction'],
                    'amount_minor' => $amount,
                    'currency' => $currency,
                    'ledger_entry_id' => $entry->id,
                    'reason' => $data['reason'],
                ]);
            });

            return $this->respond($request, $account, "Wallet updated in the user's {$currency} currency.", 'wallet');
        }

        if ($action === 'ban' || $action === 'unban') {
            $this->authorizeRole('users.sanctions');
            $data = $request->validate(['reason' => [$action === 'ban' ? 'required' : 'nullable', 'string', 'min:4', 'max:2000']]);
            $before = ['is_banned' => $account->is_banned, 'status' => $account->status?->value, 'ban_reason' => $account->ban_reason];
            $account->forceFill($action === 'ban'
                ? ['is_banned' => true, 'status' => 'banned', 'ban_reason' => $data['reason']]
                : ['is_banned' => false, 'status' => 'active', 'ban_reason' => null])->save();
            $account->tokens()->delete();
            $this->audit->log('user.'.$action, $account, $before, ['reason' => $data['reason'] ?? null]);

            return $this->respond(
                $request,
                $account,
                $action === 'ban' ? 'User banned and API sessions revoked.' : 'User unbanned and API sessions revoked.',
                'overview',
            );
        }

        if ($action === 'status') {
            $this->authorizeRole('users.manage');
            $data = $request->validate([
                'status' => ['required', Rule::in(['active', 'restricted', 'suspended', 'pending'])],
                'reason' => ['nullable', 'string', 'min:4', 'max:500'],
            ]);
            $before = ['status' => $account->status?->value, 'is_banned' => $account->is_banned, 'ban_reason' => $account->ban_reason];
            $attributes = ['status' => $data['status']];
            if ($data['status'] === 'active' && $account->is_banned) {
                // Un-banning is the only way to make a banned account active again.
                $attributes['is_banned'] = false;
                $attributes['ban_reason'] = null;
            }
            $account->forceFill($attributes)->save();
            $this->audit->log('user.status_changed', $account, $before, ['status' => $data['status'], 'reason' => $data['reason'] ?? null]);

            return $this->respond($request, $account, 'Account status set to '.str_replace('_', ' ', $data['status']).'.', 'overview');
        }

        if ($action === 'verify-email') {
            $this->authorizeRole('users.manage');
            abort_if($account->trashed(), 422, 'A deleted account cannot be verified.');
            if ($account->email_verified_at === null) {
                $account->forceFill(['email_verified_at' => now()])->save();
                $this->audit->log('user.email_verified_by_admin', $account, ['email_verified_at' => null], ['email_verified_at' => $account->email_verified_at?->toISOString()]);
            }

            return $this->respond($request, $account, 'Email address marked as verified.', 'overview');
        }

        if ($action === 'revoke-device') {
            $this->authorizeRole('users.sanctions');
            $data = $request->validate(['device_id' => ['required', 'integer']]);
            $device = $account->devices()->whereKey($data['device_id'])->firstOrFail();
            if ($device->revoked_at === null) {
                $device->forceFill(['revoked_at' => now()])->save();
                $this->audit->log('user.device_revoked', $account, null, ['device_id' => $device->id, 'platform' => $device->platform]);
            }

            return $this->respond($request, $account, 'Device token revoked. The app will stop receiving push notifications on it.', 'notifications');
        }

        if ($action === 'revoke-sessions') {
            $this->authorizeRole('users.manage');
            $revoked = $account->tokens()->delete();
            $this->audit->log('user.sessions_revoked', $account, null, ['revoked_tokens' => $revoked]);

            return $this->respond($request, $account, 'All API sessions for this account were revoked.', 'activity');
        }

        if ($action === 'notify') {
            $this->authorizeRole('users.sanctions');
            abort_if($account->trashed(), 422, 'A deleted account cannot be messaged.');
            $data = $request->validate([
                'title' => ['required', 'string', 'min:3', 'max:120'],
                'body' => ['required', 'string', 'min:3', 'max:1000'],
            ]);
            $notification = Notification::query()->create([
                'user_id' => $account->id,
                'notification_key' => 'admin-message-'.Str::uuid(),
                'type' => 'admin_message',
                'title' => $data['title'],
                'body' => $data['body'],
                'data' => ['sent_by_admin_id' => $admin->id],
            ]);
            // Push and email delivery belong to NotificationObserver: it runs for
            // every notification, so this action must not send a second copy.
            $this->audit->log('user.notified', $account, null, ['notification_id' => $notification->id, 'title' => $data['title']]);
            $attempts = $notification->deliveries()->where('channel', 'push')->count();
            $pushed = $notification->deliveries()
                ->where('channel', 'push')
                ->where('status', NotificationDeliveryStatus::Sent->value)
                ->count();

            return $this->respond(
                $request,
                $account,
                match (true) {
                    $pushed > 0 => 'In-app notification created and pushed to '.$pushed.' device'.($pushed === 1 ? '' : 's').'.',
                    $attempts > 0 => 'In-app notification created, but Firebase rejected the push. Email & notification templates → Push delivery lists the reason.',
                    default => 'In-app notification created. '.(config('services.fcm.enabled')
                        ? 'That account has no device registered for push, so nothing was sent to a phone.'
                        : 'Push is switched off on the server, so nothing was sent to a phone.'),
                },
                'notifications',
            );
        }

        if ($action === 'reset-password') {
            $this->authorizeRole('users.manage');
            abort_if($account->trashed(), 422, 'A deleted account cannot be given a new password.');

            // The administrator chooses the password in the workspace dialog —
            // nothing is generated for them — so it is validated like any other
            // new password (8 characters minimum) and never echoed back.
            $data = $request->validate([
                'password' => ['required', 'string', 'min:8', 'max:255', 'confirmed'],
            ], [
                'password.confirmed' => 'The two passwords do not match.',
            ], [
                'password' => 'new password',
            ]);

            $account->forceFill(['password' => Hash::make($data['password'])])->save();
            $account->tokens()->delete();
            $this->audit->log('user.password_reset_by_admin', $account, null, ['tokens_revoked' => true]);

            return $this->respond(
                $request,
                $account,
                'Password updated. All API sessions were revoked; share the new password with the account holder.',
                'overview',
            );
        }

        if ($action === 'delete' || $action === 'restore') {
            $this->authorizeRole('users.manage');
            if ($action === 'delete' && ! $account->trashed()) {
                $account->tokens()->delete();
                $account->delete();
                $this->audit->log('user.deleted_by_admin', $account, null, ['soft_deleted_at' => $account->deleted_at?->toISOString()]);
            } elseif ($action === 'restore' && $account->trashed()) {
                $account->restore();
                $account->forceFill(['status' => 'active', 'is_banned' => false, 'ban_reason' => null])->save();
                $this->audit->log('user.restored_by_admin', $account, null, ['status' => 'active']);
            }

            return $this->respond($request, $account, 'User account updated.', 'overview', [], true);
        }

        abort(404);
    }

    /** @param array<string, string> $filters */
    private function applyFilters(Builder $query, array $filters): void
    {
        match ($filters['deleted']) {
            'include' => $query->withTrashed(),
            'only' => $query->onlyTrashed(),
            default => $query->withoutTrashed(),
        };

        if ($filters['q'] !== '') {
            $term = $filters['q'];
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $term).'%';
            // The escape character has to be declared: SQLite has no default one, so an
            // escaped wildcard would otherwise only match a literal backslash.
            $query->where(function (Builder $inner) use ($term, $like): void {
                foreach (['full_name', 'username', 'email', 'phone', 'referral_code'] as $column) {
                    $inner->orWhereRaw($column.' LIKE ? ESCAPE ?', [$like, '\\']);
                }
                if (ctype_digit($term)) {
                    $inner->orWhere('id', (int) $term);
                }
            });
        }

        if ($filters['status'] !== '') {
            $query->where('status', $filters['status']);
        }

        if ($filters['country'] !== '') {
            $query->where('country_code', $filters['country']);
        }

        match ($filters['state']) {
            'banned' => $query->where('is_banned', true),
            'active' => $query->where('status', 'active')->where('is_banned', false),
            'verified' => $query->whereNotNull('email_verified_at'),
            'unverified' => $query->whereNull('email_verified_at'),
            'subscribed' => $query->whereHas('subscriptions', $this->activeSubscription()),
            'no_subscription' => $query->whereDoesntHave('subscriptions', $this->activeSubscription()),
            'with_balance' => $query->whereHas('wallets', fn (Builder $wallet) => $wallet->where('balance_minor', '>', 0)),
            default => null,
        };
    }

    private function activeSubscription(): \Closure
    {
        return static fn (Builder $query) => $query
            ->where('status', SubscriptionStatus::Active->value)
            ->where(fn (Builder $inner) => $inner->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }

    /** @return array<string, int> */
    private function stats(): array
    {
        $activeSubscription = $this->activeSubscription();

        return [
            'total' => User::query()->count(),
            'active' => User::query()->where('status', 'active')->where('is_banned', false)->count(),
            'banned' => User::query()->where('is_banned', true)->count(),
            'new_today' => User::query()->where('created_at', '>=', now()->startOfDay())->count(),
            'new_week' => User::query()->where('created_at', '>=', now()->subDays(7))->count(),
            'subscribed' => User::query()->whereHas('subscriptions', $activeSubscription)->count(),
            'deleted' => User::onlyTrashed()->count(),
        ];
    }

    /** @return array<string, mixed> */
    private function filters(Request $request): array
    {
        $filters = [
            'q' => trim((string) $request->query('q', '')),
            'status' => (string) $request->query('status', ''),
            'state' => (string) $request->query('state', ''),
            'country' => strtoupper((string) $request->query('country', '')),
            'deleted' => (string) $request->query('deleted', 'exclude'),
            'sort' => (string) $request->query('sort', 'newest'),
            'per_page' => (int) $request->query('per_page', 25),
        ];

        $statuses = array_map(static fn (UserStatus $status) => $status->value, UserStatus::cases());

        $filters['per_page'] = in_array($filters['per_page'], [25, 50, 100], true) ? $filters['per_page'] : 25;
        $filters['sort'] = array_key_exists($filters['sort'], self::SORTS) ? $filters['sort'] : 'newest';
        $filters['deleted'] = in_array($filters['deleted'], ['exclude', 'include', 'only'], true) ? $filters['deleted'] : 'exclude';
        $filters['state'] = array_key_exists($filters['state'], self::STATES) ? $filters['state'] : '';
        $filters['status'] = in_array($filters['status'], $statuses, true) ? $filters['status'] : '';

        return $filters;
    }

    /** @param array<string, mixed> $filters */
    private function queryFor(array $filters): Builder
    {
        $query = User::query()
            ->with(['country:id,code,name', 'wallets'])
            ->withMax('devices', 'last_seen_at')
            ->withCount(['withdrawalRequests', 'sentReferrals']);

        $this->applyFilters($query, $filters);

        return $query;
    }

    /** @param array<string, mixed> $filters */
    private function countFor(array $filters): int
    {
        $query = User::query();
        $this->applyFilters($query, $filters);

        return $query->count();
    }

    /**
     * Chip counts: everything except the state filter stays applied, so each
     * chip answers "how many would I see if I picked this?".
     *
     * @param array<string, mixed> $filters
     * @return array<string, int>
     */
    private function facetCounts(array $filters): array
    {
        $counts = ['all' => $this->countFor(array_merge($filters, ['state' => '']))];

        foreach (array_keys(self::STATES) as $state) {
            if ($state === '') {
                continue;
            }
            $counts[$state] = $this->countFor(array_merge($filters, ['state' => $state]));
        }

        $counts['deleted'] = $this->countFor(array_merge($filters, ['state' => '', 'deleted' => 'only']));

        return $counts;
    }

    /** @return list<array<string, string>> */
    private function statCards(): array
    {
        $stats = $this->stats();

        return [
            ['key' => 'total', 'label' => 'All accounts', 'value' => number_format($stats['total']), 'hint' => number_format($stats['new_week']).' joined in the last 7 days', 'icon' => '♙'],
            ['key' => 'active', 'label' => 'Active', 'value' => number_format($stats['active']), 'hint' => number_format($stats['subscribed']).' hold an active package', 'icon' => '✓'],
            ['key' => 'banned', 'label' => 'Banned', 'value' => number_format($stats['banned']), 'hint' => 'API sessions revoked on ban', 'icon' => '⊘'],
            ['key' => 'new_today', 'label' => 'Joined today', 'value' => number_format($stats['new_today']), 'hint' => number_format($stats['deleted']).' accounts are deleted', 'icon' => '↗'],
        ];
    }

    /** @return array<string, mixed> */
    private function row(User $user): array
    {
        $status = $user->status?->value ?? (string) $user->status;
        $initials = collect(preg_split('/\s+/', trim((string) ($user->full_name ?: $user->username ?: 'U'))))
            ->filter()->take(2)->map(static fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->implode('');

        $wallets = [];
        $totals = [];
        foreach ($user->wallets->sortBy('wallet_type') as $wallet) {
            $currency = strtoupper((string) $wallet->currency);
            $type = $wallet->wallet_type instanceof \BackedEnum ? $wallet->wallet_type->value : (string) $wallet->wallet_type;
            $totals[$currency] = ($totals[$currency] ?? 0) + (int) $wallet->balance_minor;
            $wallets[] = [
                'label' => (string) str($type)->replace('_', ' ')->title(),
                'currency' => $currency,
                'balance' => $this->formatMoney((int) $wallet->balance_minor, $currency),
            ];
        }

        return [
            'id' => $user->id,
            'name' => (string) ($user->full_name ?: $user->username ?: 'User #'.$user->id),
            'username' => $user->username,
            'email' => $user->email,
            'phone' => $user->phone,
            'initials' => $initials !== '' ? $initials : 'U',
            'avatar' => $user->avatar,
            'country' => $user->country?->name ?? ($user->country_code ?: '—'),
            'country_code' => $user->country_code,
            'currency' => $user->preferred_currency,
            'wallets' => $wallets,
            'totals' => collect($totals)->map(fn (int $minor, string $currency) => [
                'currency' => $currency,
                'balance' => $this->formatMoney($minor, $currency),
            ])->values()->all(),
            'status' => $status,
            'status_label' => $user->trashed() ? 'Deleted' : ($user->is_banned ? 'Banned' : (string) str($status)->replace('_', ' ')->title()),
            'tone' => $user->trashed() || $user->is_banned ? 'red' : 'green',
            'banned' => (bool) $user->is_banned,
            'trashed' => $user->trashed(),
            'verified' => $user->email_verified_at !== null,
            'withdrawals' => (int) ($user->withdrawal_requests_count ?? 0),
            'referrals' => (int) ($user->sent_referrals_count ?? 0),
            'last_seen' => $user->devices_max_last_seen_at
                ? \Illuminate\Support\Carbon::parse($user->devices_max_last_seen_at)->diffForHumans()
                : null,
            'joined' => $user->created_at?->format('M j, Y'),
            'url' => route('admin.users.show', $user->id),
        ];
    }

    private function formatMoney(int $minor, string $currency): string
    {
        return number_format(
            CurrencyMinorUnits::fromMinor($minor, $currency),
            CurrencyMinorUnits::precision($currency),
        );
    }

    /**
     * Answer an account action. The console posts with `Accept: application/json`
     * and gets the refreshed header + panel back; a plain form post (no JS, or an
     * old bookmark) still redirects with a flash message. Both paths audit.
     *
     * @param array<string, mixed> $extra
     */
    private function respond(
        Request $request,
        User $account,
        string $message,
        string $tab = 'overview',
        array $extra = [],
        bool $toWorkspace = false,
    ): RedirectResponse|JsonResponse {
        if (! $request->expectsJson()) {
            $redirect = $toWorkspace
                ? redirect()->route('admin.users.show', $account->id)
                : redirect()->back();

            $redirect->with('success', $message);

            foreach ($extra as $key => $value) {
                $redirect->with($key, $value);
            }

            return $redirect;
        }

        $fresh = $this->loadUser($account->id);
        $panel = $this->panelPayload($request, $fresh, $tab);

        return response()->json([
            'message' => $message,
            'level' => 'success',
            'tab' => $tab,
            'header' => $this->headerHtml($fresh, $tab),
            'panel' => view($panel['view'], $panel['data'])->render(),
        ] + $extra);
    }

    /** @return array<string, int> */
    private function counters(User $account): array
    {
        return [
            'review_tasks' => $account->reviewTasks()->count(),
            'review_submissions' => $account->reviewSubmissions()->count(),
            'ad_shares' => $account->adShareTasks()->count(),
            'campaign_orders' => $account->campaignOrders()->count(),
            'withdrawals' => $account->withdrawalRequests()->count(),
            'withdrawals_pending' => $account->withdrawalRequests()->whereIn('status', ['pending', 'processing'])->count(),
            'referrals' => $account->sentReferrals()->count(),
            'notifications' => $account->notifications()->count(),
            'unread_notifications' => $account->notifications()->whereNull('read_at')->count(),
            'vtu_orders' => $account->vtuOrders()->count(),
            'devices' => $account->devices()->count(),
            'tickets' => $account->supportTickets()->count(),
        ];
    }

    /** @return array<string, int> */
    private function walletTotals(User $account): array
    {
        $totals = [];
        foreach ($account->wallets as $wallet) {
            $currency = (string) $wallet->currency;
            $totals[$currency] = ($totals[$currency] ?? 0) + (int) $wallet->balance_minor;
        }

        return $totals;
    }

    private function findUser(int $id): User
    {
        $this->authorizeAccess();

        return $this->loadUser($id);
    }

    private function loadUser(int $id): User
    {
        return User::withTrashed()
            ->with([
                'country:id,code,name',
                'wallets',
                'payoutProfile.option:id,name',
                'socialAccounts',
                'devices',
                'referralAttribution.referrer:id,username,email',
                'subscriptions' => fn ($query) => $query->with('plan.group')->latest(),
                'packageAddons.addon:id,name',
            ])
            ->findOrFail($id);
    }

    private function activityQuery(User $account): Builder
    {
        return AuditLog::query()
            ->with('adminActor:id,full_name')
            ->where(function (Builder $query) use ($account): void {
                $query->where('actor_user_id', $account->id)
                    ->orWhere(function (Builder $inner) use ($account): void {
                        $inner->where('entity_type', 'user')->where('entity_id', (string) $account->id);
                    });
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    private function walletCurrency(User $account): string
    {
        return strtoupper((string) ($account->wallet_currency ?: $account->preferred_currency ?: 'USD'));
    }

    /** @param list<string> $roles */
    private function authorizeRole(string $area): void
    {
        abort_unless(AdminPermissions::allows(Auth::guard('admin')->user()?->role, $area), 403);
    }

    private function authorizeAccess(): void
    {
        $this->authorizeRole(self::AREA);
    }
}
