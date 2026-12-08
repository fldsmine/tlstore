<?php

namespace App\Features\Admin\Http\Controllers\Web;

use App\Application\Actions\Moderation\AutoPayWithdrawal;
use App\Application\Actions\Moderation\MarkWithdrawalsProcessing;
use App\Application\Actions\Moderation\RefreshWithdrawalPayoutStatus;
use App\Application\Actions\Moderation\SettleWithdrawal;
use App\Application\Export\WithdrawalPaymentSheet;
use App\Application\Money\CurrencyMinorUnits;
use App\Application\Withdrawals\PayoutInstruction;
use App\Application\Withdrawals\WithdrawalProviders;
use App\Enums\WithdrawalRequestStatus;
use App\Models\Admin;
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

    /**
     * How many requests one "Auto pay all" run attempts.
     *
     * Each payout is several provider calls (onboarding the first time), and a
     * PHP request has to finish inside the web timeout. The rest are reported
     * back, so the operator runs it again rather than the batch dying half-way.
     */
    private const MAX_AUTO_PAY = 10;

    /** Batch endpoints accept a page's worth of selections, not a whole table. */
    private const MAX_SELECTION = 100;

    public function __construct(
        private readonly SettleWithdrawal $settleWithdrawal,
        private readonly MarkWithdrawalsProcessing $markProcessing,
        private readonly AutoPayWithdrawal $autoPayWithdrawal,
        private readonly RefreshWithdrawalPayoutStatus $refreshPayoutStatus,
        private readonly WithdrawalProviders $providers,
        private readonly WithdrawalPaymentSheet $paymentSheet,
    ) {}

    public function index(): View
    {
        $this->authorizeAccess();

        return view('admin.withdrawals.index', [
            'title' => 'Withdrawals',
            'admin' => Auth::guard('admin')->user(),
            'statuses' => $this->statusOptions(),
            'methods' => $this->methodOptions(),
            'currencies' => $this->currencyOptions(),
            'autoPay' => $this->autoPayMeta(),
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
            'auto_pay' => $this->autoPayMeta(),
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
    // Batch payout actions
    // -----------------------------------------------------------------------

    /**
     * Mark selected pending requests as `processing` — "finance is paying this".
     * The money has not moved and the reservation is untouched.
     */
    public function bulkProcessing(Request $request): JsonResponse
    {
        $this->authorizeAccess();

        $result = $this->markProcessing->handle($this->admin(), $this->selectedIds($request));

        return response()->json([
            'message' => $this->bulkMessage($result['updated'], $result['skipped'], 'moved to processing'),
            'updated' => $result['updated'],
            'skipped' => $result['skipped'],
            'rows' => $this->rowsByIds($result['updated']),
            'stats' => $this->stats(),
            'status_counts' => $this->statusCounts(),
        ]);
    }

    /**
     * Reject selected requests. Each one is settled through the domain action,
     * so the reserved funds go back to the wallet exactly as a single rejection.
     */
    public function bulkReject(Request $request): JsonResponse
    {
        $this->authorizeAccess();

        $payload = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_SELECTION],
            'ids.*' => ['integer'],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        $admin = $this->admin();
        $reason = trim((string) $payload['reason']);
        $updated = [];
        $skipped = [];

        foreach ($this->normaliseIds($payload['ids']) as $id) {
            $record = WithdrawalRequest::query()->find($id);

            if ($record === null) {
                $skipped[] = ['id' => $id, 'reason' => 'This request no longer exists.'];

                continue;
            }

            if (! in_array($this->statusValue($record), ['pending', 'processing'], true)) {
                $skipped[] = ['id' => $id, 'reason' => 'Only an open request can be rejected.'];

                continue;
            }

            try {
                $this->settleWithdrawal->handle($admin, $record, 'rejected', null, $reason);
                $updated[] = $id;
            } catch (ValidationException $exception) {
                $skipped[] = ['id' => $id, 'reason' => (string) ($exception->validator->errors()->first() ?: 'This request could not be rejected.')];
            }
        }

        return response()->json([
            'message' => $this->bulkMessage($updated, $skipped, 'rejected and refunded'),
            'updated' => $updated,
            'skipped' => $skipped,
            'rows' => $this->rowsByIds($updated),
            'stats' => $this->stats(),
            'status_counts' => $this->statusCounts(),
        ]);
    }

    /**
     * Mark selected open requests as paid — the batch behind "I have already
     * sent these transfers".
     *
     * Each one is settled through the domain action, so a batch of twelve posts
     * twelve reservations, notifies twelve members and writes twelve audit
     * entries, exactly as twelve single clicks would. A request that is no longer
     * open is skipped with its reason instead of failing the whole run.
     */
    public function bulkPaid(Request $request): JsonResponse
    {
        $this->authorizeAccess();

        $payload = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_SELECTION],
            'ids.*' => ['integer'],
            'provider_reference' => ['nullable', 'string', 'max:191'],
        ]);

        $admin = $this->admin();
        $reference = trim((string) ($payload['provider_reference'] ?? ''));
        $updated = [];
        $skipped = [];

        foreach ($this->normaliseIds($payload['ids']) as $id) {
            $record = WithdrawalRequest::query()->find($id);

            if ($record === null) {
                $skipped[] = ['id' => $id, 'reason' => 'This request no longer exists.'];

                continue;
            }

            if (! in_array($this->statusValue($record), ['pending', 'processing'], true)) {
                $skipped[] = ['id' => $id, 'reason' => 'Only an open request can be marked paid.'];

                continue;
            }

            try {
                $this->settleWithdrawal->handle($admin, $record, 'paid', $reference !== '' ? $reference : null, null);
                $updated[] = $id;
            } catch (ValidationException $exception) {
                $skipped[] = ['id' => $id, 'reason' => (string) ($exception->validator->errors()->first() ?: 'This request could not be marked paid.')];
            }
        }

        return response()->json([
            'message' => $this->bulkMessage($updated, $skipped, 'marked paid'),
            'updated' => $updated,
            'skipped' => $skipped,
            'rows' => $this->rowsByIds($updated),
            'stats' => $this->stats(),
            'status_counts' => $this->statusCounts(),
        ]);
    }

    /**
     * Download selected requests' payment details as an Excel workbook, then —
     * when asked — move them forward in the same click:
     *
     *   `mark=none`        a plain export (records, audit only);
     *   `mark=processing`  the pending ones become `processing`;
     *   `mark=paid`        the processing ones are marked paid.
     *
     * The workbook is built before any status changes, so a failure to build
     * cannot leave the console claiming a batch was handed to finance. POST (not
     * GET) because the same call changes statuses and must carry the CSRF token.
     */
    public function download(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $this->authorizeAccess();

        $payload = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:300'],
            'ids.*' => ['integer'],
            'mark' => ['nullable', 'in:none,processing,paid'],
        ]);

        $mark = (string) ($payload['mark'] ?? 'none');
        $admin = $this->admin();
        $ids = $this->normaliseIds($payload['ids']);

        $records = WithdrawalRequest::query()
            ->with(['user:id,full_name,username,email,country_code', 'option:id,name,option_id,currency'])
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->get();

        $rows = collect();
        $skipped = [];

        foreach ($records as $record) {
            $status = $this->statusValue($record);
            $currency = strtoupper((string) $record->currency);

            if (PayoutInstruction::railFor($record) !== 'bank_transfer') {
                $skipped[] = ['id' => (int) $record->id, 'reason' => 'Not a bank transfer request, so it is not in the payout sheet.'];

                continue;
            }

            if ($currency !== 'NGN') {
                $skipped[] = ['id' => (int) $record->id, 'reason' => 'Only NGN requests are in the payout sheet (this one is '.$currency.').'];

                continue;
            }

            if ($mark === 'processing' && $status !== 'pending') {
                $skipped[] = ['id' => (int) $record->id, 'reason' => 'Only a pending request can be marked processing.'];

                continue;
            }

            if ($mark === 'paid' && $status !== 'processing') {
                $skipped[] = ['id' => (int) $record->id, 'reason' => 'Only a processing request can be marked paid from a download.'];

                continue;
            }

            $rows->push($record);
        }

        if ($rows->isEmpty()) {
            return response()->json([
                'message' => 'Nothing in that selection can be paid: '.($skipped[0]['reason'] ?? 'no bank transfer requests were selected.'),
                'skipped' => $skipped,
            ], 422);
        }

        $filename = $this->paymentSheet->filename($mark === 'none' ? 'export' : $mark, $rows->count());
        $bytes = $this->paymentSheet->build($rows, $skipped)->toString();

        $marked = [];
        if ($mark === 'processing') {
            $result = $this->markProcessing->handle($admin, $rows->pluck('id')->map(fn ($id): int => (int) $id)->all());
            $marked = $result['updated'];
            $skipped = array_merge($skipped, $result['skipped']);
        } elseif ($mark === 'paid') {
            foreach ($rows as $record) {
                try {
                    $this->settleWithdrawal->handle($admin, $record, 'paid', null, null);
                    $marked[] = (int) $record->id;
                } catch (ValidationException $exception) {
                    $skipped[] = ['id' => (int) $record->id, 'reason' => (string) ($exception->validator->errors()->first() ?: 'This request could not be marked paid.')];
                }
            }
        }

        AuditLog::query()->create([
            'actor_admin_id' => $admin->id,
            'action' => $mark === 'none' ? 'withdrawal.exported' : 'withdrawal.exported_and_'.$mark,
            'entity_type' => 'withdrawal_batch',
            'entity_id' => $filename,
            'after_values' => [
                'ids' => $rows->pluck('id')->map(fn ($id): int => (int) $id)->all(),
                'marked' => $marked,
                'skipped' => array_column($skipped, 'id'),
                'rows' => $rows->count(),
                'mark' => $mark,
            ],
            'created_at' => now(),
        ]);

        return response($bytes, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Content-Length' => (string) strlen($bytes),
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'X-Download-Filename' => $filename,
            'X-Withdrawal-Rows' => (string) $rows->count(),
            'X-Withdrawal-Marked' => (string) count($marked),
            'X-Withdrawal-Skipped' => (string) count($skipped),
        ]);
    }

    /** Pay one processing request through the active payout provider. */
    public function autoPay(int $withdrawal): JsonResponse
    {
        $this->authorizeAccess();

        $record = WithdrawalRequest::query()->findOrFail($withdrawal);
        $result = $this->autoPayWithdrawal->handle($this->admin(), $record);

        return response()->json([
            'message' => $result['paid']
                ? 'Payout released. '.$result['message']
                : 'Auto pay did not release a payout. '.$result['message'],
            'result' => $result,
            'row' => $this->rowsByIds([$result['id']])[0] ?? null,
            'stats' => $this->stats(),
            'status_counts' => $this->statusCounts(),
        ]);
    }

    /**
     * Pay every selected processing request, up to {@see self::MAX_AUTO_PAY}.
     *
     * A refusal never aborts the run: each request is attempted on its own, so a
     * member with an unusable bank account cannot stop the rest of the batch.
     */
    public function autoPayAll(Request $request): JsonResponse
    {
        $this->authorizeAccess();

        $payload = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_SELECTION],
            'ids.*' => ['integer'],
        ]);

        if (! $this->providers->enabled()) {
            return response()->json([
                'message' => 'Automatic payouts are switched off in System settings → Withdrawals.',
                'results' => [],
            ], 422);
        }

        $ids = $this->normaliseIds($payload['ids']);
        $admin = $this->admin();

        $candidates = WithdrawalRequest::query()
            ->with(['user:id,full_name,username,email,country_code', 'option:id,name,option_id,currency'])
            ->whereIn('id', $ids)
            ->where('status', 'processing')
            ->orderBy('id')
            ->get();

        $batch = $candidates->take(self::MAX_AUTO_PAY);
        $deferred = $candidates->slice(self::MAX_AUTO_PAY)->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();

        $results = [];
        $paid = 0;

        foreach ($batch as $record) {
            $result = $this->autoPayWithdrawal->handle($admin, $record);
            $results[] = $result;

            if ($result['paid']) {
                $paid++;
            }
        }

        $attempted = $batch->count();
        $message = $attempted === 0
            ? 'None of the selected requests is in processing, so nothing was sent.'
            : sprintf('Auto pay: %d of %d paid.', $paid, $attempted);

        if ($deferred !== []) {
            $message .= ' '.count($deferred).' left for the next run.';
        }

        return response()->json([
            'message' => $message,
            'results' => $results,
            'paid' => $paid,
            'attempted' => $attempted,
            'deferred' => $deferred,
            'rows' => $this->rowsByIds($ids),
            'stats' => $this->stats(),
            'status_counts' => $this->statusCounts(),
        ]);
    }

    /** Pull the provider's latest answer for a payout that was already released. */
    public function payoutStatus(int $withdrawal): JsonResponse
    {
        $this->authorizeAccess();

        $record = WithdrawalRequest::query()->findOrFail($withdrawal);
        $payout = $this->refreshPayoutStatus->handle($this->admin(), $record);

        return response()->json([
            'message' => $payout['message'],
            'payout' => $payout,
            'row' => $this->rowsByIds([(int) $record->id])[0] ?? null,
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
        $auto = $this->autoPayState($withdrawal, $status);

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
            'auto' => [
                'provider' => (string) ($withdrawal->auto_provider ?? ''),
                'status' => (string) ($withdrawal->auto_pay_status ?? ''),
                'reference' => (string) ($withdrawal->auto_pay_reference ?? ''),
                'message' => (string) ($withdrawal->auto_pay_message ?? ''),
                'attempts' => (int) ($withdrawal->auto_pay_attempts ?? 0),
                'attempted_at' => $withdrawal->auto_pay_attempted_at?->format('d M Y H:i'),
            ],
            // Both open states can still be paid or rejected; `pending` can also
            // be claimed as `processing`, and `processing` can be auto paid.
            'can_settle' => in_array($status, ['pending', 'processing'], true),
            'can_process' => $status === 'pending',
            'can_auto_pay' => $auto['available'],
            'auto_pay_reason' => $auto['reason'],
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
            'note' => match (true) {
                $withdrawal->status === WithdrawalRequestStatus::Pending => 'Marking paid posts the reservation and notifies the user. Rejecting releases the reserved funds back to the wallet.',
                $withdrawal->status === WithdrawalRequestStatus::Processing => 'This payout is in progress. Auto pay sends it to the active provider; a refusal keeps it here with the provider\'s reason.',
                default => null,
            },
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

    // -----------------------------------------------------------------------
    // Batch helpers
    // -----------------------------------------------------------------------

    private function admin(): Admin
    {
        /** @var Admin $admin */
        $admin = Auth::guard('admin')->user();

        return $admin;
    }

    private function statusValue(WithdrawalRequest $withdrawal): string
    {
        return $withdrawal->status instanceof WithdrawalRequestStatus
            ? $withdrawal->status->value
            : (string) $withdrawal->status;
    }

    /**
     * Whether auto pay can run for this request, and the sentence to show when
     * it cannot. Only `processing` requests are offered it: `pending` has not
     * been claimed by finance yet.
     *
     * @return array{available: bool, reason: ?string, provider: ?string}
     */
    private function autoPayState(WithdrawalRequest $withdrawal, string $status): array
    {
        if ($status !== 'processing') {
            return [
                'available' => false,
                'reason' => 'Only a processing request can be paid automatically.',
                'provider' => null,
            ];
        }

        $check = $this->providers->check($withdrawal);

        return [
            'available' => (bool) $check['ok'],
            'reason' => $check['reason'],
            'provider' => $check['provider'],
        ];
    }

    /** What the console needs to know about auto pay before it offers it. */
    private function autoPayMeta(): array
    {
        $active = $this->providers->active();

        return [
            'enabled' => $this->providers->enabled(),
            'available' => $active !== null,
            'provider' => $active?->label(),
            'provider_key' => $active?->key(),
            'configured' => $this->providers->configuredLabels(),
            'max_batch' => self::MAX_AUTO_PAY,
            'rules' => 'Bank transfer · NGN only',
        ];
    }

    /**
     * @return list<int>
     *
     * @throws ValidationException when nothing usable was selected
     */
    private function selectedIds(Request $request): array
    {
        $payload = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_SELECTION],
            'ids.*' => ['integer'],
        ]);

        $ids = $this->normaliseIds($payload['ids']);

        if ($ids === []) {
            throw ValidationException::withMessages(['ids' => 'Select at least one request.']);
        }

        return $ids;
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return list<int>
     */
    private function normaliseIds(array $ids): array
    {
        return collect($ids)
            ->map(static fn ($id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * The rows for a set of ids, in the order they were given.
     *
     * @param  list<int>  $ids
     * @return list<array<string, mixed>>
     */
    private function rowsByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $records = WithdrawalRequest::query()
            ->with([
                'user:id,full_name,username,email,country_code',
                'option:id,name,option_id,currency',
                'wallet:id,wallet_type,currency',
                'processedByAdmin:id,full_name',
            ])
            ->whereIn('id', $ids)
            ->get()
            ->keyBy(static fn (WithdrawalRequest $record): int => (int) $record->id);

        $rows = [];
        foreach ($ids as $id) {
            $record = $records->get($id);

            if ($record !== null) {
                $rows[] = $this->row($record);
            }
        }

        return $rows;
    }

    /**
     * @param  list<int>  $updated
     * @param  list<array{id: int, reason: string}>  $skipped
     */
    private function bulkMessage(array $updated, array $skipped, string $verb): string
    {
        $count = count($updated);
        $message = $count === 0
            ? 'Nothing was changed'
            : $count.' request'.($count === 1 ? '' : 's').' '.$verb;
        $message .= '.';

        if ($skipped !== []) {
            $message .= ' '.count($skipped).' skipped: '.$skipped[0]['reason'];
        }

        return $message;
    }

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
