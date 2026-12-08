<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Application\Actions\Marketplace\RunAppListingGeneration;
use App\Models\ListingGenerationRun;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use Throwable;

/**
 * One queued `listings:generate` run, triggered from the admin console.
 *
 * Deliberately not `ShouldBeUnique`: the console already refuses a second
 * pending run for the same agent, and two different agents may usefully run at
 * once. `$timeout` covers the configured model timeout plus the artwork
 * downloads, so a timed-out run is marked failed instead of lying "generating"
 * until somebody notices.
 */
final class GenerateAppListingsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** A model call (180s by default) plus up to four artwork downloads. */
    public int $timeout = 900;

    /** Retrying would pay for the same listing twice. */
    public int $tries = 1;

    /** A timed-out worker must still leave the run in a finished state. */
    public bool $failOnTimeout = true;

    public function __construct(public int $runId)
    {
    }

    public function handle(RunAppListingGeneration $action): void
    {
        $run = ListingGenerationRun::query()->find($this->runId);

        // Deleted, or somebody already finished it: nothing to spend money on.
        if ($run === null || $run->isFinished()) {
            return;
        }

        $action->handle($run);
    }

    /** Anything that killed the worker itself — a fatal, a timeout, a restart. */
    public function failed(?Throwable $error): void
    {
        ListingGenerationRun::query()
            ->whereKey($this->runId)
            ->whereIn('status', [ListingGenerationRun::STATUS_QUEUED, ListingGenerationRun::STATUS_RUNNING])
            ->update([
                'status' => ListingGenerationRun::STATUS_FAILED,
                'message' => Str::limit(
                    $error === null ? 'The queue worker stopped before the run finished.' : $error->getMessage(),
                    480
                ),
                'finished_at' => now(),
                'updated_at' => now(),
            ]);
    }
}
