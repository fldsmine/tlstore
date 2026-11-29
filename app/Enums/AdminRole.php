<?php

namespace App\Enums;

/**
 * The five administrator roles.
 *
 * Stored as a string in `admins.role` (the column is not cast, so every
 * comparison in the codebase stays a plain string). This enum is the canonical
 * list: validation, labels, the account editor and the permission map all read
 * it from here instead of repeating the values.
 */
enum AdminRole: string
{
    case SuperAdmin = 'super_admin';
    case Admin = 'admin';
    case ContentAdmin = 'content_admin';
    case Moderator = 'moderator';
    case Finance = 'finance';

    public function label(): string
    {
        return match ($this) {
            self::SuperAdmin => 'Super administrator',
            self::Admin => 'Administrator',
            self::ContentAdmin => 'Content administrator',
            self::Moderator => 'Moderator',
            self::Finance => 'Finance',
        };
    }

    public function summary(): string
    {
        return match ($this) {
            self::SuperAdmin => 'Full access, including administrator accounts, system settings and impersonation.',
            self::Admin => 'Everything operational, including money queues and messaging. No settings, API keys, administrator accounts or impersonation.',
            self::ContentAdmin => 'Catalog and editorial only: apps, ads, packages, questionnaires, review campaigns and social platforms.',
            self::Moderator => 'Queue work: reviews, social rewards, reports, campaign requests, support tickets and user sanctions.',
            self::Finance => 'Money queues and method catalogs, plus read-only user accounts and wallet adjustments.',
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $role): string => $role->value, self::cases());
    }

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        $labels = [];
        foreach (self::cases() as $role) {
            $labels[$role->value] = $role->label();
        }

        return $labels;
    }

    public static function labelFor(?string $value): string
    {
        $role = self::tryFrom((string) $value);

        return $role?->label() ?? ucfirst(str_replace('_', ' ', (string) $value));
    }

    public static function isKnown(?string $value): bool
    {
        return self::tryFrom((string) $value) !== null;
    }
}
