<?php

namespace App\Features\SponsoredTasks\Application;

use App\Models\SponsoredTask;
use App\Models\SponsoredTaskSubmission;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * What the member sees on the dashboard.
 *
 * Two rules shape the list, and both live here so the API, the screen and the
 * approval command cannot drift apart:
 *
 *   1. only tasks published today and currently live — yesterday's task retires
 *      itself without a cleanup job;
 *   2. never a task the member has already finished. Opening is not finishing:
 *      the card only leaves the strip once a proof is uploaded for it, so a
 *      member who tapped a task and walked away still has it in front of them.
 */
final class SponsoredTaskFeed
{
    public function __construct(private readonly SponsoredTaskSettings $settings) {}

    public function enabled(): bool
    {
        return $this->settings->enabled();
    }

    /**
     * Today's sponsored tasks this member has not finished yet.
     *
     * A task the member opened but never uploaded a proof for is still theirs to
     * finish, so it stays in the strip and the card taps straight back into the
     * upload form (`can_submit_proof` on the task page decides that).
     *
     * @return Collection<int, SponsoredTask>
     */
    public function forUser(User $user): Collection
    {
        if (! $this->enabled()) {
            return new Collection();
        }

        return SponsoredTask::query()
            ->publishedOn()
            ->live()
            ->withSlots()
            ->whereNotIn('id', $this->finishedSubmissions($user->id))
            ->orderByDesc('id')
            ->get();
    }

    /** Whether this task may be opened or submitted by this member right now. */
    public function availableTo(User $user, SponsoredTask $task): bool
    {
        if (! $this->enabled() || ! $task->isOpen()) {
            return false;
        }

        if (! $task->publish_date?->isToday()) {
            return false;
        }

        // An opened task that still owes a proof is not closed to this member:
        // the page reopens the upload form for it. Only an uploaded proof (or a
        // row that has moved on from `opened` some other way) closes the door.
        return ! $this->finishedSubmissions($user->id)
            ->where('sponsored_task_id', $task->id)
            ->exists();
    }

    /**
     * The submissions that make a task "done" for this member.
     *
     * A proof on file is the test, not the status on its own: `opened` means the
     * member looked at the task, which must never cost them the card. The status
     * half of the clause is there for a row a moderator moved on without a proof
     * (a missing-proof rejection), so it cannot reappear as if untouched.
     */
    private function finishedSubmissions(int $userId): Builder
    {
        return SponsoredTaskSubmission::query()
            ->select('sponsored_task_id')
            ->where('user_id', $userId)
            ->where(function (Builder $query): void {
                $query->whereNotNull('proof_uploaded_at')
                    ->orWhere('status', '!=', SponsoredTaskSubmission::STATUS_OPENED);
            });
    }
}
