<?php

namespace App\Enums;

/**
 * Lifecycle of a sponsored task.
 *
 * `Draft` is the state the console creates a task in: it is visible to admins
 * only. `Active` is what the member feed reads — together with today's
 * `publish_date`. `Paused` keeps everything but stops offering it, and
 * `Completed` is the resting state once the slots are gone.
 */
enum SponsoredTaskStatus: string
{
    case Draft = 'draft';
    case Active = 'active';
    case Paused = 'paused';
    case Completed = 'completed';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Active => 'Live',
            self::Paused => 'Paused',
            self::Completed => 'Completed',
        };
    }

    /** Badge tone the admin console understands. */
    public function tone(): string
    {
        return match ($this) {
            self::Draft => 'muted',
            self::Active => 'live',
            self::Paused => 'warn',
            self::Completed => 'done',
        };
    }

    /** Only a live task can be opened or submitted. */
    public function isLive(): bool
    {
        return $this === self::Active;
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
