<?php

namespace App\Application\Actions\SponsoredTasks;

use App\Application\Money\CurrencyMinorUnits;
use App\Features\SponsoredTasks\Application\SponsoredTaskFeed;
use App\Models\Notification;
use App\Models\SponsoredTask;
use App\Models\SponsoredTaskSubmission;
use App\Models\Transaction;
use App\Models\User;
use App\Enums\TransactionType;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Records the proof for a sponsored task and queues it for the auto-approver.
 *
 * Time on the task is measured on the server from `opened_at` to the moment the
 * proof lands. The client's own seconds are only a fallback for a member whose
 * open call never arrived (an offline start, a lost request); they can never
 * shorten or lengthen a measurement the server already has.
 */
final class SubmitSponsoredTask
{
    public function __construct(private readonly SponsoredTaskFeed $feed) {}

    public function handle(User $user, SponsoredTask $task, string $proofPath, ?int $clientSeconds = null): SponsoredTaskSubmission
    {
        return DB::transaction(function () use ($user, $task, $proofPath, $clientSeconds): SponsoredTaskSubmission {
            $locked = SponsoredTask::query()->lockForUpdate()->findOrFail($task->id);

            if (! $this->feed->enabled() || ! $locked->isOpen() || ! $locked->publish_date?->isToday()) {
                throw ValidationException::withMessages([
                    'task' => 'This sponsored task is no longer available.',
                ]);
            }

            $submission = SponsoredTaskSubmission::query()
                ->where('sponsored_task_id', $locked->id)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if ($submission !== null && $submission->status !== SponsoredTaskSubmission::STATUS_OPENED) {
                throw ValidationException::withMessages([
                    'task' => 'You have already submitted this sponsored task.',
                ]);
            }

            $now = now();

            if ($submission === null) {
                // The page never announced itself (an offline start, a lost
                // request). The server has no start time to measure from, so
                // `opened_at` stays empty and the member's own stopwatch is
                // the only reading there is.
                $submission = SponsoredTaskSubmission::query()->create([
                    'sponsored_task_id' => $locked->id,
                    'user_id' => $user->id,
                    'status' => SponsoredTaskSubmission::STATUS_OPENED,
                    'opened_at' => null,
                    'reward_minor' => $locked->rewardMinor(),
                    'reward_currency' => $locked->currency,
                ]);
            }

            $serverSeconds = $submission->opened_at !== null
                ? max(0, (int) $submission->opened_at->diffInSeconds($now))
                : null;

            $spentSeconds = $serverSeconds ?? max(0, (int) ($clientSeconds ?? 0));

            $submission->update([
                'status' => SponsoredTaskSubmission::STATUS_PENDING,
                'proof_path' => $proofPath,
                'proof_uploaded_at' => $now,
                'spent_seconds' => $spentSeconds,
                'reward_minor' => $locked->rewardMinor(),
                'reward_currency' => $locked->currency,
            ]);

            Notification::query()->firstOrCreate(
                ['notification_key' => 'sponsored-task-submitted-'.$submission->id],
                [
                    'user_id' => $user->id,
                    'type' => 'sponsored_task_submitted',
                    'title' => 'Proof received: '.$locked->title,
                    'body' => 'Your proof for "'.$locked->title.'" was submitted and is awaiting verification.',
                    'data' => [
                        'sponsored_task_id' => $locked->id,
                        'submission_id' => $submission->id,
                        'status' => SponsoredTaskSubmission::STATUS_PENDING,
                    ],
                ],
            );

            $currency = strtoupper((string) $submission->reward_currency);

            Transaction::query()->updateOrCreate(
                ['reference' => 'sponsored-task-submission:'.$submission->id],
                [
                    'user_id' => $user->id,
                    'type' => TransactionType::SPONSORED_TASK->value,
                    'direction' => 'credit',
                    'amount' => CurrencyMinorUnits::fromMinor((int) $submission->reward_minor, $currency),
                    'fee' => 0,
                    'wallet' => null,
                    'status' => 'pending',
                    'description' => 'Sponsored task: '.$locked->title,
                    'meta' => [
                        'currency' => $currency,
                        'currency_minor_units' => CurrencyMinorUnits::precision($currency),
                        'amount_minor' => (int) $submission->reward_minor,
                        'sponsored_task_id' => $locked->id,
                        'submission_id' => $submission->id,
                        'task_type' => $locked->task_type,
                    ],
                ],
            );

            return $submission->refresh()->load('task');
        });
    }
}
