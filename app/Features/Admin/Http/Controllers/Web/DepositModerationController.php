<?php

namespace App\Features\Admin\Http\Controllers\Web;

use App\Application\Actions\Moderation\DecideManualDeposit;
use App\Application\Money\CurrencyMinorUnits;
use App\Features\Admin\Support\AdminPermissions;
use App\Features\Admin\Support\ProofPreview;
use App\Models\Admin;
use App\Models\ManualDepositSubmission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Standalone manual-deposit queue, replacing `/admin/modules/deposit-moderation`.
 *
 * Approving credits the user's top-up wallet and notifies them; rejecting marks
 * the payment intent failed and notifies them with the reason. Both notifications
 * are created by DecideManualDeposit and delivered (push/email) by the
 * Notification observer.
 */
final class DepositModerationController
{
    private const AREA = 'moderation.deposits';

    public const STATUSES = [
        'submitted' => 'Awaiting review',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
    ];

    public const SORTS = ['oldest', 'newest', 'amount'];

    public function index(): View
    {
        $this->authorizeAccess();

        return view('admin.deposits.index', [
            'title' => 'Manual deposits',
            'statuses' => self::STATUSES,
            'stats' => $this->stats(),
            'queue' => [
                'kind' => 'deposit',
                'eyebrow' => 'Finance',
                'heading' => 'Manual deposits',
                'subtitle' => 'Verify bank-transfer proofs, credit the top-up wallet on approval and notify the user on every decision.',
                'icon' => '₦',
                'search_placeholder' => 'Search user, email, bank reference or deposit number…',
                'empty_title' => 'No deposits match these filters',
                'empty_copy' => 'Clear the filters or switch the status chip to see decided deposits.',
                'approve_label' => 'Approve & credit',
                'reject_label' => 'Reject deposit',
                'endpoints' => [
                    'data' => route('admin.deposits.data'),
                    'show' => route('admin.deposits.show', ['deposit' => '__id__']),
                    'decide' => route('admin.deposits.decide', ['deposit' => '__id__']),
                ],
                'statuses' => self::STATUSES,
                'sorts' => ['oldest' => 'Oldest first', 'newest' => 'Newest first', 'amount' => 'Largest amount'],
                'filter_selects' => [[
                    'key' => 'currency',
                    'label' => 'Currency',
                    'options' => ['' => 'All currencies'] + $this->currencyOptions(),
                ]],
                'reason_codes' => [],
            ],
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $this->authorizeAccess();

        $filters = $this->filters($request);
        $query = ManualDepositSubmission::query()
            ->with(['user:id,full_name,username,email', 'paymentIntent:id,provider,provider_reference,status', 'reviewedByAdmin:id,full_name']);

        if ($filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }
        if ($filters['currency'] !== '') {
            $query->where('currency', $filters['currency']);
        }
        if ($filters['q'] !== '') {
            $term = '%'.$filters['q'].'%';
            $query->where(function ($nested) use ($term): void {
                $nested->where('bank_reference', 'like', $term)
                    ->orWhere('id', 'like', $term)
                    ->orWhereHas('user', fn ($users) => $users
                        ->where('full_name', 'like', $term)
                        ->orWhere('username', 'like', $term)
                        ->orWhere('email', 'like', $term))
                    ->orWhereHas('paymentIntent', fn ($intents) => $intents->where('provider_reference', 'like', $term));
            });
        }

        match ($filters['sort']) {
            'newest' => $query->orderByDesc('submitted_at')->orderByDesc('id'),
            'amount' => $query->orderByDesc('amount_minor'),
            default => $query->orderBy('submitted_at')->orderBy('id'),
        };

        $page = max(1, (int) $request->integer('page', 1));
        $perPage = in_array((int) $request->integer('per_page', 12), [12, 24, 48], true)
            ? (int) $request->integer('per_page', 12)
            : 12;

        $total = (clone $query)->count();
        $rows = $query->forPage($page, $perPage)->get()
            ->map(fn (ManualDepositSubmission $deposit): array => $this->row($deposit))
            ->values()
            ->all();

        return response()->json([
            'rows' => $rows,
            'meta' => [
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
                'per_page' => $perPage,
                'total' => $total,
                'from' => $rows === [] ? null : (($page - 1) * $perPage) + 1,
                'to' => $rows === [] ? null : (($page - 1) * $perPage) + count($rows),
            ],
            'stats' => $this->stats(),
            'status_counts' => $this->statusCounts(),
            'filters' => $filters,
            'currencies' => $this->currencies(),
            'statuses' => self::STATUSES,
        ]);
    }

    public function show(int $deposit): JsonResponse
    {
        $this->authorizeAccess();

        $record = ManualDepositSubmission::query()
            ->with(['user:id,full_name,username,email,created_at', 'paymentIntent', 'reviewedByAdmin:id,full_name'])
            ->findOrFail($deposit);

        return response()->json(['record' => $this->record($record)]);
    }

    public function decide(Request $request, int $deposit, DecideManualDeposit $decide): JsonResponse
    {
        $this->authorizeAccess();

        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'reason' => ['required_if:decision,rejected', 'nullable', 'string', 'min:4', 'max:2000'],
        ]);

        $depositModel = ManualDepositSubmission::query()->findOrFail($deposit);

        try {
            $decide->handle($this->admin(), $depositModel, $data['decision'], $data['reason'] ?? null);
        } catch (ValidationException $exception) {
            return response()->json([
                'message' => collect($exception->errors())->flatten()->first() ?? 'The decision could not be recorded.',
                'errors' => $exception->errors(),
            ], 422);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'The decision could not be recorded.'], 500);
        }

        return response()->json([
            'message' => $data['decision'] === 'approved'
                ? 'Deposit approved — the wallet was credited and the user was notified.'
                : 'Deposit rejected — the user was notified with the reason.',
            'record' => $this->record($depositModel->refresh()->load(['user', 'paymentIntent', 'reviewedByAdmin'])),
            'stats' => $this->stats(),
            'status_counts' => $this->statusCounts(),
        ]);
    }

    /**
     * Stream the uploaded proof. Inline by default so the queue can preview it in
     * a dialog; `?download=1` saves it instead.
     */
    public function proof(Request $request, int $deposit): StreamedResponse
    {
        $this->authorizeAccess();

        $path = ManualDepositSubmission::query()->findOrFail($deposit)->proof_storage_path;
        $disk = ProofPreview::disk($path);
        $path = ProofPreview::path($path);

        abort_if($disk === null || $path === '', 404);

        $storage = Storage::disk($disk);

        return $request->boolean('download')
            ? $storage->download($path)
            : $storage->response($path);
    }

    // -----------------------------------------------------------------------
    // Payloads
    // -----------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function row(ManualDepositSubmission $deposit): array
    {
        $amount = number_format(CurrencyMinorUnits::fromMinor((int) $deposit->amount_minor, (string) $deposit->currency), 2);
        $status = (string) $deposit->status;

        return [
            'id' => (int) $deposit->id,
            'title' => (string) ($deposit->user?->full_name ?: $deposit->user?->username ?: 'Unknown user'),
            'subtitle' => '#'.$deposit->id.' · '.$amount.' '.$deposit->currency,
            'initials' => $this->initials((string) ($deposit->user?->full_name ?: $deposit->user?->username ?: '?')),
            'amount' => $amount.' '.$deposit->currency,
            'amount_minor' => (int) $deposit->amount_minor,
            'currency' => (string) $deposit->currency,
            'reference' => (string) ($deposit->bank_reference ?? '—'),
            'status' => $status,
            'status_label' => self::STATUSES[$status] ?? Str::headline($status),
            'status_tone' => $status === 'approved' ? 'green' : ($status === 'rejected' ? 'red' : 'gold'),
            'submitted_at' => $deposit->submitted_at?->format('d M Y H:i'),
            'waiting' => $deposit->submitted_at?->diffForHumans(null, true) ?? '—',
            'has_proof' => filled($deposit->proof_storage_path),
            'can_decide' => $status === 'submitted',
            'reviewed_by' => $deposit->reviewedByAdmin?->full_name,
            'reviewed_at' => $deposit->reviewed_at?->format('d M Y H:i'),
            'facts' => [
                ['label' => 'Reference', 'value' => (string) ($deposit->bank_reference ?: '—')],
                ['label' => 'Waiting', 'value' => $deposit->submitted_at?->diffForHumans(null, true) ?? '—'],
                ['label' => 'Proof', 'value' => filled($deposit->proof_storage_path) ? 'Attached' : 'None'],
                ['label' => 'Method', 'value' => 'Bank transfer'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function record(ManualDepositSubmission $deposit): array
    {
        $row = $this->row($deposit);

        $sections = [
            [
                'title' => 'Deposit',
                'rows' => [
                    ['label' => 'Reference', 'value' => '#'.$deposit->id],
                    ['label' => 'Amount', 'value' => $row['amount']],
                    ['label' => 'Bank reference', 'value' => (string) ($deposit->bank_reference ?: '—')],
                    ['label' => 'Submitted', 'value' => $deposit->submitted_at?->format('d M Y H:i') ?? '—'],
                    ['label' => 'Payment intent', 'value' => '#'.$deposit->payment_intent_id.' · '.Str::headline((string) ($deposit->paymentIntent?->status?->value ?? $deposit->paymentIntent?->status ?? 'pending'))],
                    ['label' => 'Provider reference', 'value' => (string) ($deposit->paymentIntent?->provider_reference ?: '—')],
                ],
            ],
            [
                'title' => 'User',
                'rows' => [
                    ['label' => 'Name', 'value' => (string) ($deposit->user?->full_name ?: '—')],
                    ['label' => 'Username', 'value' => '@'.(string) ($deposit->user?->username ?: '—')],
                    ['label' => 'Email', 'value' => (string) ($deposit->user?->email ?: '—')],
                    ['label' => 'Account since', 'value' => $deposit->user?->created_at?->format('d M Y') ?? '—'],
                ],
            ],
        ];

        if ($deposit->status !== 'submitted') {
            $sections[] = [
                'title' => 'Decision',
                'rows' => [
                    ['label' => 'Outcome', 'value' => self::STATUSES[(string) $deposit->status] ?? Str::headline((string) $deposit->status)],
                    ['label' => 'Decided by', 'value' => (string) ($deposit->reviewedByAdmin?->full_name ?: '—')],
                    ['label' => 'Decided at', 'value' => $deposit->reviewed_at?->format('d M Y H:i') ?? '—'],
                    ['label' => 'Note', 'value' => (string) ($deposit->review_note ?: '—')],
                ],
            ];
        }

        $proof = ProofPreview::evidence(
            $deposit->proof_storage_path,
            route('admin.deposits.proof', $deposit->id),
            route('admin.deposits.proof', ['deposit' => $deposit->id, 'download' => 1]),
            'Payment proof',
        );

        return array_merge($row, [
            'sections' => $sections,
            'evidence' => $proof === [] ? [] : [$proof],
            'history' => [],
            'decision_notes' => 'Approve credits the user\'s top-up wallet. Rejecting requires a reason; the user is notified either way.',
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function stats(): array
    {
        $pending = ManualDepositSubmission::query()->where('status', 'submitted');
        $since = now()->subDays(30);
        $decided = ManualDepositSubmission::query()->where('reviewed_at', '>=', $since);
        $approved = (clone $decided)->where('status', 'approved');
        $rejected = (clone $decided)->where('status', 'rejected');

        $approvedCount = (clone $approved)->count();
        $rejectedCount = (clone $rejected)->count();
        $rate = ($approvedCount + $rejectedCount) > 0
            ? round($approvedCount / ($approvedCount + $rejectedCount) * 100)
            : 0;

        return [
            [
                'key' => 'pending',
                'label' => 'Awaiting review',
                'value' => number_format((clone $pending)->count()),
                'hint' => 'Oldest '.((clone $pending)->oldest('submitted_at')->value('submitted_at')?->diffForHumans() ?? '—'),
                'icon' => '⏳',
            ],
            [
                'key' => 'approved',
                'label' => 'Approved (30 days)',
                'value' => number_format($approvedCount),
                'hint' => 'Approval rate '.$rate.'%',
                'icon' => '✓',
            ],
            [
                'key' => 'rejected',
                'label' => 'Rejected (30 days)',
                'value' => number_format($rejectedCount),
                'hint' => 'Users are notified with the reason',
                'icon' => '✕',
            ],
            [
                'key' => 'value',
                'label' => 'Approved value (30 days)',
                'value' => $this->sumByCurrency((clone $approved)->get(['amount_minor', 'currency'])),
                'hint' => 'Credited to top-up wallets',
                'icon' => '₦',
            ],
        ];
    }

    /**
     * @return array<string, int>
     */
    private function statusCounts(): array
    {
        $counts = ['all' => ManualDepositSubmission::query()->count()];
        foreach (array_keys(self::STATUSES) as $status) {
            $counts[$status] = ManualDepositSubmission::query()->where('status', $status)->count();
        }

        return $counts;
    }

    /**
     * @return array<int, string>
     */
    private function currencies(): array
    {
        return ManualDepositSubmission::query()
            ->select('currency')
            ->distinct()
            ->orderBy('currency')
            ->pluck('currency')
            ->map(fn ($currency): string => (string) $currency)
            ->values()
            ->all();
    }

    /**
     * @return array<string, string>
     */
    private function currencyOptions(): array
    {
        $options = [];
        foreach ($this->currencies() as $currency) {
            $options[$currency] = $currency;
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    private function filters(Request $request): array
    {
        $filters = [
            'q' => trim((string) $request->query('q', '')),
            'status' => (string) $request->query('status', 'submitted'),
            'currency' => strtoupper(trim((string) $request->query('currency', ''))),
            'sort' => (string) $request->query('sort', 'oldest'),
        ];

        if ($filters['status'] !== 'all' && ! array_key_exists($filters['status'], self::STATUSES)) {
            $filters['status'] = 'submitted';
        }
        if (! in_array($filters['sort'], self::SORTS, true)) {
            $filters['sort'] = 'oldest';
        }

        return $filters;
    }

    private function sumByCurrency(\Illuminate\Support\Collection $rows): string
    {
        $totals = [];
        foreach ($rows as $row) {
            $currency = (string) $row->currency;
            $totals[$currency] = ($totals[$currency] ?? 0) + (int) $row->amount_minor;
        }

        if ($totals === []) {
            return '0.00';
        }

        $parts = [];
        foreach ($totals as $currency => $minor) {
            $parts[] = number_format(CurrencyMinorUnits::fromMinor($minor, $currency), 2).' '.$currency;
        }

        return implode(' · ', $parts);
    }

    private function initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $initials = '';
        foreach (array_slice($parts, 0, 2) as $part) {
            $initials .= mb_strtoupper(mb_substr($part, 0, 1));
        }

        return $initials !== '' ? $initials : '?';
    }

    private function admin(): Admin
    {
        /** @var Admin $admin */
        $admin = Auth::guard('admin')->user();

        return $admin;
    }

    private function authorizeAccess(): void
    {
        abort_unless(AdminPermissions::allows(Auth::guard('admin')->user()?->role, self::AREA), 403);
    }
}
