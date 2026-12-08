<?php

namespace App\Features\SponsoredTasks\Application;

use App\Models\SystemSetting;

/**
 * The three switches behind sponsored tasks.
 *
 * Everything here is deliberately tolerant: a missing row, a value saved as a
 * string by an older console, or a null all fall back to the documented
 * default instead of breaking the feed or the approval command.
 */
final class SponsoredTaskSettings
{
    public const ENABLED_KEY = 'sponsored_tasks.enabled';
    public const DELAY_KEY = 'app.auto_approve_sponsor_task.delay_minutes';
    public const SPENT_KEY = 'app.auto_approve_sponsor_task.spent_time';

    /** Default wait before a proof is decided, in minutes. */
    public const DEFAULT_DELAY_MINUTES = 30;

    /** Default time a member must spend on the task page, in seconds. */
    public const DEFAULT_MINIMUM_SECONDS = 60;

    /** Is the feature offered to members at all? */
    public function enabled(): bool
    {
        $value = $this->raw(self::ENABLED_KEY, true);

        if (is_bool($value)) {
            return $value;
        }

        if (is_array($value)) {
            $value = $value['enabled'] ?? $value['active'] ?? true;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Minutes a proof waits before the auto-approver decides it.
     *
     * 0 turns the command into a no-op, matching the ad-share and review
     * approvals.
     */
    public function delayMinutes(): int
    {
        return $this->bounded(self::DELAY_KEY, self::DEFAULT_DELAY_MINUTES, 0, 10080);
    }

    /** Least number of seconds a member must have spent on the task page. */
    public function minimumSeconds(): int
    {
        return $this->bounded(self::SPENT_KEY, self::DEFAULT_MINIMUM_SECONDS, 0, 86400);
    }

    private function bounded(string $key, int $default, int $min, int $max): int
    {
        $value = $this->raw($key, $default);

        if (is_array($value)) {
            $value = $value['value'] ?? $value['minutes'] ?? $value['seconds'] ?? $default;
        }

        return min(max(is_numeric($value) ? (int) $value : $default, $min), $max);
    }

    private function raw(string $key, mixed $default): mixed
    {
        $value = SystemSetting::query()->where('setting_key', $key)->value('value');

        return $value ?? $default;
    }
}
