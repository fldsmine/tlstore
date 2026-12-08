<?php

namespace App\Application\Actions\SponsoredTasks;

use App\Application\Actions\Wallets\CreditUserWallet;
use App\Enums\SponsoredTaskStatus;
use App\Enums\WalletType;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Notification;
use App\Models\SponsoredTask;
use App\Models\SponsoredTaskSubmission;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Approves or rejects one sponsored-task proof.
 *
 * Approval pays the task reward into the **bonus** wallet through
 * CreditUserWallet, which converts the amount into the member's wallet currency
 * and records the conversion in the ledger entry. Rejection costs nothing and
 * closes the task for that member for good.
 *
 * Called by the auto-approval command (no admin) and available to a moderator
 * (an admin is recorded in the audit log).
 */
final class DecideSponsoredTaskSubmission
{
    public function handle(
        SponsoredTaskSubmission $submission,
        string $decision,
        string $code,
        ?string $reason = null,
        ?Admin $admin = null,
    ): SponsoredTaskSubmission {
        if (! in_array($decision, [SponsoredTaskSubmission::STATUS_APPROVED, SponsoredTaskSubmission::STATUS_REJECTED], true)) {
            throw ValidationException::withMessages([
                'decision' => 'A sponsored task can only be approved or rejected.',
            ]);
        }

        return DB::transaction(function () use ($submission, $decision, $code, $reason, $admin): SponsoredTaskSubmission {
            $submission = SponsoredTaskSubmission::query()->lockForUpdate()->findOrFail($submission->id);

            if ($submission->status !== SponsoredTaskSubmission::STATUS_PENDING) {
                throw ValidationException::withMessages([
                    'submission' => 'This sponsored task proof has already been decided.',
                ]);
            }

            $task = SponsoredTask::query()->lockForUpdate()->findOrFail($submission->sponsored_task_id);
            $user = $submission->user;
            $now = now();

            $submission->status = $decision;
            $submission->decision_code = $code;
            $submission->decision_reason = $reason;
            $submission->decided_at = $now;

            if ($decision === SponsoredTaskSubmission::STATUS_APPROVED) {
                $ledger = app(CreditUserWallet::class)->handle(
                    $user,
                    WalletType::Bonus,
                    (int) $submission->reward_minor,
                    (string) $submission->reward_currency,
                    'sponsored_task_reward',
                    'sponsored_task_submission',
                    (int) $submission->id,
                    'sponsored-task-reward-'.$submission->id,
                    'Sponsored task reward: '.$task->title,
                    $now,
                );

                $submission->awarded_minor = (int) $ledger->amount_minor;
                $submission->awarded_currency = (string) ($ledger->wallet?->currency
                    ?? $user->wallet_currency
                    ?? 'USD');

                $task->total_share = (int) $task->total_share + 1;

                if ($task->maximum_share !== null && $task->total_share >= (int) $task->maximum_share) {
                    $task->status = SponsoredTaskStatus::Completed;
                }

                Notification::query()->firstOrCreate(
                    ['notification_key' => 'sponsored-task-decision-'.$submission->id],
                    [
                        'user_id' => $user->id,
                        'type' => 'sponsored_task_decision',
                        'title' => 'Sponsored task approved',
                        'body' => 'Your proof for "'.$task->title.'" was approved. The reward was added to your bonus wallet.',
                        'data' => [
                            'sponsored_task_id' => $task->id,
                            'submission_id' => $submission->id,
                            'status' => SponsoredTaskSubmission::STATUS_APPROVED,
                            'awarded_minor' => $submission->awarded_minor,
                            'awarded_currency' => $submission->awarded_currency,
                        ],
                    ],
                );
            } else {
                Notification::query()->firstOrCreate(
                    ['notification_key' => 'sponsored-task-decision-'.$submission->id],
                    [
                        'user_id' => $user->id,
                        'type' => 'sponsored_task_decision',
                        'title' => 'Sponsored task not approved',
                        'body' => 'Your proof for "'.$task->title.'" was not approved. '.($reason ?? 'Please review the task requirements.'),
                        'data' => [
                            'sponsored_task_id' => $task->id,
                            'submission_id' => $submission->id,
                            'status' => SponsoredTaskSubmission::STATUS_REJECTED,
                            'reason' => $reason,
                        ],
                    ],
                );
            }

            $submission->save();
            $task->save();

            Transaction::query()
                ->where('reference', 'sponsored-task-submission:'.$submission->id)
                ->update(['status' => $decision, 'updated_at' => $now]);

            if ($admin !== null) {
                AuditLog::query()->create([
                    'actor_admin_id' => $admin->id,
                    'action' => 'sponsored_task.'.$decision,
                    'entity_type' => 'sponsored_task_submission',
                    'entity_id' => (string) $submission->id,
                    'after_values' => ['decision' => $decision, 'code' => $code, 'reason' => $reason],
                    'created_at' => $now,
                ]);
            }

            return $submission->refresh();
        });
    }
}
