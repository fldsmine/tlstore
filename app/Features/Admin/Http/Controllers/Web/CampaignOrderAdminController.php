<?php

namespace App\Features\Admin\Http\Controllers\Web;

use App\Application\Actions\Campaigns\DecideCampaignOrder;
use App\Application\Campaigns\CampaignOrderRefund;
use App\Application\Money\CurrencyMinorUnits;
use App\Models\AuditLog;
use App\Models\UserCampaignOrder;
use App\Models\Wallet;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Features\Admin\Support\AdminPermissions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Dedicated campaign-request workspace, replacing the generic
 * `/admin/modules/campaign-orders` CRUD screen.
 *
 * The page is a single shell; the queue, the order drawer and the approval
 * actions all talk to the JSON endpoints below. Decisions stay the domain
 * action (DecideCampaignOrder): it creates the live ad on approval, refunds the
 * task budget to the top-up wallet on rejection, notifies the user and writes
 * the audit entry.
 */
final class CampaignOrderAdminController
{
    /** Moderation staff review campaign orders; finance and content never did. */
    private const AREA = 'campaigns';

    private const PER_PAGE = [25, 50, 100];

    private const STATUSES = ['pending', 'approved', 'rejected'];

    public function __construct(private readonly DecideCampaignOrder $decideCampaignOrder) {}

    public function index(): View
    {
        $this->authorizeAccess();

        return view('admin.campaigns.index', [
            'title' => 'Campaign requests',
            'admin' => Auth::guard('admin')->user(),
            'statuses' => $this->statusOptions(),
            'platforms' => $this->platformOptions(),
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $this->authorizeAccess();

        $filters = $this->filters($request);
        $perPage = (int) $request->query('per_page', self::PER_PAGE[0]);
        $perPage = in_array($perPage, self::PER_PAGE, true) ? $perPage : self::PER_PAGE[0];
        $page = max(1, (int) $request->query('page', 1));

        $paginator = $this->query($filters)->paginate($perPage, ['*'], 'page', $page)->withQueryString();

        $rows = [];
        foreach ($paginator->items() as $order) {
            $rows[] = $this->row($order);
        }

        return response()->json([
            'rows' => $rows,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
            'stats' => $this->stats(),
            'status_counts' => $this->statusCounts(),
            'filters' => $filters,
        ]);
    }

    public function show(int $order): JsonResponse
    {
        $this->authorizeAccess();

        $record = UserCampaignOrder::query()
            ->with([
                'user:id,full_name,username,email,country_code',
                'reviewedBy:id,full_name,email',
                'ad:id,user_campaign_order_id,status,title,campaign_key,destination_url,maximum_share',
            ])
            ->findOrFail($order);

        return response()->json([
            'order' => $this->detail($record),
            'wallet' => $this->wallet($record),
            'user_history' => $this->userHistory($record),
            'activity' => $this->activity($record),
        ]);
    }

    public function decide(Request $request, int $order): JsonResponse
    {
        $this->authorizeAccess();

        $payload = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'note' => ['nullable', 'string', 'max:2000', 'required_if:decision,rejected'],
            'confirm' => ['accepted'],
        ]);

        $record = UserCampaignOrder::query()->findOrFail($order);
        $refund = CampaignOrderRefund::quote($record);
        $admin = Auth::guard('admin')->user();

        try {
            $decided = $this->decideCampaignOrder->handle(
                $admin,
                $record,
                (string) $payload['decision'],
                isset($payload['note']) ? trim((string) $payload['note']) : null,
            );
        } catch (ValidationException $exception) {
            return response()->json([
                'message' => $exception->validator->errors()->first() ?: 'This campaign order can no longer be reviewed.',
            ], 422);
        }

        $currency = $refund['currency'];
        $message = $payload['decision'] === 'approved'
            ? 'Campaign approved and published as a live task.'
            : 'Campaign rejected. '.$this->money($refund['refund_minor'], $currency).' '.$currency
                .' returned to the top-up wallet; the '.$this->money($refund['retained_minor'], $currency).' '.$currency
                .' service fee is non-refundable.';

        return response()->json([
            'message' => $message,
            'row' => $this->row($decided->load(['user:id,full_name,username,email', 'reviewedBy:id,full_name', 'ad:id,user_campaign_order_id,status,title'])),
            'stats' => $this->stats(),
        ]);
    }

    // -----------------------------------------------------------------------
    // Queries
    // -----------------------------------------------------------------------

    /**
     * @return array<string, string>
     */
    private function filters(Request $request): array
    {
        $filters = [
            'q' => trim((string) $request->query('q', '')),
            'status' => (string) $request->query('status', 'pending'),
            'platform' => strtolower(trim((string) $request->query('platform', ''))),
            'from' => (string) $request->query('from', ''),
            'to' => (string) $request->query('to', ''),
            'sort' => (string) $request->query('sort', 'newest'),
        ];

        if ($filters['status'] !== 'all' && ! in_array($filters['status'], self::STATUSES, true)) {
            $filters['status'] = 'pending';
        }

        if (! array_key_exists($filters['sort'], ['newest' => 1, 'oldest' => 1, 'amount' => 1, 'amount_low' => 1])) {
            $filters['sort'] = 'newest';
        }

        foreach (['from', 'to'] as $key) {
            $filters[$key] = $this->validDate($filters[$key]);
        }

        return $filters;
    }

    /**
     * @param  array<string, string>  $filters
     */
    private function query(array $filters): Builder
    {
        $query = UserCampaignOrder::query()->with([
            'user:id,full_name,username,email',
            'reviewedBy:id,full_name',
            'ad:id,user_campaign_order_id,status,title',
        ]);

        if ($filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }

        if ($filters['platform'] !== '') {
            $query->where('platform', $filters['platform']);
        }

        if ($filters['from'] !== '') {
            $query->where('created_at', '>=', $filters['from'].' 00:00:00');
        }

        if ($filters['to'] !== '') {
            $query->where('created_at', '<=', $filters['to'].' 23:59:59');
        }

        if ($filters['q'] !== '') {
            $term = '%'.$filters['q'].'%';
            $query->where(function (Builder $nested) use ($term, $filters): void {
                $nested->where('campaign_name', 'like', $term)
                    ->orWhere('target_url', 'like', $term)
                    ->orWhere('platform', 'like', $term)
                    ->orWhereHas('user', function (Builder $user) use ($term): void {
                        $user->where('full_name', 'like', $term)
                            ->orWhere('username', 'like', $term)
                            ->orWhere('email', 'like', $term);
                    });

                if (ctype_digit($filters['q'])) {
                    $nested->orWhere('id', (int) $filters['q']);
                }
            });
        }

        match ($filters['sort']) {
            'oldest' => $query->orderBy('created_at')->orderBy('id'),
            'amount' => $query->orderByDesc('total_minor'),
            'amount_low' => $query->orderBy('total_minor'),
            default => $query->orderByDesc('created_at')->orderByDesc('id'),
        };

        return $query;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function stats(): array
    {
        $pending = UserCampaignOrder::query()->where('status', 'pending');
        $since = Carbon::now()->subDays(30);
        $approved = UserCampaignOrder::query()->where('status', 'approved')->where('reviewed_at', '>=', $since);
        $rejected = UserCampaignOrder::query()->where('status', 'rejected')->where('reviewed_at', '>=', $since);

        $refunded = $this->sumSettled($rejected, 'refund_minor');
        $retained = $this->sumSettled(
            UserCampaignOrder::query()->whereIn('status', ['approved', 'rejected'])->where('reviewed_at', '>=', $since),
            'retained_minor',
        );

        return [
            [
                'key' => 'pending',
                'label' => 'Awaiting decision',
                'value' => number_format((clone $pending)->count()),
                'hint' => $this->summarise($pending, 'total_minor'),
                'icon' => '⏳',
            ],
            [
                'key' => 'approved',
                'label' => 'Approved (30 days)',
                'value' => number_format((clone $approved)->count()),
                'hint' => $this->summarise($approved, 'subtotal_minor'),
                'icon' => '✓',
            ],
            [
                'key' => 'rejected',
                'label' => 'Rejected (30 days)',
                'value' => number_format((clone $rejected)->count()),
                'hint' => str_starts_with($refunded, 'Nothing') ? $refunded : $refunded.' refunded',
                'icon' => '⊘',
            ],
            [
                'key' => 'fees',
                'label' => 'Service fees retained',
                'value' => $retained,
                'hint' => 'Approved + rejected, last 30 days',
                'icon' => '₦',
            ],
        ];
    }

    /**
     * @return array<string, int>
     */
    private function statusCounts(): array
    {
        $counts = UserCampaignOrder::query()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        $normalised = [];
        foreach (self::STATUSES as $status) {
            $normalised[$status] = (int) ($counts[$status] ?? 0);
        }
        $normalised['all'] = array_sum($normalised);

        return $normalised;
    }

    /**
     * Totals for a column, grouped by campaign currency: "NGN 12,500.00 · USD 40.00".
     */
    private function summarise(Builder $query, string $column): string
    {
        $rows = (clone $query)
            ->selectRaw('currency, sum('.$column.') as amount_minor')
            ->groupBy('currency')
            ->orderByDesc('amount_minor')
            ->limit(3)
            ->get();

        if ($rows->isEmpty()) {
            return 'Nothing here yet';
        }

        $parts = [];
        foreach ($rows as $row) {
            $parts[] = strtoupper((string) $row->currency).' '.$this->money((int) $row->amount_minor, (string) $row->currency);
        }

        return implode(' · ', $parts);
    }

    /**
     * Refund/retained totals must be split per order (fee is not refunded), so
     * they are summed from the stored amounts rather than a SQL aggregate.
     */
    private function sumSettled(Builder $query, string $column): string
    {
        $totals = [];
        foreach ((clone $query)->get(['id', 'currency', 'debited_currency', 'debited_amount_minor', 'subtotal_minor', 'total_minor', 'service_fee_percent']) as $order) {
            $quote = CampaignOrderRefund::quote($order);
            $currency = $quote['currency'];
            $totals[$currency] = ($totals[$currency] ?? 0) + (int) $quote[$column];
        }

        if ($totals === []) {
            return 'Nothing here yet';
        }

        arsort($totals);
        $parts = [];
        foreach (array_slice($totals, 0, 3, true) as $currency => $minor) {
            $parts[] = $currency.' '.$this->money($minor, (string) $currency);
        }

        return implode(' · ', $parts);
    }

    // -----------------------------------------------------------------------
    // Payloads
    // -----------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function row(UserCampaignOrder $order): array
    {
        $status = (string) $order->status;
        $currency = strtoupper((string) $order->currency);
        $refund = CampaignOrderRefund::quote($order);

        return [
            'id' => (int) $order->id,
            'user' => [
                'id' => (int) $order->user_id,
                'name' => (string) ($order->user?->full_name ?: $order->user?->username ?: 'User #'.$order->user_id),
                'username' => (string) ($order->user?->username ?? ''),
                'email' => (string) ($order->user?->email ?? ''),
                'href' => route('admin.users.show', $order->user_id),
            ],
            'campaign_name' => (string) $order->campaign_name,
            'platform' => (string) $order->platform,
            'platform_label' => $this->platformLabel((string) $order->platform),
            'action' => (string) $order->action,
            'action_label' => $this->actionLabel((string) $order->action),
            'quantity' => (int) $order->quantity,
            'target_url' => (string) ($order->target_url ?? ''),
            'unit_price' => $this->money((int) $order->unit_price_minor, $currency),
            'subtotal' => $this->money((int) $order->subtotal_minor, $currency),
            'fee' => $this->money((int) $order->service_fee_minor, $currency),
            'fee_percent' => (float) $order->service_fee_percent,
            'total' => $this->money((int) $order->total_minor, $currency),
            'currency' => $currency,
            'debited' => $this->money((int) $order->debited_amount_minor, $refund['currency']),
            'debited_currency' => $refund['currency'],
            'status' => $status,
            'status_label' => Str::headline($status === 'pending' ? 'awaiting decision' : $status),
            'status_tone' => $this->statusTone($status),
            'created_at' => $order->created_at?->format('d M Y H:i'),
            'created_ago' => $order->created_at?->diffForHumans(),
            'reviewed_at' => $order->reviewed_at?->format('d M Y H:i'),
            'reviewed_by' => (string) ($order->reviewedBy?->full_name ?? ''),
            'admin_note' => (string) ($order->admin_note ?? ''),
            'refund' => [
                'refund' => $this->money($refund['refund_minor'], $refund['currency']),
                'retained' => $this->money($refund['retained_minor'], $refund['currency']),
                'currency' => $refund['currency'],
            ],
            'ad' => $order->ad ? [
                'id' => (int) $order->ad->id,
                'status' => $order->ad->status instanceof \BackedEnum ? (string) $order->ad->status->value : (string) $order->ad->status,
                'title' => (string) $order->ad->title,
                'href' => route('admin.console.index', ['resource' => 'ads', 'focus' => $order->ad->id]),
            ] : null,
            'can_decide' => $status === 'pending',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(UserCampaignOrder $order): array
    {
        $row = $this->row($order);
        $refund = CampaignOrderRefund::quote($order);

        return array_merge($row, [
            'instructions' => (string) ($order->instructions ?? ''),
            'idempotency_key' => (string) ($order->idempotency_key ?? ''),
            'reviewed_at_full' => $order->reviewed_at?->format('d M Y, H:i'),
            'refunded_at' => $order->refunded_at?->format('d M Y, H:i'),
            'breakdown' => [
                ['label' => 'Unit price', 'value' => $this->money((int) $order->unit_price_minor, strtoupper((string) $order->currency)).' × '.number_format((int) $order->quantity)],
                ['label' => 'Campaign budget', 'value' => $this->money((int) $order->subtotal_minor, strtoupper((string) $order->currency))],
                ['label' => 'Service fee', 'value' => $this->money((int) $order->service_fee_minor, strtoupper((string) $order->currency)).' ('.$this->percent((float) $order->service_fee_percent).')'],
                ['label' => 'Charged total', 'value' => $this->money((int) $order->total_minor, strtoupper((string) $order->currency))],
                ['label' => 'Debited', 'value' => $this->money((int) $order->debited_amount_minor, $refund['currency'])],
            ],
            'refund_note' => $order->status === 'pending'
                ? 'Rejecting returns '.$this->money($refund['refund_minor'], $refund['currency']).' '.$refund['currency']
                    .' to the top-up wallet. The '.$this->money($refund['retained_minor'], $refund['currency']).' '.$refund['currency']
                    .' service fee is non-refundable.'
                : null,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function wallet(UserCampaignOrder $order): ?array
    {
        $wallet = Wallet::query()
            ->where('user_id', $order->user_id)
            ->where('wallet_type', 'topup_fund')
            ->where('currency', (string) $order->debited_currency)
            ->first();

        if (! $wallet) {
            return null;
        }

        $currency = strtoupper((string) $wallet->currency);

        return [
            'currency' => $currency,
            'balance' => $this->money((int) $wallet->balance_minor, $currency),
            'status' => (string) $wallet->status,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function userHistory(UserCampaignOrder $order): array
    {
        $rows = UserCampaignOrder::query()
            ->where('user_id', $order->user_id)
            ->where('status', '!=', 'pending')
            ->get(['id', 'status', 'currency', 'debited_currency', 'debited_amount_minor', 'subtotal_minor', 'total_minor', 'service_fee_percent']);

        $refunded = 0;
        foreach ($rows->where('status', 'rejected') as $rejected) {
            $quote = CampaignOrderRefund::quote($rejected);
            if ($quote['currency'] === (string) $order->debited_currency) {
                $refunded += $quote['refund_minor'];
            }
        }

        return [
            'orders' => UserCampaignOrder::query()->where('user_id', $order->user_id)->count(),
            'pending' => UserCampaignOrder::query()->where('user_id', $order->user_id)->where('status', 'pending')->count(),
            'approved' => $rows->where('status', 'approved')->count(),
            'rejected' => $rows->where('status', 'rejected')->count(),
            'refunded' => $this->money($refunded, (string) $order->debited_currency),
            'currency' => strtoupper((string) $order->debited_currency),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function activity(UserCampaignOrder $order): array
    {
        return AuditLog::query()
            ->where('entity_type', 'user_campaign_order')
            ->where('entity_id', (string) $order->id)
            ->with('adminActor:id,full_name')
            ->latest()
            ->limit(20)
            ->get()
            ->map(fn (AuditLog $log): array => [
                'action' => (string) $log->action,
                'actor' => (string) ($log->adminActor?->full_name ?? 'System'),
                'at' => $log->created_at?->format('d M Y H:i'),
            ])
            ->all();
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /**
     * @return array<string, string>
     */
    private function statusOptions(): array
    {
        return [
            'pending' => 'Awaiting decision',
            'approved' => 'Approved',
            'rejected' => 'Rejected',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function platformOptions(): array
    {
        $platforms = UserCampaignOrder::query()->distinct()->orderBy('platform')->pluck('platform')->all();
        $services = \App\Models\SystemSetting::query()->where('setting_key', 'campaign.services')->first()?->value;
        if (is_array($services)) {
            foreach (array_keys($services) as $platform) {
                $platforms[] = (string) $platform;
            }
        }

        $options = [];
        foreach (array_unique(array_filter(array_map('strtolower', $platforms))) as $platform) {
            $options[$platform] = $this->platformLabel($platform);
        }
        uasort($options, static fn ($a, $b): int => strcasecmp((string) $a, (string) $b));

        return $options;
    }

    private function platformLabel(string $platform): string
    {
        return match (strtolower($platform)) {
            'x', 'twitter' => 'X (Twitter)',
            'whatsapp' => 'WhatsApp',
            'youtube' => 'YouTube',
            'tiktok' => 'TikTok',
            'instagram' => 'Instagram',
            'facebook' => 'Facebook',
            'telegram' => 'Telegram',
            'others', 'other' => 'Other platforms',
            '' => 'Platform',
            default => Str::headline($platform),
        };
    }

    private function actionLabel(string $action): string
    {
        return match (strtolower($action)) {
            'followers', 'follower' => 'Followers',
            'subscribers' => 'Subscribers',
            'likes' => 'Likes',
            'page_like' => 'Page likes',
            'post_share' => 'Post shares',
            'join' => 'Channel joins',
            'channel' => 'WhatsApp channel follows',
            'visit' => 'Website visits',
            'register' => 'Registrations',
            '' => 'Action',
            default => Str::headline($action),
        };
    }

    private function statusTone(string $status): string
    {
        return match ($status) {
            'approved' => 'green',
            'pending' => 'gold',
            'rejected' => 'red',
            default => 'muted',
        };
    }

    private function percent(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.').'%';
    }

    private function money(int $minor, string $currency): string
    {
        $currency = strtoupper($currency !== '' ? $currency : 'NGN');

        return number_format(CurrencyMinorUnits::fromMinor($minor, $currency), CurrencyMinorUnits::precision($currency));
    }

    private function validDate(string $value): string
    {
        if ($value === '') {
            return '';
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return '';
        }
    }

    private function authorizeAccess(): void
    {
        $role = Auth::guard('admin')->user()?->role;
        abort_unless(AdminPermissions::allows($role, self::AREA), 403);
    }
}
