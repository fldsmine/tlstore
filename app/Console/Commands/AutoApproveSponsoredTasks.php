<?php

namespace App\Console\Commands;

use App\Application\Actions\SponsoredTasks\DecideSponsoredTaskSubmission;
use App\Features\SponsoredTasks\Application\SponsoredTaskSettings;
use App\Models\SponsoredTaskSubmission;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The sponsored-task approval rule.
 *
 * A proof is decided only after the configured wait
 * (`app.auto_approve_sponsor_task.delay_minutes`), and it is approved only when
 * **both** halves hold:
 *
 *   1. the member uploaded an image as proof, and
 *   2. the time they spent on the task page — server-measured from `opened_at`
 *      to the upload — is at least `app.auto_approve_sponsor_task.spent_time`
 *      seconds.
 *
 * Anything else is rejected with the code that explains why, so the member's
 * notification says something useful. A delay of 0 disables the command, the
 * same way the ad-share and review switches read.
 */
class AutoApproveSponsoredTasks extends Command
{
    protected $signature = 'app:auto-approve-sponsored-tasks
        {--limit=200 : Maximum pending proofs to process}';

    protected $description = 'Auto-approve sponsored task proofs that carry an image and enough tracked time';

    public function handle(
        SponsoredTaskSettings $settings,
        DecideSponsoredTaskSubmission $decide
    ): int {
        $startedAt = microtime(true);
        $delay = $settings->delayMinutes();
        $minimumSeconds = $settings->minimumSeconds();

        $report = [
            'started_at' => now()->toDateTimeString(),
            'status' => 'running',
            'delay_minutes' => $delay,
            'minimum_seconds' => $minimumSeconds,
            'total_checked' => 0,
            'approved' => 0,
            'rejected' => 0,
            'skipped' => 0,
            'failed' => 0,
            'events' => [],
        ];

        if ($delay === 0) {
            $this->info('Automatic approval is disabled (delay is 0 minutes).');

            $report['status'] = 'disabled';
            $this->writeReport($report, $startedAt);

            return self::SUCCESS;
        }

        $limit = min(max((int) $this->option('limit'), 1), 2000);

        $submissions = SponsoredTaskSubmission::query()
            ->with('task')
            ->pending()
            ->whereNotNull('proof_uploaded_at')
            ->where('proof_uploaded_at', '<=', now()->subMinutes($delay))
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $report['total_checked'] = $submissions->count();

        foreach ($submissions as $submission) {
            $base = [
                'submission_id' => $submission->id,
                'task_id' => $submission->sponsored_task_id,
                'user_id' => $submission->user_id,
                'spent_seconds' => (int) $submission->spent_seconds,
            ];

            try {
                $hasProof = is_string($submission->proof_path) && trim($submission->proof_path) !== '';

                if (! $hasProof) {
                    $decide->handle(
                        $submission,
                        SponsoredTaskSubmission::STATUS_REJECTED,
                        'missing_proof',
                        'No proof image was attached to this sponsored task.',
                    );

                    $report['rejected']++;
                    $report['events'][] = [...$base, 'status' => 'rejected', 'code' => 'missing_proof'];

                    continue;
                }

                if ((int) $submission->spent_seconds < $minimumSeconds) {
                    $decide->handle(
                        $submission,
                        SponsoredTaskSubmission::STATUS_REJECTED,
                        'insufficient_time',
                        'The task was finished faster than the time the task page requires.',
                    );

                    $report['rejected']++;
                    $report['events'][] = [...$base, 'status' => 'rejected', 'code' => 'insufficient_time'];

                    continue;
                }

                $decided = $decide->handle(
                    $submission,
                    SponsoredTaskSubmission::STATUS_APPROVED,
                    'app_auto_approved',
                    'Automatically approved: proof image present and enough time spent on the task.',
                );

                $report['approved']++;
                $report['events'][] = [
                    ...$base,
                    'status' => 'approved',
                    'awarded_minor' => $decided->awarded_minor,
                    'awarded_currency' => $decided->awarded_currency,
                ];
            } catch (Throwable $exception) {
                $report['failed']++;
                $report['events'][] = [
                    ...$base,
                    'status' => 'failed',
                    'error' => $exception->getMessage(),
                ];

                $this->warn(
                    "Could not decide sponsored-task proof {$submission->id}: {$exception->getMessage()}"
                );
            }
        }

        $report['status'] = $report['failed'] > 0 ? 'completed_with_errors' : 'completed';
        $report['execution_seconds'] = round(microtime(true) - $startedAt, 2);

        $this->writeReport($report, $startedAt);

        $this->table(
            ['Metric', 'Count'],
            [
                ['Total checked', $report['total_checked']],
                ['Approved', $report['approved']],
                ['Rejected', $report['rejected']],
                ['Failed', $report['failed']],
                ['Execution time (seconds)', $report['execution_seconds']],
            ]
        );

        $this->info(
            "Approved {$report['approved']} sponsored task(s); ".
            "rejected {$report['rejected']}; failed {$report['failed']}. ".
            "Wait time: {$delay} minute(s), minimum time on task: {$minimumSeconds} second(s)."
        );

        return $report['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @param array<string, mixed> $report */
    private function writeReport(array $report, float $startedAt): void
    {
        $report['finished_at'] = now()->toDateTimeString();

        try {
            Log::channel('sponsored')->info('Sponsored task report', $report);
        } catch (Throwable) {
            // A missing channel must not fail the run.
            Log::info('Sponsored task report', $report);
        }

        $this->line('Sponsored-task approval report saved.');
    }
}
