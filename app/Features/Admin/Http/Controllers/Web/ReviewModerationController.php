<?php

namespace App\Features\Admin\Http\Controllers\Web;

use App\Application\Actions\Moderation\DecideReviewSubmission;
use App\Application\Money\CurrencyMinorUnits;
use App\Features\Admin\Support\AdminPermissions;
use App\Features\Admin\Support\ReviewAnswerPresenter;
use App\Models\Admin;
use App\Models\ModerationDecision;
use App\Models\ReviewSubmission;
use App\Models\ReviewTask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

/**
 * Dedicated app-review moderation queue, replacing `/admin/modules/review-moderation`.
 */
final class ReviewModerationController
{
    private const AREA = 'moderation.reviews';

    public const STATUSES = [
        'pending_review' => 'Awaiting decision',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
    ];

    public const REASON_CODES = [
        'attention_check_failed' => 'Attention check failed',
        'insufficient_evidence' => 'Insufficient evidence',
        'guideline_violation' => 'Guideline violation',
        'duplicate_submission' => 'Duplicate submission',
        'wrong_app' => 'Reviewed the wrong app',
        'other' => 'Other',
    ];

    public const SORTS = ['oldest', 'newest', 'reward'];

    public function index(): View
    {
        $this->authorizeAccess();

        return view('admin.reviews.index', [
            'title' => 'App review moderation',
            'statuses' => self::STATUSES,
            'reason_codes' => self::REASON_CODES,
            'stats' => $this->stats(),
            'queue' => [
                'kind' => 'review',
                'eyebrow' => 'Moderation',
                'heading' => 'App review moderation',
                'subtitle' => 'Read submitted answers and risk signals, then approve the reward or reject with a reason the reviewer can act on.',
                'icon' => '☑',
                'search_placeholder' => 'Search reviewer, email, app or campaign…',
                'empty_title' => 'No reviews match these filters',
                'empty_copy' => 'Clear the filters or switch the status chip to see decided reviews.',
                'approve_label' => 'Approve & credit',
                'reject_label' => 'Reject review',
                'endpoints' => [
                    'data' => route('admin.reviews.data'),
                    'show' => route('admin.reviews.show', ['submission' => '__id__']),
                    'decide' => route('admin.reviews.decide', ['submission' => '__id__']),
                ],
                'statuses' => self::STATUSES,
                'sorts' => ['oldest' => 'Oldest first', 'newest' => 'Newest first', 'reward' => 'Largest reward'],
                'filter_selects' => [],
                'reason_codes' => self::REASON_CODES,
            ],
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $this->authorizeAccess();

        $filters = $this->filters($request);
        $query = ReviewSubmission::query()
            ->with([
                'reviewer:id,full_name,username,email',
                'task:id,app_review_campaign_id,reward_currency,reserved_reward_minor,claimed_at',
                'task.campaign:id,app_id',
                'task.campaign.app:id,name,store',
            ])
            ->withCount(['answers', 'riskSignals']);

        if ($filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }
        if ($filters['q'] !== '') {
            $term = '%'.$filters['q'].'%';
            $query->where(function ($nested) use ($term): void {
                $nested->where('id', 'like', $term)
                    ->orWhereHas('reviewer', fn ($users) => $users
                        ->where('full_name', 'like', $term)
                        ->orWhere('username', 'like', $term)
                        ->orWhere('email', 'like', $term))
                    ->orWhereHas('task.campaign.app', fn ($apps) => $apps->where('name', 'like', $term))
                    ->orWhereHas('task.campaign', fn ($campaigns) => $campaigns->where('campaign_key', 'like', $term));
            });
        }

        match ($filters['sort']) {
            'newest' => $query->orderByDesc('submitted_at')->orderByDesc('id'),
            'reward' => $query->orderByDesc(ReviewTask::query()
                ->select('reserved_reward_minor')
                ->whereColumn('review_tasks.id', 'review_submissions.review_task_id')),
            default => $query->orderBy('submitted_at')->orderBy('id'),
        };

        $page = max(1, (int) $request->integer('page', 1));
        $perPage = in_array((int) $request->integer('per_page', 12), [12, 24, 48], true)
            ? (int) $request->integer('per_page', 12)
            : 12;

        $total = (clone $query)->count();
        $rows = $query->forPage($page, $perPage)->get()
            ->map(fn (ReviewSubmission $submission): array => $this->row($submission))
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
            'statuses' => self::STATUSES,
        ]);
    }

    public function show(int $submission): JsonResponse
    {
        $this->authorizeAccess();

        $record = ReviewSubmission::query()
            ->with([
                'reviewer:id,full_name,username,email,created_at',
                'templateVersion:id,version_number',
                'task:id,app_review_campaign_id,reward_currency,reserved_reward_minor,claimed_at,duration_seconds',
                'task.campaign:id,app_id,campaign_key,review_reward_minor,currency',
                'task.campaign.app:id,name,store,category',
                'answers.question',
                'riskSignals',
                'moderationDecisions',
            ])
            ->withCount(['answers', 'riskSignals'])
            ->findOrFail($submission);

        return response()->json(['record' => $this->record($record)]);
    }

    public function decide(Request $request, int $submission, DecideReviewSubmission $decide): JsonResponse
    {
        $this->authorizeAccess();

        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'reason_code' => ['nullable', 'string', 'in:'.implode(',', array_keys(self::REASON_CODES))],
            'reason' => ['required_if:decision,rejected', 'nullable', 'string', 'min:4', 'max:2000'],
        ]);

        $model = ReviewSubmission::query()->findOrFail($submission);

        try {
            $decide->handle($this->admin(), $model, $data['decision'], $data['reason_code'] ?? null, $data['reason'] ?? null);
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
                ? 'Review approved — the reward was credited and the reviewer was notified.'
                : 'Review rejected — the reviewer was notified with the reason.',
            'record' => $this->record($model->refresh()->load([
                'reviewer', 'templateVersion', 'task.campaign.app', 'answers.question', 'riskSignals', 'moderationDecisions',
            ])),
            'stats' => $this->stats(),
            'status_counts' => $this->statusCounts(),
        ]);
    }

    // -----------------------------------------------------------------------
    // Payloads
    // -----------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function row(ReviewSubmission $submission): array
    {
        $task = $submission->task;
        $app = $task?->campaign?->app;
        $currency = strtoupper((string) ($task?->reward_currency ?: $task?->campaign?->currency ?: 'USD'));
        $rewardMinor = (int) ($task?->reserved_reward_minor ?? 0);
        $status = (string) ($submission->status?->value ?? $submission->status);
        $risk = (int) ($submission->risk_signals_count ?? 0);

        return [
            'id' => (int) $submission->id,
            'title' => (string) ($app?->name ?: 'Unknown app'),
            'subtitle' => '@'.(string) ($submission->reviewer?->username ?: 'unknown').' · #'.$submission->id,
            'initials' => $this->initials((string) ($submission->reviewer?->full_name ?: $submission->reviewer?->username ?: '?')),
            'amount' => number_format(CurrencyMinorUnits::fromMinor($rewardMinor, $currency), 2).' '.$currency,
            'reward_minor' => $rewardMinor,
            'status' => $status,
            'status_label' => self::STATUSES[$status] ?? Str::headline($status),
            'status_tone' => $status === 'approved' ? 'green' : ($status === 'rejected' ? 'red' : 'gold'),
            'submitted_at' => $submission->submitted_at?->format('d M Y H:i'),
            'waiting' => $submission->submitted_at?->diffForHumans(null, true) ?? '—',
            'answers' => (int) ($submission->answers_count ?? 0),
            'risk_signals' => $risk,
            'has_risk' => $risk > 0,
            'can_decide' => $status === 'pending_review',
            'facts' => [
                ['label' => 'App', 'value' => (string) ($app?->name ?: '—')],
                ['label' => 'Store', 'value' => Str::headline((string) ($app?->store ?: '—'))],
                ['label' => 'Reward', 'value' => number_format(CurrencyMinorUnits::fromMinor($rewardMinor, $currency), 2).' '.$currency],
                ['label' => 'Risk', 'value' => $risk > 0 ? $risk.' signal'.($risk === 1 ? '' : 's') : 'Clean'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function record(ReviewSubmission $submission): array
    {
        $row = $this->row($submission);
        $task = $submission->task;
        $campaign = $task?->campaign;
        $app = $campaign?->app;

        $answers = $submission->answers
            ->sortBy(fn ($answer): int => (int) ($answer->question?->sort_order ?? 0))
            ->map(function ($answer): array {
                $payload = ReviewAnswerPresenter::payload($answer->question, $answer);
                $payload['step'] = (string) ($answer->question?->pivot?->step_name ?? $answer->question?->step_name ?? 'Questions');

                return $payload;
            })
            ->values()
            ->all();

        $signals = $submission->riskSignals
            ->map(fn ($signal): array => [
                'label' => Str::headline((string) $signal->signal_type),
                'value' => Str::headline((string) ($signal->severity?->value ?? $signal->severity)).' · '.($signal->source ?: 'rule'),
            ])
            ->values()
            ->all();

        $decisions = $submission->moderationDecisions
            ->sortBy(fn ($decision): int => (int) $decision->id)
            ->map(fn (ModerationDecision $decision): array => [
                'label' => Str::headline((string) $decision->decision).' · '.($decision->reason_code ? Str::headline($decision->reason_code) : 'no reason code'),
                'value' => trim(($decision->reason ?: '—').' · '.($decision->decided_at?->format('d M Y H:i') ?? '')),
            ])
            ->values()
            ->all();

        $sections = [
            [
                'title' => 'Review',
                'rows' => [
                    ['label' => 'Submission', 'value' => '#'.$submission->id],
                    ['label' => 'App', 'value' => (string) ($app?->name ?: '—')],
                    ['label' => 'Store', 'value' => Str::headline((string) ($app?->store ?: '—'))],
                    ['label' => 'Campaign', 'value' => (string) ($campaign?->campaign_key ?: '—')],
                    ['label' => 'Reward', 'value' => $row['amount']],
                    ['label' => 'Template version', 'value' => 'v'.(string) ($submission->templateVersion?->version_number ?: '—')],
                    ['label' => 'Duration', 'value' => $submission->duration_seconds ? gmdate('i:s', (int) $submission->duration_seconds).' min' : '—'],
                    ['label' => 'Submitted', 'value' => $submission->submitted_at?->format('d M Y H:i') ?? '—'],
                ],
            ],
            [
                'title' => 'Reviewer',
                'rows' => [
                    ['label' => 'Name', 'value' => (string) ($submission->reviewer?->full_name ?: '—')],
                    ['label' => 'Username', 'value' => '@'.(string) ($submission->reviewer?->username ?: '—')],
                    ['label' => 'Email', 'value' => (string) ($submission->reviewer?->email ?: '—')],
                    ['label' => 'Account since', 'value' => $submission->reviewer?->created_at?->format('d M Y') ?? '—'],
                ],
            ],
        ];

        if ($signals !== []) {
            $sections[] = ['title' => 'Risk signals', 'rows' => $signals];
        }
        if ($decisions !== []) {
            $sections[] = ['title' => 'Decision history', 'rows' => $decisions];
        }

        return array_merge($row, [
            'sections' => $sections,
            'answers' => $answers,
            'answers_empty' => $answers === [],
            'evidence' => [],
            'decision_notes' => 'Approving credits the review reward to the reviewer\'s wallet. The reviewer is notified either way.',
            'reason_codes' => self::REASON_CODES,
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function stats(): array
    {
        $pending = ReviewSubmission::query()->where('status', 'pending_review');
        $since = now()->subDays(30);
        $decided = ReviewSubmission::query()->whereIn('status', ['approved', 'rejected'])->where('decided_at', '>=', $since);
        $approved = (clone $decided)->where('status', 'approved');
        $rejected = (clone $decided)->where('status', 'rejected');
        $approvedCount = (clone $approved)->count();
        $rejectedCount = (clone $rejected)->count();
        $rate = ($approvedCount + $rejectedCount) > 0
            ? round($approvedCount / ($approvedCount + $rejectedCount) * 100)
            : 0;

        $rewardValue = $approved->with('task:id,reward_currency,reserved_reward_minor')->get()
            ->groupBy(fn (ReviewSubmission $submission): string => strtoupper((string) ($submission->task?->reward_currency ?: 'USD')))
            ->map(fn ($rows): int => $rows->sum(fn (ReviewSubmission $submission): int => (int) ($submission->task?->reserved_reward_minor ?? 0)));

        $formatted = $rewardValue->map(
            fn (int $minor, string $currency): string => number_format(CurrencyMinorUnits::fromMinor($minor, $currency), 2).' '.$currency,
        )->implode(' · ');

        return [
            [
                'key' => 'pending',
                'label' => 'Awaiting decision',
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
                'hint' => 'Reviewers notified with the reason',
                'icon' => '✕',
            ],
            [
                'key' => 'value',
                'label' => 'Rewards approved (30 days)',
                'value' => $formatted !== '' ? $formatted : '0.00',
                'hint' => 'Credited to review wallets',
                'icon' => '₦',
            ],
        ];
    }

    /**
     * @return array<string, int>
     */
    private function statusCounts(): array
    {
        $counts = ['all' => ReviewSubmission::query()->count()];
        foreach (array_keys(self::STATUSES) as $status) {
            $counts[$status] = ReviewSubmission::query()->where('status', $status)->count();
        }

        return $counts;
    }

    /**
     * @return array<string, string>
     */
    private function filters(Request $request): array
    {
        $filters = [
            'q' => trim((string) $request->query('q', '')),
            'status' => (string) $request->query('status', 'pending_review'),
            'sort' => (string) $request->query('sort', 'oldest'),
        ];

        if ($filters['status'] !== 'all' && ! array_key_exists($filters['status'], self::STATUSES)) {
            $filters['status'] = 'pending_review';
        }
        if (! in_array($filters['sort'], self::SORTS, true)) {
            $filters['sort'] = 'oldest';
        }

        return $filters;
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
