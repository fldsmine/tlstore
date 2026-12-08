<?php

namespace App\Application\Actions\SponsoredTasks;

use App\Features\SponsoredTasks\Application\SponsoredTaskFeed;
use App\Models\SponsoredTask;
use App\Models\SponsoredTaskSubmission;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stamps the moment a member opens a sponsored task.
 *
 * The approval rule measures how long the member stayed on the task page, and
 * the only trustworthy "start" is one the server writes. Opening twice keeps
 * the first timestamp, so closing and reopening the page cannot delay or reset
 * the clock.
 */
final class OpenSponsoredTask
{
    public function __construct(private readonly SponsoredTaskFeed $feed) {}

    public function handle(User $user, SponsoredTask $task): SponsoredTaskSubmission
    {
        return DB::transaction(function () use ($user, $task): SponsoredTaskSubmission {
            $locked = SponsoredTask::query()->lockForUpdate()->findOrFail($task->id);

            $existing = SponsoredTaskSubmission::query()
                ->where('sponsored_task_id', $locked->id)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                if ($existing->status === SponsoredTaskSubmission::STATUS_OPENED) {
                    return $existing->load('task');
                }

                throw ValidationException::withMessages([
                    'task' => 'You have already submitted this sponsored task.',
                ]);
            }

            $this->assertAvailable($locked);

            return SponsoredTaskSubmission::query()->create([
                'sponsored_task_id' => $locked->id,
                'user_id' => $user->id,
                'status' => SponsoredTaskSubmission::STATUS_OPENED,
                'opened_at' => now(),
                'reward_minor' => $locked->rewardMinor(),
                'reward_currency' => $locked->currency,
            ])->load('task');
        });
    }

    private function assertAvailable(SponsoredTask $task): void
    {
        if (! $this->feed->enabled()) {
            throw ValidationException::withMessages([
                'task' => 'Sponsored tasks are not available right now.',
            ]);
        }

        if (! $task->isOpen() || ! $task->publish_date?->isToday()) {
            throw ValidationException::withMessages([
                'task' => 'This sponsored task is no longer available.',
            ]);
        }
    }
}
