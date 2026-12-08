<?php

namespace App\Features\SponsoredTasks\Application;

use App\Models\SponsoredTask;
use App\Models\SponsoredTaskSubmission;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * What the member sees on the dashboard.
 *
 * Two rules shape the list, and both live here so the API, the screen and the
 * approval command cannot drift apart:
 *
 *   1. only tasks published today and currently live — yesterday's task retires
 *      itself without a cleanup job;
 *   2. never a task the member already opened or finished, so a submitted task
 *      disappears from the strip immediately.
 */
final class SponsoredTaskFeed
{
    public function __construct(private readonly SponsoredTaskSettings $settings) {}

    public function enabled(): bool
    {
        return $this->settings->enabled();
    }

    /**
     * Today's sponsored tasks this member has not attempted yet.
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
            ->whereNotIn('id', SponsoredTaskSubmission::query()
                ->select('sponsored_task_id')
                ->where('user_id', $user->id))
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

        return ! $task->submissions()->where('user_id', $user->id)->exists();
    }
}
