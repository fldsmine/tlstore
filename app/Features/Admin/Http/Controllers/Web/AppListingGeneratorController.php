<?php

declare(strict_types=1);

namespace App\Features\Admin\Http\Controllers\Web;

use App\Features\Admin\Support\AdminAuditLogger;
use App\Features\Admin\Support\AdminPermissions;
use App\Jobs\GenerateAppListingsJob;
use App\Models\Admin;
use App\Models\ListingGenerationRun;
use App\Services\AppListings\AgentPool;
use App\Services\AppListings\ListingRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Admin console → AI listing generator.
 *
 * The page is the operator's side of `php artisan listings:generate`: it shows
 * every configured agent with what it would run, and gives each one its own
 * button. Nothing here talks to a model — the button records the request, the
 * job runs the command, and this page polls the run for the console output.
 *
 * Runs are queued rather than executed inside the request because a single
 * listing costs a model call plus artwork downloads, well past any gateway
 * timeout; the page therefore always shows the command it dispatched, so an
 * operator can reproduce or re-run it by hand.
 */
final class AppListingGeneratorController
{
    private const AREA = 'listings-generator';

    /** How many runs the history table keeps on screen. */
    private const PER_PAGE = 15;

    public function index(AgentPool $pool, ListingRepository $repository): View
    {
        $this->authorizeAccess();

        $maxCount = max(1, (int) config('ai-listings.max_count', 3));
        // A button press buys one listing by default: the operator can ask for
        // up to `max_count`, but a stray click must not cost a full batch.
        $defaultCount = min($maxCount, 1);
        $templates = $repository->publishedTemplateVersions();

        $configured = collect($pool->configured())
            ->map(fn (array $agent): array => [
                'name' => (string) $agent['name'],
                'driver' => (string) ($agent['driver'] ?? 'openai'),
                'model' => (string) ($agent['model'] ?? '—'),
                'base_url' => (string) ($agent['base_url'] ?? '—'),
                'weight' => max(1, (int) ($agent['weight'] ?? 1)),
                'temperature' => $agent['temperature'] ?? null,
                'json_mode' => (bool) ($agent['json_mode'] ?? false),
                'ready' => $pool->isReady($agent),
                'reason' => $pool->readiness($agent),
            ])
            ->values();

        // Only agents the command would actually accept get a card; an agent
        // with no key is not offered a button it can never honour. What is
        // missing is still named below the cards, next to the way to fix it.
        $agents = $configured->where('ready', true)->values();

        $missing = $configured
            ->reject(static fn (array $agent): bool => $agent['ready'])
            ->map(static fn (array $agent): array => [
                'name' => $agent['name'],
                'reason' => (string) ($agent['reason'] ?? 'Not ready.'),
            ])
            ->values()
            ->all();

        $runs = ListingGenerationRun::query()
            ->with('admin:id,full_name')
            ->latest('id')
            ->limit(self::PER_PAGE)
            ->get();

        return view('admin.listings-generator.index', [
            'title' => 'AI listing generator',
            'agents' => $agents,
            'readyCount' => $agents->count(),
            'configuredCount' => $configured->count(),
            'missing' => $missing,
            'settings_url' => route('admin.settings.index', ['tab' => 'environment']),
            'runs' => $runs,
            'maxCount' => $maxCount,
            'defaultCount' => $defaultCount,
            'preflight' => [
                'templates' => $templates->count(),
                'template_names' => $templates
                    ->map(static fn ($version): string => sprintf(
                        '%s (v%s)',
                        $version->template?->name ?? 'Question template',
                        $version->version
                    ))
                    ->take(4)
                    ->values()
                    ->all(),
                'apps' => count($repository->existing()),
                'disk' => (string) config('ai-listings.disk', 'public'),
                'require_images' => (bool) config('ai-listings.require_images', true),
                'timeout' => (int) config('ai-listings.timeout', 180),
                'queue' => (string) config('queue.default'),
            ],
            'config' => [
                'endpoints' => [
                    'run' => route('admin.listings-generator.run'),
                    'runs' => route('admin.listings-generator.runs'),
                ],
                'pending' => $runs->reject(static fn (ListingGenerationRun $run): bool => $run->isFinished())->count(),
                'poll_ms' => 3000,
                'artwork' => ListingGenerationRun::ARTWORK_LABELS,
            ],
        ]);
    }

    /**
     * Queue one run for one agent.
     *
     * Every refusal is answered here rather than in the job: an unpublished
     * question template or an agent with no key would otherwise cost a queue
     * round-trip to say what the page could have said at once.
     */
    public function run(Request $request, AgentPool $pool, ListingRepository $repository): JsonResponse
    {
        $this->authorizeAccess();

        $maxCount = max(1, (int) config('ai-listings.max_count', 3));

        $data = $request->validate([
            'agent' => ['required', 'string', 'max:64'],
            'count' => ['nullable', 'integer', 'min:1', 'max:'.$maxCount],
            'artwork' => ['nullable', 'string', 'in:'.implode(',', array_keys(ListingGenerationRun::ARTWORK_LABELS))],
            'dry_run' => ['sometimes', 'boolean'],
        ]);

        $agent = $pool->find((string) $data['agent']);

        if ($agent === null) {
            throw ValidationException::withMessages([
                'agent' => 'That agent is not in config/ai-listings.php any more. Reload the page.',
            ]);
        }

        if (! $pool->isReady($agent)) {
            throw ValidationException::withMessages([
                'agent' => $agent['name'].' cannot run yet. '.$pool->readiness($agent),
            ]);
        }

        if ($repository->publishedTemplateVersions()->isEmpty()) {
            throw ValidationException::withMessages([
                'agent' => 'Nothing to generate into: publish a review-question template first.',
            ]);
        }

        $active = ListingGenerationRun::query()
            ->where('agent', (string) $agent['name'])
            ->whereIn('status', [ListingGenerationRun::STATUS_QUEUED, ListingGenerationRun::STATUS_RUNNING])
            ->exists();

        if ($active) {
            return response()->json([
                'message' => $agent['name'].' is already generating a listing. Wait for it to finish — two runs at once would pay twice.',
            ], 409);
        }

        $artwork = (string) ($data['artwork'] ?? ListingGenerationRun::ARTWORK_DOWNLOAD);

        $run = ListingGenerationRun::query()->create([
            'admin_id' => $this->admin()->id,
            'agent' => (string) $agent['name'],
            'count' => (int) ($data['count'] ?? min($maxCount, 1)),
            'download_images' => $artwork !== ListingGenerationRun::ARTWORK_KEEP,
            'require_images' => $artwork === ListingGenerationRun::ARTWORK_REQUIRE,
            'dry_run' => (bool) ($data['dry_run'] ?? false),
            'status' => ListingGenerationRun::STATUS_QUEUED,
        ]);

        GenerateAppListingsJob::dispatch((int) $run->id);

        app(AdminAuditLogger::class)->log(
            'listing_generation.queued',
            $run,
            null,
            [
                'agent' => $run->agent,
                'count' => $run->count,
                'command' => $run->commandLine(),
            ],
            $this->admin()->id,
        );

        return response()->json([
            'message' => 'Queued '.$run->commandLine().'. The output appears below when the worker finishes.',
            'run' => $run->load('admin:id,full_name')->toConsolePayload(),
        ], 201);
    }

    /** The polling endpoint behind the run table. */
    public function runs(): JsonResponse
    {
        $this->authorizeAccess();

        $runs = ListingGenerationRun::query()
            ->with('admin:id,full_name')
            ->latest('id')
            ->limit(self::PER_PAGE)
            ->get();

        return response()->json([
            'runs' => $runs->map(static fn (ListingGenerationRun $run): array => $run->toConsolePayload())->all(),
            'pending' => ListingGenerationRun::query()
                ->whereIn('status', [ListingGenerationRun::STATUS_QUEUED, ListingGenerationRun::STATUS_RUNNING])
                ->count(),
            'server_time' => now()->toDateTimeString(),
        ]);
    }

    private function admin(): Admin
    {
        /** @var Admin $admin */
        $admin = Auth::guard('admin')->user();

        return $admin;
    }

    private function authorizeAccess(): void
    {
        abort_unless(AdminPermissions::allows(Auth::guard('admin')->user()?->role, self::AREA), 403);
    }
}
