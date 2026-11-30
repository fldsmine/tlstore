<?php

namespace App\Features\Admin\Http\Controllers\Web;

use App\Application\Actions\Moderation\SettleWithdrawal;
use App\Application\Money\CurrencyMinorUnits;
use App\Enums\WithdrawalRequestStatus;
use App\Models\AuditLog;
use App\Models\WithdrawalOption;
use App\Models\WithdrawalRequest;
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
 * Dedicated withdrawals workspace that replaced the generic
 * `/admin/modules/withdrawal-moderation` CRUD screen.
 *
 * The page is a single shell; the queue, the request drawer and the settlement
 * actions all talk to the JSON endpoints below. Settlement itself stays the
 * domain action (SettleWithdrawal): it owns the ledger reservation/release,
 * the user notification, the Telegram job and the audit entry.
 */
final class WithdrawalAdminController
{
    /** Finance staff settle payouts; moderators and content admins never did. */
    private const AREA = 'withdrawals';

    private const PER_PAGE = [25, 50, 100];

    private const STATUSES = ['pending', 'processing', 'paid', 'rejected', 'failed', 'cancelled'];

    public function __construct(private readonly SettleWithdrawal $settleWithdrawal) {}

    public function index(): View
    {
        $this->authorizeAccess();

        return view('admin.withdrawals.index', [
            'title' => 'Withdrawals',
            'admin' => Auth::guard('admin')->user(),
            'statuses' => $this->statusOptions(),
            'methods' => $this->methodOptions(),
            'currencies' => $this->currencyOptions(),
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $this->authorizeAccess();

        $filters = $this->filters($request);
        $perPage = (int) $request->query('per_page', self::PER_PAGE[0]);
        $perPage = in_array($perPage, self::PER_PAGE, true) ? $perPage : self::PER_PAGE[0];
        $page = max(1, (int) $request->query('page', 1));

        $paginator = $this->query($filters)
            ->paginate($perPage, ['*'], 'page', $page)
            ->withQueryString();

        $rows = [];
        foreach ($paginator->items() as $withdrawal) {
            $rows[] = $this->row($withdrawal);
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

    public function show(int $withdrawal): JsonResponse
    {
        $this->authorizeAccess();

        $record = WithdrawalRequest::query()
            ->with([
                'user:id,full_name,username,email,country_code',
                'option:id,name,option_id,description,fields,currency',
                'wallet:id,user_id,wallet_type,currency,balance_minor,status',
                'userSubscription.plan:id,name,plan_key',
                'processedByAdmin:id,full_name,email',
            ])
            ->findOrFail($withdrawal);

        $ledger = $record->ledgerEntries()
            ->orderBy('id')
            ->get()
            ->map(fn ($entry): array => [
                'id' => (int) $entry->id,
                'type' => (string) ($entry->entry_type ?? ''),
                'label' => Str::headline((string) ($entry->entry_type ?? 'entry')),
                'direction' => $entry->direction instanceof \BackedEnum ? (string) $entry->direction->value : (string) $entry->direction,
                'amount' => $this->money((int) $entry->amount_minor, (string) $record->currency),
                'status' => $entry->status instanceof \BackedEnum ? (string) $entry->status->value : (string) $entry->status,
                'description' => (string) ($entry->description ?? ''),
                'posted_at' => $entry->posted_at?->format('d M Y H:i'),
            ])
            ->values()
            ->all();

        $activity = AuditLog::query()
            ->where('entity_type', 'withdrawal_request')
            ->where('entity_id', (string) $record->id)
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

        $userHistory = $record->user
            ? WithdrawalRequest::query()->where('user_id', $record->user_id)
                ->selectRaw('count(*) as total, sum(case when status = ? then 1 else 0 end) as pending', ['pending'])
                ->first()
            : null;

        return response()->json([
            'request' => $this->detail($record),
            'ledger' => $ledger,
            'activity' => $activity,
            'context' => [
                'user_withdrawals' => (int) ($userHistory->total ?? 0),
                'user_pending' => (int) ($userHistory->pending ?? 0),
                'wallet_balance' => $record->wallet
                    ? $this->money((int) $record->wallet->balance_minor, (string) ($record->wallet->currency ?: $record->currency))
                    : null,
            ],
        ]);
    }

    public function settle(Request $request, int $withdrawal): JsonResponse
    {
        $this->authorizeAccess();

        $payload = $request->validate([
            'decision' => ['required', 'in:paid,rejected'],
            'provider_reference' => ['nullable', 'string', 'max:191'],
            'reason' => ['nullable', 'string', 'max:2000', 'required_if:decision,rejected'],
            'confirm' => ['accepted'],
        ]);

        $record = WithdrawalRequest::query()->findOrFail($withdrawal);
        $admin = Auth::guard('admin')->user();

        try {
            $settled = $this->settleWithdrawal->handle(
                $admin,
                $record,
                (string) $payload['decision'],
                isset($payload['provider_reference']) ? trim((string) $payload['provider_reference']) : null,
                isset($payload['reason']) ? trim((string) $payload['reason']) : null,
            );
        } catch (ValidationException $exception) {
            return response()->json([
                'message' => $exception->validator->errors()->first() ?: 'This withdrawal can no longer be settled.',
            ], 422);
        }

        return response()->json([
            'message' => $payload['decision'] === 'paid'
                ? 'Withdrawal marked as paid. The user has been notified.'
                : 'Withdrawal rejected and the reserved funds were released.',
            'row' => $this->row($settled->load(['user:id,full_name,username,email', 'option:id,name,option_id,currency', 'wallet:id,wallet_type,currency', 'processedByAdmin:id,full_name'])),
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
            'method' => (string) $request->query('method', ''),
            'currency' => trim((string) $request->query('currency', '')),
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
        $query = WithdrawalRequest::query()->with([
            'user:id,full_name,username,email',
            'option:id,name,option_id,currency',
            'wallet:id,wallet_type,currency,balance_minor',
            'processedByAdmin:id,full_name',
        ]);

        if ($filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }

        if ($filters['method'] !== '') {
            $query->where('withdrawal_option_id', (int) $filters['method']);
        }

        if ($filters['currency'] !== '') {
            $query->whereRaw('UPPER(currency) = ?', [strtoupper($filters['currency'])]);
        }

        if ($filters['from'] !== '') {
            $query->where('requested_at', '>=', $filters['from'].' 00:00:00');
        }

        if ($filters['to'] !== '') {
            $query->where('requested_at', '<=', $filters['to'].' 23:59:59');
        }

        if ($filters['q'] !== '') {
            $term = '%'.$filters['q'].'%';
            $query->where(function (Builder $nested) use ($term, $filters): void {
                $nested->where('provider_reference', 'like', $term)
                    ->orWhere('idempotency_key', 'like', $term)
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
            'oldest' => $query->orderBy('requested_at')->orderBy('id'),
            'amount' => $query->orderByDesc('amount_minor'),
            'amount_low' => $query->orderBy('amount_minor'),
            default => $query->orderByDesc('requested_at')->orderByDesc('id'),
        };

        return $query;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function stats(): array
    {
        $pending = WithdrawalRequest::query()->where('status', 'pending');
        $since = Carbon::now()->subDays(30);
        $settled = WithdrawalRequest::query()->whereIn('status', ['paid', 'rejected'])->where('processed_at', '>=', $since);

        return [
            [
                'key' => 'pending',
                'label' => 'Awaiting decision',
                'value' => number_format((clone $pending)->count()),
                'hint' => $this->summarise((clone $pending)),
                'icon' => '↙',
            ],
            [
                'key' => 'processing',
                'label' => 'In progress',
                'value' => number_format(WithdrawalRequest::query()->whereIn('status', ['processing', 'failed'])->count()),
                'hint' => 'Processing or failed payouts',
                'icon' => '◷',
            ],
            [
                'key' => 'paid',
                'label' => 'Paid (30 days)',
                'value' => number_format(WithdrawalRequest::query()->where('status', 'paid')->where('processed_at', '>=', $since)->count()),
                'hint' => $this->summarise(WithdrawalRequest::query()->where('status', 'paid')->where('processed_at', '>=', $since), true),
                'icon' => '✓',
            ],
            [
                'key' => 'rejected',
                'label' => 'Rejected (30 days)',
                'value' => number_format((clone $settled)->where('status', 'rejected')->count()),
                'hint' => $this->summarise(WithdrawalRequest::query()->where('status', 'rejected')->where('processed_at', '>=', $since)),
                'icon' => '⊘',
            ],
        ];
    }

    /**
     * @return array<string, int>
     */
    private function statusCounts(): array
    {
        $counts = WithdrawalRequest::query()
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
     * Pending/settled totals grouped by currency: "NGN 1,250.00 · USD 40.00".
     */
    private function summarise(Builder $query, bool $net = false): string
    {
        $rows = (clone $query)
            ->selectRaw('currency, sum(amount_minor) as amount_minor, sum(fee_minor) as fee_minor, count(*) as total')
            ->groupBy('currency')
            ->orderByDesc('amount_minor')
            ->limit(3)
            ->get();

        if ($rows->isEmpty()) {
            return 'Nothing here yet';
        }

        $parts = [];
        foreach ($rows as $row) {
            $minor = (int) $row->amount_minor - ($net ? (int) $row->fee_minor : 0);
            $parts[] = strtoupper((string) $row->currency).' '.$this->money(max(0, $minor), (string) $row->currency);
        }

        return implode(' · ', $parts);
    }

    // -----------------------------------------------------------------------
    // Payloads
    // -----------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function row(WithdrawalRequest $withdrawal): array
    {
        $status = $withdrawal->status instanceof WithdrawalRequestStatus
            ? $withdrawal->status->value
            : (string) $withdrawal->status;
        $currency = strtoupper((string) $withdrawal->currency);
        $fee = (int) $withdrawal->fee_minor;
        $amount = (int) $withdrawal->amount_minor;

        return [
            'id' => (int) $withdrawal->id,
            'user' => [
                'id' => (int) $withdrawal->user_id,
                'name' => (string) ($withdrawal->user?->full_name ?: $withdrawal->user?->username ?: 'User #'.$withdrawal->user_id),
                'username' => (string) ($withdrawal->user?->username ?? ''),
                'email' => (string) ($withdrawal->user?->email ?? ''),
                'href' => route('admin.users.show', $withdrawal->user_id),
            ],
            'amount' => $this->money($amount, $currency),
            'fee' => $this->money($fee, $currency),
            'payout' => $this->money(max(0, $amount - $fee), $currency),
            'currency' => $currency,
            'method' => (string) ($withdrawal->option?->name ?? 'Method #'.$withdrawal->withdrawal_option_id),
            'method_key' => (string) ($withdrawal->option?->option_id ?? ''),
            'wallet' => $this->walletLabel($withdrawal),
            'status' => $status,
            'status_label' => Str::headline($status),
            'status_tone' => $this->statusTone($status),
            'requested_at' => $withdrawal->requested_at?->format('d M Y H:i'),
            'requested_ago' => $withdrawal->requested_at?->diffForHumans(),
            'processed_at' => $withdrawal->processed_at?->format('d M Y H:i'),
            'processed_by' => (string) ($withdrawal->processedByAdmin?->full_name ?? ''),
            'provider_reference' => (string) ($withdrawal->provider_reference ?? ''),
            'failure_reason' => (string) ($withdrawal->failure_reason ?? ''),
            'can_settle' => $status === 'pending',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(WithdrawalRequest $withdrawal): array
    {
        $row = $this->row($withdrawal);
        $plans = $withdrawal->package_withdrawal_terms_snapshot;
        $details = is_array($withdrawal->payout_details) ? $withdrawal->payout_details : [];
        $labels = $this->payoutFieldLabels($withdrawal);

        $payout = [];
        foreach ($details as $key => $value) {
            if (is_array($value)) {
                $value = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }

            $payout[] = [
                'key' => (string) $key,
                'label' => $labels[(string) $key] ?? Str::headline((string) $key),
                'value' => (string) $value,
            ];
        }

        return array_merge($row, [
            'wallet_type' => $this->walletLabel($withdrawal),
            'wallet_balance' => $withdrawal->wallet
                ? $this->money((int) $withdrawal->wallet->balance_minor, strtoupper((string) $withdrawal->wallet->currency))
                : null,
            'subscription' => $withdrawal->userSubscription?->plan
                ? [
                    'plan' => (string) $withdrawal->userSubscription->plan->name,
                    'key' => (string) $withdrawal->userSubscription->plan->plan_key,
                    'status' => $withdrawal->userSubscription->status instanceof \BackedEnum
                        ? (string) $withdrawal->userSubscription->status->value
                        : (string) $withdrawal->userSubscription->status,
                ]
                : null,
            'payout_details' => $payout,
            'withdrawal_terms' => is_array($plans) ? $plans : null,
            'requested_at_full' => $withdrawal->requested_at?->format('d M Y, H:i'),
            'processed_at_full' => $withdrawal->processed_at?->format('d M Y, H:i'),
            'idempotency_key' => (string) ($withdrawal->idempotency_key ?? ''),
            'note' => $withdrawal->status instanceof WithdrawalRequestStatus && $withdrawal->status === WithdrawalRequestStatus::Pending
                ? 'Marking paid posts the reservation and notifies the user. Rejecting releases the reserved funds back to the wallet.'
                : null,
        ]);
    }

    /**
     * Human labels for the method's configured payout fields.
     *
     * @return array<string, string>
     */
    private function payoutFieldLabels(WithdrawalRequest $withdrawal): array
    {
        $labels = [
            'bank_name' => 'Bank',
            'bank' => 'Bank',
            'account_number' => 'Account number',
            'account_name' => 'Account name',
            'phone_number' => 'Phone number',
            'provider' => 'Provider',
            'paypal_email' => 'PayPal email',
        ];

        $fields = $withdrawal->option?->fields;
        if (is_array($fields)) {
            foreach ($fields as $field) {
                $key = is_array($field) ? (string) ($field['key'] ?? '') : (string) $field;
                if ($key !== '' && ! isset($labels[$key])) {
                    $labels[$key] = is_array($field) && isset($field['label']) ? (string) $field['label'] : Str::headline($key);
                }
            }
        }

        return $labels;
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
            'processing' => 'Processing',
            'paid' => 'Paid',
            'rejected' => 'Rejected',
            'failed' => 'Failed',
            'cancelled' => 'Cancelled',
        ];
    }

    /**
     * @return array<int, string>
     */
    private function methodOptions(): array
    {
        return WithdrawalOption::query()->orderBy('order')->orderBy('name')->pluck('name', 'id')->all();
    }

    /**
     * @return array<int, string>
     */
    private function currencyOptions(): array
    {
        return WithdrawalRequest::query()->distinct()->orderBy('currency')->pluck('currency', 'currency')
            ->map(static fn ($currency): string => strtoupper((string) $currency))
            ->all();
    }

    private function statusTone(string $status): string
    {
        return match ($status) {
            'paid' => 'green',
            'pending', 'processing' => 'gold',
            'rejected', 'failed', 'cancelled' => 'red',
            default => 'muted',
        };
    }

    private function walletLabel(WithdrawalRequest $withdrawal): string
    {
        $type = $withdrawal->wallet?->wallet_type;
        $type = $type instanceof \BackedEnum ? (string) $type->value : (string) ($type ?? '');

        return match ($type) {
            'share' => 'Share wallet',
            'review_group_b' => 'Play Store review wallet',
            'review_group_c' => 'Apple Store review wallet',
            'referral' => 'Referral wallet',
            'bonus' => 'Bonus wallet',
            'topup_fund' => 'Top-up fund wallet',
            '' => 'Wallet',
            default => Str::headline($type).' wallet',
        };
    }

    private function money(int $minor, string $currency): string
    {
        $currency = strtoupper($currency !== '' ? $currency : 'USD');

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
