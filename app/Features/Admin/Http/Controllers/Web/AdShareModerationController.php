<?php

namespace App\Features\Admin\Http\Controllers\Web;

use App\Application\Actions\Moderation\DecideAdShare;
use App\Application\Money\CurrencyMinorUnits;
use App\Features\Admin\Support\AdminPermissions;
use App\Features\Admin\Support\ProofPreview;
use App\Models\AdShareEvent;
use App\Models\AdShareTask;
use App\Models\Admin;
use App\Models\ModerationDecision;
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
 * Dedicated ad-share (social share) moderation queue, replacing
 * `/admin/modules/share-moderation`.
 */
final class AdShareModerationController
{
    private const AREA = 'moderation.social';

    public const STATUSES = [
        'pending_validation' => 'Awaiting validation',
        'validated' => 'Approved',
        'rejected' => 'Rejected',
    ];

    public const REASON_CODES = [
        'link_not_public' => 'Share is not public',
        'wrong_destination' => 'Wrong destination link',
        'screenshot_mismatch' => 'Screenshot does not match link',
        'duplicate_share' => 'Duplicate share',
        'expired_window' => 'Shared outside the window',
        'other' => 'Other',
    ];

    public const SORTS = ['oldest', 'newest', 'reward'];

    public function index(): View
    {
        $this->authorizeAccess();

        return view('admin.ad-shares.index', [
            'title' => 'Ad share moderation',
            'statuses' => self::STATUSES,
            'reason_codes' => self::REASON_CODES,
            'stats' => $this->stats(),
            'queue' => [
                'kind' => 'share',
                'eyebrow' => 'Moderation',
                'heading' => 'Ad share moderation',
                'subtitle' => 'Check the shared link and screenshot for each ad share, then approve the reward or reject it with a reason.',
                'icon' => '↗',
                'search_placeholder' => 'Search user, email, ad title or reference…',
                'empty_title' => 'No shares match these filters',
                'empty_copy' => 'Clear the filters or switch the status chip to see decided shares.',
                'approve_label' => 'Approve & credit',
                'reject_label' => 'Reject share',
                'endpoints' => [
                    'data' => route('admin.ad-shares.data'),
                    'show' => route('admin.ad-shares.show', ['event' => '__id__']),
                    'decide' => route('admin.ad-shares.decide', ['event' => '__id__']),
                ],
                'statuses' => self::STATUSES,
                'sorts' => ['oldest' => 'Oldest first', 'newest' => 'Newest first', 'reward' => 'Largest reward'],
                'filter_selects' => [[
                    'key' => 'channel',
                    'label' => 'Channel',
                    'options' => ['' => 'All channels'] + $this->channelOptions(),
                ]],
                'reason_codes' => self::REASON_CODES,
            ],
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $this->authorizeAccess();

        $filters = $this->filters($request);
        $query = AdShareEvent::query()
            ->with([
                'task:id,ad_id,user_id,reserved_reward_minor,claimed_at',
                'task.user:id,full_name,username,email',
                'task.ad:id,title,type,currency,campaign_key,destination_url',
            ])
            ->withCount(['riskSignals']);

        if ($filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }
        if ($filters['channel'] !== '') {
            $query->where('channel', $filters['channel']);
        }
        if ($filters['q'] !== '') {
            $term = '%'.$filters['q'].'%';
            $query->where(function ($nested) use ($term): void {
                $nested->where('id', 'like', $term)
                    ->orWhere('external_reference', 'like', $term)
                    ->orWhereHas('task.user', fn ($users) => $users
                        ->where('full_name', 'like', $term)
                        ->orWhere('username', 'like', $term)
                        ->orWhere('email', 'like', $term))
                    ->orWhereHas('task.ad', fn ($ads) => $ads
                        ->where('title', 'like', $term)
                        ->orWhere('campaign_key', 'like', $term));
            });
        }

        match ($filters['sort']) {
            'newest' => $query->orderByDesc('shared_at')->orderByDesc('id'),
            'reward' => $query->orderByDesc(AdShareTask::query()
                ->select('reserved_reward_minor')
                ->whereColumn('ad_share_tasks.id', 'ad_share_events.ad_share_task_id')),
            default => $query->orderBy('shared_at')->orderBy('id'),
        };

        $page = max(1, (int) $request->integer('page', 1));
        $perPage = in_array((int) $request->integer('per_page', 12), [12, 24, 48], true)
            ? (int) $request->integer('per_page', 12)
            : 12;

        $total = (clone $query)->count();
        $rows = $query->forPage($page, $perPage)->get()
            ->map(fn (AdShareEvent $event): array => $this->row($event))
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
            'channels' => $this->channels(),
            'filters' => $filters,
            'statuses' => self::STATUSES,
        ]);
    }

    public function show(int $event): JsonResponse
    {
        $this->authorizeAccess();

        $record = AdShareEvent::query()
            ->with([
                'task:id,ad_id,user_id,reserved_reward_minor,claimed_at,expires_at',
                'task.user:id,full_name,username,email,created_at',
                'task.ad:id,title,type,currency,campaign_key,destination_url,share_message,creative_path',
                'riskSignals',
                'moderationDecisions',
            ])
            ->withCount(['riskSignals'])
            ->findOrFail($event);

        return response()->json(['record' => $this->record($record)]);
    }

    public function decide(Request $request, int $event, DecideAdShare $decide): JsonResponse
    {
        $this->authorizeAccess();

        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'reason_code' => ['nullable', 'string', 'in:'.implode(',', array_keys(self::REASON_CODES))],
            'reason' => ['required_if:decision,rejected', 'nullable', 'string', 'min:4', 'max:2000'],
        ]);

        $model = AdShareEvent::query()->findOrFail($event);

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
                ? 'Share approved — the reward was credited and the user was notified.'
                : 'Share rejected — the user was notified with the reason.',
            'record' => $this->record($model->refresh()->load([
                'task.user', 'task.ad', 'riskSignals', 'moderationDecisions',
            ])),
            'stats' => $this->stats(),
            'status_counts' => $this->statusCounts(),
        ]);
    }

    /**
     * Stream the share screenshot. Inline by default so the queue can preview it
     * in a dialog; `?download=1` saves it instead.
     *
     * The file is found on whichever upload disk holds it (private first), so a
     * screenshot written while FILESYSTEM_DISK was public still opens.
     */
    public function proof(Request $request, int $event): StreamedResponse
    {
        $this->authorizeAccess();

        $path = AdShareEvent::query()->findOrFail($event)->evidence['screenshot_path'] ?? null;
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
    private function row(AdShareEvent $event): array
    {
        $task = $event->task;
        $ad = $task?->ad;
        $currency = strtoupper((string) ($ad?->currency ?: 'USD'));
        $rewardMinor = (int) ($task?->reserved_reward_minor ?? 0);
        $status = (string) ($event->status?->value ?? $event->status);
        $risk = (int) ($event->risk_signals_count ?? 0);
        $user = $task?->user;

        return [
            'id' => (int) $event->id,
            'title' => (string) ($ad?->title ?: 'Unknown ad'),
            'subtitle' => '@'.(string) ($user?->username ?: 'unknown').' · '.Str::headline((string) ($event->channel ?: 'share')),
            'initials' => $this->initials((string) ($user?->full_name ?: $user?->username ?: '?')),
            'amount' => number_format(CurrencyMinorUnits::fromMinor($rewardMinor, $currency), 2).' '.$currency,
            'reward_minor' => $rewardMinor,
            'status' => $status,
            'status_label' => self::STATUSES[$status] ?? Str::headline($status),
            'status_tone' => $status === 'validated' ? 'green' : ($status === 'rejected' ? 'red' : 'gold'),
            'submitted_at' => $event->shared_at?->format('d M Y H:i'),
            'waiting' => $event->shared_at?->diffForHumans(null, true) ?? '—',
            'channel' => (string) ($event->channel ?: '—'),
            'risk_signals' => $risk,
            'has_risk' => $risk > 0,
            'has_proof' => filled($event->evidence['screenshot_path'] ?? null),
            'can_decide' => $status === 'pending_validation',
            'facts' => [
                ['label' => 'Channel', 'value' => Str::headline((string) ($event->channel ?: '—'))],
                ['label' => 'Reward', 'value' => number_format(CurrencyMinorUnits::fromMinor($rewardMinor, $currency), 2).' '.$currency],
                ['label' => 'Reference', 'value' => (string) ($event->external_reference ?: '—')],
                ['label' => 'Risk', 'value' => $risk > 0 ? $risk.' signal'.($risk === 1 ? '' : 's') : 'Clean'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function record(AdShareEvent $event): array
    {
        $row = $this->row($event);
        $task = $event->task;
        $ad = $task?->ad;
        $user = $task?->user;
        $evidence = is_array($event->evidence) ? $event->evidence : [];

        $evidenceRows = [];
        foreach ($evidence as $key => $value) {
            if ($key === 'screenshot_path' || $value === null || $value === '' || is_array($value)) {
                continue;
            }
            $evidenceRows[] = ['label' => Str::headline((string) $key), 'value' => (string) $value];
        }

        $signals = $event->riskSignals
            ->map(fn ($signal): array => [
                'label' => Str::headline((string) $signal->signal_type),
                'value' => Str::headline((string) ($signal->severity?->value ?? $signal->severity)).' · '.($signal->source ?: 'rule'),
            ])
            ->values()
            ->all();

        $decisions = $event->moderationDecisions
            ->sortBy(fn ($decision): int => (int) $decision->id)
            ->map(fn (ModerationDecision $decision): array => [
                'label' => Str::headline((string) $decision->decision).' · '.($decision->reason_code ? Str::headline($decision->reason_code) : 'no reason code'),
                'value' => trim(($decision->reason ?: '—').' · '.($decision->decided_at?->format('d M Y H:i') ?? '')),
            ])
            ->values()
            ->all();

        $sections = [
            [
                'title' => 'Share',
                'rows' => [
                    ['label' => 'Share', 'value' => '#'.$event->id],
                    ['label' => 'Ad', 'value' => (string) ($ad?->title ?: '—')],
                    ['label' => 'Campaign', 'value' => (string) ($ad?->campaign_key ?: '—')],
                    ['label' => 'Channel', 'value' => Str::headline((string) ($event->channel ?: '—'))],
                    ['label' => 'Verification', 'value' => Str::headline((string) ($event->verification_method ?: 'manual'))],
                    ['label' => 'Reward', 'value' => $row['amount']],
                    ['label' => 'External reference', 'value' => (string) ($event->external_reference ?: '—')],
                    ['label' => 'Shared at', 'value' => $event->shared_at?->format('d M Y H:i') ?? '—'],
                    ['label' => 'Destination', 'value' => (string) ($ad?->destination_url ?: '—')],
                ],
            ],
            [
                'title' => 'User',
                'rows' => [
                    ['label' => 'Name', 'value' => (string) ($user?->full_name ?: '—')],
                    ['label' => 'Username', 'value' => '@'.(string) ($user?->username ?: '—')],
                    ['label' => 'Email', 'value' => (string) ($user?->email ?: '—')],
                    ['label' => 'Account since', 'value' => $user?->created_at?->format('d M Y') ?? '—'],
                ],
            ],
        ];

        if ($evidenceRows !== []) {
            $sections[] = ['title' => 'Submitted evidence', 'rows' => $evidenceRows];
        }
        if ($signals !== []) {
            $sections[] = ['title' => 'Risk signals', 'rows' => $signals];
        }
        if ($decisions !== []) {
            $sections[] = ['title' => 'Decision history', 'rows' => $decisions];
        }

        $proof = ProofPreview::evidence(
            $evidence['screenshot_path'] ?? null,
            route('admin.ad-shares.proof', $event->id),
            route('admin.ad-shares.proof', ['event' => $event->id, 'download' => 1]),
            'Screenshot',
        );

        return array_merge($row, [
            'sections' => $sections,
            'answers' => [],
            'answers_empty' => true,
            'evidence' => $proof === [] ? [] : [$proof],
            'decision_notes' => 'Approving credits the share reward to the user\'s Share wallet. The user is notified either way.',
            'reason_codes' => self::REASON_CODES,
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function stats(): array
    {
        $pending = AdShareEvent::query()->where('status', 'pending_validation');
        $since = now()->subDays(30);
        $approvedCount = AdShareEvent::query()->where('status', 'validated')->where('validated_at', '>=', $since)->count();
        $rejectedCount = AdShareEvent::query()->where('status', 'rejected')->where('updated_at', '>=', $since)->count();
        $rate = ($approvedCount + $rejectedCount) > 0
            ? round($approvedCount / ($approvedCount + $rejectedCount) * 100)
            : 0;

        $value = AdShareEvent::query()
            ->where('status', 'validated')
            ->where('validated_at', '>=', $since)
            ->with('task:id,ad_id,reserved_reward_minor', 'task.ad:id,currency')
            ->get()
            ->groupBy(fn (AdShareEvent $event): string => strtoupper((string) ($event->task?->ad?->currency ?: 'USD')))
            ->map(fn ($rows): int => $rows->sum(fn (AdShareEvent $event): int => (int) ($event->task?->reserved_reward_minor ?? 0)));

        $formatted = $value->map(
            fn (int $minor, string $currency): string => number_format(CurrencyMinorUnits::fromMinor($minor, $currency), 2).' '.$currency,
        )->implode(' · ');

        return [
            [
                'key' => 'pending',
                'label' => 'Awaiting validation',
                'value' => number_format((clone $pending)->count()),
                'hint' => 'Oldest '.((clone $pending)->oldest('shared_at')->value('shared_at')?->diffForHumans() ?? '—'),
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
                'hint' => 'Users notified with the reason',
                'icon' => '✕',
            ],
            [
                'key' => 'value',
                'label' => 'Rewards approved (30 days)',
                'value' => $formatted !== '' ? $formatted : '0.00',
                'hint' => 'Credited to share wallets',
                'icon' => '₦',
            ],
        ];
    }

    /**
     * @return array<string, int>
     */
    private function statusCounts(): array
    {
        $counts = ['all' => AdShareEvent::query()->count()];
        foreach (array_keys(self::STATUSES) as $status) {
            $counts[$status] = AdShareEvent::query()->where('status', $status)->count();
        }

        return $counts;
    }

    /**
     * @return array<int, string>
     */
    private function channels(): array
    {
        return AdShareEvent::query()
            ->select('channel')
            ->distinct()
            ->orderBy('channel')
            ->pluck('channel')
            ->filter()
            ->map(fn ($channel): string => (string) $channel)
            ->values()
            ->all();
    }

    /**
     * @return array<string, string>
     */
    private function channelOptions(): array
    {
        $options = [];
        foreach ($this->channels() as $channel) {
            $options[$channel] = ucfirst($channel);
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
            'status' => (string) $request->query('status', 'pending_validation'),
            'channel' => strtolower(trim((string) $request->query('channel', ''))),
            'sort' => (string) $request->query('sort', 'oldest'),
        ];

        if ($filters['status'] !== 'all' && ! array_key_exists($filters['status'], self::STATUSES)) {
            $filters['status'] = 'pending_validation';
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
