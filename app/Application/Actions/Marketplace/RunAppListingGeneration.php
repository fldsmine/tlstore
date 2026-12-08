<?php

declare(strict_types=1);

namespace App\Application\Actions\Marketplace;

use App\Models\ListingGenerationRun;
use App\Services\AppListings\AgentClient;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Throwable;

/**
 * Runs one queued `listings:generate` call and writes the result back.
 *
 * The console never shells out and never calls the model itself: it hands the
 * run to this action (via a job), and this action is the only place that knows
 * how a `ListingGenerationRun` maps onto the command's options. The command
 * keeps full control of agent fallback, validation, artwork and persistence.
 */
final class RunAppListingGeneration
{
    /**
     * Execute the run and record whatever the command printed.
     *
     * Failures are recorded, not rethrown: a dead key or a truncated JSON reply
     * is a normal outcome an operator reads on the page, while an escaping
     * exception would only end up in the queue's failed-jobs table.
     */
    public function handle(ListingGenerationRun $run): ListingGenerationRun
    {
        return $this->execute($run, fn (array $parameters): array => $this->artisan($parameters));
    }

    /**
     * @param  callable(array<string, int|string|bool>): array{exit_code: int, output: string}  $runner
     */
    public function execute(ListingGenerationRun $run, callable $runner): ListingGenerationRun
    {
        $run->forceFill([
            'status' => ListingGenerationRun::STATUS_RUNNING,
            'started_at' => $run->started_at ?? now(),
            'finished_at' => null,
            'message' => null,
        ])->save();

        try {
            $result = $runner($run->commandParameters());
        } catch (Throwable $error) {
            return $this->finish($run, null, '', Str::limit(AgentClient::describe($error), 480));
        }

        $output = (string) ($result['output'] ?? '');
        $exitCode = (int) ($result['exit_code'] ?? 1);

        return $this->finish($run, $exitCode, $output, $this->headline($output));
    }

    private function finish(ListingGenerationRun $run, ?int $exitCode, string $output, string $message): ListingGenerationRun
    {
        $run->forceFill([
            'status' => $exitCode === 0
                ? ListingGenerationRun::STATUS_SUCCEEDED
                : ListingGenerationRun::STATUS_FAILED,
            'exit_code' => $exitCode,
            'output' => $output === '' ? null : $output,
            'message' => $message === '' ? null : $message,
            'finished_at' => now(),
        ])->save();

        return $run;
    }

    /**
     * Call the command and keep its console output.
     *
     * `Artisan::output()` returns the buffer of the last `Artisan::call()`, so
     * the whole table the command prints lands on the run row for the page.
     *
     * @param  array<string, int|string|bool>  $parameters
     * @return array{exit_code: int, output: string}
     */
    private function artisan(array $parameters): array
    {
        $exitCode = Artisan::call('listings:generate', $parameters);

        return ['exit_code' => (int) $exitCode, 'output' => trim((string) Artisan::output())];
    }

    /** The command's last word — the summary line, not the table above it. */
    private function headline(string $output): string
    {
        $lines = collect(preg_split('/\R/', $output) ?: [])
            ->map(static fn (string $line): string => trim($line))
            ->filter(static fn (string $line): bool => $line !== '');

        return $lines->isEmpty() ? '' : Str::limit((string) $lines->last(), 480);
    }
}
