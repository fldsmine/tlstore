<?php

namespace App\Features\SponsoredTasks\Http\Controllers\Api\V1;

use App\Application\Actions\SponsoredTasks\OpenSponsoredTask;
use App\Application\Actions\SponsoredTasks\SubmitSponsoredTask;
use App\Features\SponsoredTasks\Application\SponsoredTaskFeed;
use App\Features\SponsoredTasks\Application\SponsoredTaskSettings;
use App\Models\SponsoredTask;
use App\Models\SponsoredTaskSubmission;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The member side of sponsored tasks.
 *
 * The feed answers with `enabled: false` rather than an error when the feature
 * switch is off: the app hides the strip and shows its "not available" notice
 * without treating it as a failure. Opening and submitting do refuse, because
 * those are actions a disabled feature must not accept.
 */
final class SponsoredTaskController
{
    public function __construct(
        private readonly SponsoredTaskFeed $feed,
        private readonly SponsoredTaskSettings $settings,
    ) {}

    /** Today's tasks this member has not done yet. */
    public function index(Request $request): JsonResponse
    {
        if (! $this->feed->enabled()) {
            return $this->disabled();
        }

        $tasks = $this->feed->forUser($request->user())
            ->map(fn (SponsoredTask $task): array => $this->payload($task));

        return response()->json([
            'data' => $tasks,
            'enabled' => true,
            'meta' => [
                'date' => now()->toDateString(),
                'minimum_seconds' => $this->settings->minimumSeconds(),
            ],
        ]);
    }

    /**
     * Everything this member has done on sponsored tasks, newest first.
     *
     * The page that reads this is the one place a member can see the tasks that
     * are no longer in the strip: the ones they opened but never finished
     * (`opened` — the proof is still owed), the ones waiting for the verdict
     * (`pending`), and the decided ones. `can_submit_proof` is decided here, with
     * the same rules the submit endpoint enforces — only a task that is still
     * live and published today can take a late proof — so the app never offers a
     * "Complete task" button that the server would refuse.
     */
    public function submissions(Request $request): JsonResponse
    {
        $user = $request->user();

        $paginator = SponsoredTaskSubmission::query()
            ->with('task')
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->paginate(30);

        $paginator->through(fn (SponsoredTaskSubmission $submission): array => $this->submissionPayload($submission));

        return response()->json([
            'data' => $paginator->items(),
            'enabled' => $this->feed->enabled(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                // Totals over the member's whole history, not just this page, so
                // the page can draw its summary even before it is scrolled.
                'counts' => $this->submissionCounts($user),
            ],
        ]);
    }

    /** A single task, for a deep link or a reload of the task page. */
    public function show(Request $request, SponsoredTask $sponsoredTask): JsonResponse
    {
        if (! $this->feed->enabled()) {
            return $this->disabled();
        }

        $submission = $sponsoredTask->submissions()
            ->where('user_id', $request->user()->id)
            ->first();

        // A task from another day, or one this member already finished, still
        // has to explain itself instead of pretending it never existed.
        return response()->json([
            'data' => [
                ...$this->payload($sponsoredTask),
                'available' => $this->feed->availableTo($request->user(), $sponsoredTask),
                // The proof is still owed and the task can still take it: the
                // page reopens the upload form instead of claiming a proof was
                // received for a task the member never finished.
                'can_submit_proof' => $this->canSubmitProof($submission, $sponsoredTask),
                'submission' => $submission === null ? null : [
                    'id' => $submission->id,
                    'status' => $submission->status,
                    'submitted_at' => $submission->proof_uploaded_at,
                    'decided_at' => $submission->decided_at,
                    'awarded_minor' => $submission->awarded_minor,
                    'awarded_currency' => $submission->awarded_currency,
                    'reason' => $submission->decision_reason,
                ],
            ],
            'enabled' => true,
        ]);
    }

    /** Called when the task page opens: starts the server-side clock. */
    public function open(Request $request, SponsoredTask $sponsoredTask, OpenSponsoredTask $open): JsonResponse
    {
        $submission = $open->handle($request->user(), $sponsoredTask);

        return response()->json([
            'data' => [
                'submission_id' => $submission->id,
                'status' => $submission->status,
                'opened_at' => $submission->opened_at,
            ],
            'message' => 'Task opened. Take your time — the proof is checked against the time you spend here.',
        ], $submission->wasRecentlyCreated ? 201 : 200);
    }

    /** Uploads the proof image and queues the submission for approval. */
    public function submit(Request $request, SponsoredTask $sponsoredTask, SubmitSponsoredTask $submit): JsonResponse
    {
        $data = $request->validate([
            'proof' => ['required', 'image', 'max:10240'],
            'spent_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
        ]);

        // The disk is named, not inherited: a proof is private evidence, and
        // the console streams it through its own route. On the default disk a
        // deployment that sets FILESYSTEM_DISK=public would drop member proofs
        // into the web root instead.
        $proofPath = $data['proof']->store('sponsored-task-proofs/'.$request->user()->id, 'local');

        if (! is_string($proofPath) || $proofPath === '') {
            throw ValidationException::withMessages([
                'proof' => 'That image could not be stored. Please try again.',
            ]);
        }

        $submission = $submit->handle(
            $request->user(),
            $sponsoredTask,
            $proofPath,
            isset($data['spent_seconds']) ? (int) $data['spent_seconds'] : null,
        );

        return response()->json([
            'data' => [
                'submission_id' => $submission->id,
                'status' => $submission->status,
                'spent_seconds' => $submission->spent_seconds,
                'reward_minor' => $submission->reward_minor,
                'reward_currency' => $submission->reward_currency,
            ],
            'message' => 'Proof submitted. It is checked automatically and the reward goes to your bonus wallet.',
        ], 201);
    }

    /**
     * The task as the app draws it.
     *
     * `reward_minor` is in the task's own currency; the wallet conversion
     * happens at approval, so the card shows the offered amount, not a
     * conversion that may be a day old.
     *
     * @return array<string, mixed>
     */
    private function payload(SponsoredTask $task): array
    {
        return [
            'id' => $task->id,
            'title' => $task->title,
            'task_type' => $task->task_type,
            'task_type_label' => $task->type()->label(),
            'share_hint' => $task->type()->shareHint(),
            'instruction' => $task->instruction,
            'share_message' => $task->share_message,
            'share_image' => $task->share_image_url,
            'task_url' => $task->task_url,
            'currency' => $task->currency,
            'currency_minor_units' => $task->currency_minor_units,
            'task_reward' => (float) $task->task_reward,
            'reward_minor' => $task->rewardMinor(),
            'total_share' => (int) $task->total_share,
            'maximum_share' => $task->maximum_share === null ? null : (int) $task->maximum_share,
            'publish_date' => $task->publish_date?->toDateString(),
        ];
    }

    /**
     * One submission as the app draws it: the verdict, the money, the timeline
     * and the task itself (the same payload the feed uses, so the task page can
     * be opened from this list without a second round trip).
     *
     * @return array<string, mixed>
     */
    private function submissionPayload(SponsoredTaskSubmission $submission): array
    {
        $task = $submission->task;

        return [
            'id' => $submission->id,
            'status' => $submission->status,
            'status_label' => $submission->statusLabel(),
            'status_tone' => $submission->statusTone(),
            // The proof is still owed AND the task can still take it.
            'can_submit_proof' => $this->canSubmitProof($submission, $task),
            'opened_at' => $submission->opened_at?->toIso8601String(),
            'proof_uploaded_at' => $submission->proof_uploaded_at?->toIso8601String(),
            'decided_at' => $submission->decided_at?->toIso8601String(),
            'spent_seconds' => $submission->spent_seconds,
            'spent_label' => $submission->spentLabel(),
            'reward_minor' => (int) ($submission->reward_minor ?? 0),
            'reward_currency' => $submission->reward_currency,
            'reward_label' => $submission->reward_minor === null ? null : $submission->rewardLabel(),
            'awarded_minor' => $submission->awarded_minor,
            'awarded_currency' => $submission->awarded_currency,
            'awarded_label' => $submission->awardedLabel(),
            'decision_code' => $submission->decision_code,
            'decision_reason' => $submission->decision_reason,
            'task' => $task === null ? null : $this->payload($task),
        ];
    }

    /**
     * Whether a late proof is still accepted for this submission.
     *
     * Same rules as [SubmitSponsoredTask]: the feature is on, the submission is
     * still `opened`, and the task is live and published today. Anything else is
     * a closed door the app must not offer to open.
     */
    private function canSubmitProof(?SponsoredTaskSubmission $submission, ?SponsoredTask $task): bool
    {
        return $submission !== null
            && $submission->status === SponsoredTaskSubmission::STATUS_OPENED
            && $task !== null
            && $this->feed->enabled()
            && $task->isOpen()
            && $task->publish_date?->isToday() === true;
    }

    /**
     * How many submissions sit in each state, for the summary the page opens
     * with.
     *
     * @return array<string, int>
     */
    private function submissionCounts(User $user): array
    {
        $counts = SponsoredTaskSubmission::query()
            ->where('user_id', $user->id)
            ->groupBy('status')
            ->selectRaw('status, count(*) as aggregate')
            ->toBase()
            ->pluck('aggregate', 'status')
            ->map(fn ($value): int => (int) $value)
            ->all();

        return [
            'awaiting_proof' => $counts[SponsoredTaskSubmission::STATUS_OPENED] ?? 0,
            'pending' => $counts[SponsoredTaskSubmission::STATUS_PENDING] ?? 0,
            'approved' => $counts[SponsoredTaskSubmission::STATUS_APPROVED] ?? 0,
            'rejected' => $counts[SponsoredTaskSubmission::STATUS_REJECTED] ?? 0,
            'total' => array_sum($counts),
        ];
    }

    private function disabled(): JsonResponse
    {
        return response()->json([
            'data' => [],
            'enabled' => false,
            'message' => 'Sponsored tasks are not available right now.',
        ]);
    }
}
