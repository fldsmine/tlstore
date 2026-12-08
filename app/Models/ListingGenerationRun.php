<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * One administrator's press of "Generate with <agent>".
 *
 * The admin console does not run `listings:generate` inside the request: a run
 * costs a model call plus up to four artwork downloads, which is far longer
 * than a browser or a gateway will wait. The page records the request here,
 * queues the job, and polls this row until the command has written its output.
 */
class ListingGenerationRun extends Model
{
    public const STATUS_QUEUED = 'queued';
    public const STATUS_RUNNING = 'running';
    public const STATUS_SUCCEEDED = 'succeeded';
    public const STATUS_FAILED = 'failed';

    /** The wording the console uses for each state. */
    public const STATUS_LABELS = [
        self::STATUS_QUEUED => 'Queued',
        self::STATUS_RUNNING => 'Generating',
        self::STATUS_SUCCEEDED => 'Generated',
        self::STATUS_FAILED => 'Failed',
    ];

    /** Badge tones, matching `.badge.green|gold|red` in the admin layout. */
    public const STATUS_TONES = [
        self::STATUS_QUEUED => '',
        self::STATUS_RUNNING => 'gold',
        self::STATUS_SUCCEEDED => 'green',
        self::STATUS_FAILED => 'red',
    ];

    /** The artwork choices the console offers, mapped to the command's flags. */
    public const ARTWORK_DOWNLOAD = 'download';
    public const ARTWORK_REQUIRE = 'require';
    public const ARTWORK_KEEP = 'keep';

    public const ARTWORK_LABELS = [
        self::ARTWORK_DOWNLOAD => 'Download artwork',
        self::ARTWORK_REQUIRE => 'Download & require artwork',
        self::ARTWORK_KEEP => 'Keep the agent\'s image URLs',
    ];

    protected $fillable = [
        'admin_id', 'agent', 'count', 'download_images', 'require_images', 'dry_run',
        'status', 'exit_code', 'output', 'message', 'started_at', 'finished_at',
    ];

    protected $casts = [
        'count' => 'integer',
        'download_images' => 'boolean',
        'require_images' => 'boolean',
        'dry_run' => 'boolean',
        'exit_code' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class);
    }

    /**
     * The exact option array `listings:generate` receives.
     *
     * Only flags that are on are passed: Symfony treats an explicit `false` as
     * "the option was given a value", which a `VALUE_NONE` option rejects.
     *
     * @return array<string, int|string|bool>
     */
    public function commandParameters(): array
    {
        $parameters = [
            '--count' => max(1, (int) $this->count),
            '--agent' => (string) $this->agent,
        ];

        // `--no-images` already means "do not fetch artwork", so artwork can
        // never be required on the same run.
        if (! $this->download_images) {
            $parameters['--no-images'] = true;
        } elseif ($this->require_images) {
            $parameters['--require-images'] = true;
        }

        if ($this->dry_run) {
            $parameters['--dry-run'] = true;
        }

        return $parameters;
    }

    /** The command line an administrator would type for this run. */
    public function commandLine(): string
    {
        $parts = ['php artisan listings:generate'];

        foreach ($this->commandParameters() as $option => $value) {
            $parts[] = $value === true ? $option : $option.'='.$value;
        }

        return implode(' ', $parts);
    }

    public function artworkLabel(): string
    {
        if (! $this->download_images) {
            return self::ARTWORK_LABELS[self::ARTWORK_KEEP];
        }

        return $this->require_images
            ? self::ARTWORK_LABELS[self::ARTWORK_REQUIRE]
            : self::ARTWORK_LABELS[self::ARTWORK_DOWNLOAD];
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? Str::headline((string) $this->status);
    }

    public function statusTone(): string
    {
        return self::STATUS_TONES[$this->status] ?? '';
    }

    public function isFinished(): bool
    {
        return in_array($this->status, [self::STATUS_SUCCEEDED, self::STATUS_FAILED], true);
    }

    /** How long the command took, or how long it has been running. */
    public function durationLabel(): ?string
    {
        if ($this->started_at === null) {
            return null;
        }

        $seconds = max(0, (int) $this->started_at->diffInSeconds($this->finished_at ?? now()));

        return $seconds < 60
            ? $seconds.'s'
            : sprintf('%dm %02ds', intdiv($seconds, 60), $seconds % 60);
    }

    /** The one line worth showing without expanding the console output. */
    public function headline(): string
    {
        if (filled($this->message)) {
            return Str::limit((string) $this->message, 160);
        }

        $lines = collect(preg_split('/\R/', (string) $this->output) ?: [])
            ->map(static fn (string $line): string => trim($line))
            ->filter(static fn (string $line): bool => $line !== '');

        return $lines->isEmpty() ? 'No output yet.' : Str::limit((string) $lines->last(), 160);
    }

    /**
     * The shape the console's polling script reads.
     *
     * @return array<string, mixed>
     */
    public function toConsolePayload(): array
    {
        return [
            'id' => (int) $this->id,
            'agent' => (string) $this->agent,
            'actor' => (string) ($this->admin?->full_name ?? 'System'),
            'count' => (int) $this->count,
            'artwork' => $this->artworkLabel(),
            'dry_run' => $this->dry_run,
            'status' => (string) $this->status,
            'status_label' => $this->statusLabel(),
            'status_tone' => $this->statusTone(),
            'exit_code' => $this->exit_code,
            'output' => (string) ($this->output ?? ''),
            'headline' => $this->headline(),
            'duration' => $this->durationLabel(),
            'command' => $this->commandLine(),
            // When the button was pressed, then when the worker picked it up.
            'created_at' => $this->created_at?->toDateTimeString(),
            'started_at' => $this->started_at?->toDateTimeString(),
            'finished_at' => $this->finished_at?->toDateTimeString(),
            'finished' => $this->isFinished(),
        ];
    }
}
