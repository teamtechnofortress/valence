<?php

namespace App\Services;

use App\Models\Business;
use App\Models\Setting;

/**
 * Typed per-business settings storage (spec Section 16).
 * Reads fall back to the registry default in config/settings.php.
 */
class Settings
{
    /** @var array<int, array<string,mixed>> per-business cache for the current request */
    private array $cache = [];

    public static function definitions(): array
    {
        $defs = [];
        foreach (config('settings.groups') as $group => $g) {
            foreach ($g['fields'] as $key => $def) {
                $defs[$key] = $def + ['group' => $group];
            }
        }

        return $defs;
    }

    public function definition(string $key): array
    {
        return self::definitions()[$key] ?? throw new \InvalidArgumentException("Unknown setting [$key]");
    }

    private function load(int $businessId): array
    {
        if (! isset($this->cache[$businessId])) {
            $this->cache[$businessId] = Setting::withoutGlobalScopes()
                ->where('business_id', $businessId)->pluck('value', 'key')
                ->map(fn ($v) => json_decode($v, true))->all();
        }

        return $this->cache[$businessId];
    }

    public function get(Business|int $business, string $key): mixed
    {
        $id = $business instanceof Business ? $business->id : $business;
        $def = $this->definition($key);
        $stored = $this->load($id);

        if (array_key_exists($key, $stored)) {
            return $stored[$key];
        }
        // Payment-method list defaults to every default method enabled.
        if ($key === 'enabled_payment_methods') {
            return config('wholesale.payment_methods');
        }

        return $def['default'];
    }

    public function set(Business|int $business, string $key, mixed $value): void
    {
        $id = $business instanceof Business ? $business->id : $business;
        $this->definition($key);
        Setting::withoutGlobalScopes()->updateOrCreate(
            ['business_id' => $id, 'key' => $key],
            ['value' => json_encode($value)],
        );
        unset($this->cache[$id]);
    }

    /** Free-form (registry-less) values such as the per-role discount-limit map. */
    public function getRaw(Business|int $business, string $key, mixed $default = null): mixed
    {
        $id = $business instanceof Business ? $business->id : $business;

        return $this->load($id)[$key] ?? $default;
    }

    public function setRaw(Business|int $business, string $key, mixed $value): void
    {
        $id = $business instanceof Business ? $business->id : $business;
        Setting::withoutGlobalScopes()->updateOrCreate(
            ['business_id' => $id, 'key' => $key],
            ['value' => json_encode($value)],
        );
        unset($this->cache[$id]);
    }

    public function forget(): void
    {
        $this->cache = [];
    }

    /** Max discount % for a role (spec Sections 7/16). Unset roles get 0. */
    public function maxDiscountFor(Business|int $business, int $roleId): float
    {
        $map = $this->getRaw($business, 'discount_limits', []);

        return (float) ($map[$roleId] ?? 0);
    }
}
