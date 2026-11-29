<?php

namespace App\Features\Admin\Support;

use App\Enums\AdminRole;

/**
 * Reads config/admin_permissions.php.
 *
 * Controllers, route middleware, the sidebar and the "Roles & permissions"
 * panel all ask this class instead of carrying their own role arrays, so the
 * policy lives in exactly one file.
 */
final class AdminPermissions
{
    /**
     * @return array<int, string>
     */
    public static function roles(): array
    {
        return array_values((array) config('admin_permissions.roles', AdminRole::values()));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function areas(): array
    {
        return (array) config('admin_permissions.areas', []);
    }

    /**
     * @return array<string, string> area => label
     */
    public static function areaLabels(): array
    {
        $labels = [];
        foreach (self::areas() as $key => $area) {
            $labels[$key] = (string) ($area['label'] ?? $key);
        }

        return $labels;
    }

    /**
     * @return array<int, string>
     */
    public static function areaRoles(string $area): array
    {
        // Area keys contain dots (`users.wallet`, `settings.api-keys`), which
        // config() would read as nested keys — index the array directly.
        $areas = (array) config('admin_permissions.areas', []);

        return array_values(array_map('strval', (array) ($areas[$area]['roles'] ?? [])));
    }

    public static function allows(?string $role, string $area): bool
    {
        return in_array((string) $role, self::areaRoles($area), true);
    }

    /**
     * @return array<string, string> module key => area
     */
    public static function moduleMap(): array
    {
        return (array) config('admin_permissions.modules', []);
    }

    public static function allowsModule(?string $role, string $module): bool
    {
        $area = self::moduleMap()[$module] ?? null;

        return is_string($area) && self::allows($role, $area);
    }

    /**
     * Areas a role may use, keyed by area.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function areasFor(?string $role): array
    {
        return array_filter(
            self::areas(),
            static fn (array $area): bool => in_array((string) $role, array_map('strval', (array) ($area['roles'] ?? [])), true),
        );
    }

    /**
     * The matrix the "Roles & permissions" panel renders.
     *
     * @return array<int, array{group: string, areas: array<int, array{key: string, label: string, roles: array<int, string>}>}>
     */
    public static function matrix(): array
    {
        $grouped = [];

        foreach (self::areas() as $key => $area) {
            $group = (string) ($area['group'] ?? 'Workspace');
            $grouped[$group][] = [
                'key' => (string) $key,
                'label' => (string) ($area['label'] ?? $key),
                'roles' => array_values(array_map('strval', (array) ($area['roles'] ?? []))),
            ];
        }

        $preferred = ['Workspace', 'Money', 'Marketplace & content', 'Moderation', 'Messaging', 'Configuration'];
        $ordered = [];

        foreach ($preferred as $group) {
            if (isset($grouped[$group])) {
                $ordered[] = ['group' => $group, 'areas' => $grouped[$group]];
                unset($grouped[$group]);
            }
        }

        foreach ($grouped as $group => $areas) {
            $ordered[] = ['group' => (string) $group, 'areas' => $areas];
        }

        return $ordered;
    }

    /**
     * Modules a role may open, with their guarding area.
     *
     * @return array<string, string>
     */
    public static function modulesFor(?string $role): array
    {
        return array_filter(
            self::moduleMap(),
            static fn (string $area): bool => self::allows($role, $area),
        );
    }
}
