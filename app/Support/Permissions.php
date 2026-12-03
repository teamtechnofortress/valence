<?php

namespace App\Support;

/** Read-only access to the permission matrix in config/permissions.php (spec Section 4). */
class Permissions
{
    /** @return array<string, array{label:string, permissions:array<string,string>}> keyed by group */
    public static function groups(): array
    {
        return config('permissions.groups');
    }

    /** @return string[] every permission key, e.g. "sales.refund" */
    public static function all(): array
    {
        $keys = [];
        foreach (self::groups() as $group => $def) {
            foreach (array_keys($def['permissions']) as $action) {
                $keys[] = "$group.$action";
            }
        }

        return $keys;
    }

    public static function exists(string $key): bool
    {
        return in_array($key, self::all(), true);
    }

    public static function label(string $key): string
    {
        [$group, $action] = explode('.', $key, 2) + [1 => ''];

        return self::groups()[$group]['permissions'][$action] ?? $key;
    }

    /** Permission keys for a seeded role blueprint. */
    public static function forBlueprint(array $blueprint): array
    {
        if (! empty($blueprint['all'])) {
            return self::all();
        }
        if (isset($blueprint['except'])) {
            return array_values(array_diff(self::all(), $blueprint['except']));
        }

        return $blueprint['permissions'] ?? [];
    }
}
