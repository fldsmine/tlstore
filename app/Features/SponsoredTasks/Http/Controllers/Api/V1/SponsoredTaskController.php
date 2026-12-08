<?php

namespace App\Features\SponsoredTasks\Http\Controllers\Api\V1;

use App\Application\Actions\SponsoredTasks\OpenSponsoredTask;
use App\Application\Actions\SponsoredTasks\SubmitSponsoredTask;
use App\Features\SponsoredTasks\Application\SponsoredTaskFeed;
use App\Features\SponsoredTasks\Application\SponsoredTaskSettings;
use App\Models\SponsoredTask;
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

    private function disabled(): JsonResponse
    {
        return response()->json([
            'data' => [],
            'enabled' => false,
            'message' => 'Sponsored tasks are not available right now.',
        ]);
    }
}
