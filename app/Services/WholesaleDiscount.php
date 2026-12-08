<?php

namespace App\Services;

use App\Models\Customer;

/**
 * The discount limits management sets: "from so many crates or packs, up to so many percent".
 * While no steps are set, the per-role limits apply as before.
 */
class WholesaleDiscount
{
    public const KEY = 'wholesale_discount';

    /** The most her business gives off the company's price, unless the Owner changes it. */
    public const DEFAULT_MAX = 3.2;

    /** Sold in these, or in bulk, a line counts towards the quantity. */
    public const CASE_UNITS = ['Crate', 'Carton', 'Pack', 'Case', 'Cases'];

    public function __construct(private Settings $settings) {}

    /** @return array{max: float, tiers: list<array{from: float, percent: float}>} smallest quantity first */
    public function get(int $businessId): array
    {
        $saved = $this->settings->getRaw($businessId, self::KEY, []);

        return [
            'max' => (float) ($saved['max'] ?? self::DEFAULT_MAX),
            'tiers' => collect($saved['tiers'] ?? [])
                ->map(fn ($t) => ['from' => (float) $t['from'], 'percent' => (float) $t['percent']])
                ->sortBy('from')->values()->all(),
        ];
    }

    public function save(int $businessId, float $max, array $tiers): void
    {
        $this->settings->setRaw($businessId, self::KEY, ['max' => $max, 'tiers' => array_values($tiers)]);
    }

    /** Crates and packs in these lines (single bottles do not count). */
    public function cases(array $lines): float
    {
        return array_sum(array_map(
            fn ($l) => $l['bulk_unit'] !== null || in_array($l['product']?->unit, self::CASE_UNITS, true) ? (float) $l['quantity'] : 0.0,
            $lines,
        ));
    }

    /**
     * The highest percentage this buyer may have on this many crates, or null when no steps are set.
     * Walk-in customers are treated like wholesale ones; a customer marked retail pays the company price.
     */
    public function limit(int $businessId, ?Customer $customer, float $cases): ?float
    {
        $tiers = $this->get($businessId)['tiers'];
        if (! $tiers) {
            return null;
        }
        if ($customer?->price_group === 'retail') {
            return 0.0;
        }
        $reached = array_filter($tiers, fn ($t) => $t['from'] <= $cases);

        return $reached ? end($reached)['percent'] : 0.0;
    }
}
