<?php

namespace App\Support;

/**
 * Holds the tenant (business) for the current request so every query on a
 * tenant-owned model is scoped by business_id automatically (spec Section 2).
 */
class BusinessContext
{
    private ?int $businessId = null;

    private ?int $storeId = null;

    public function set(?int $businessId, ?int $storeId = null): void
    {
        $this->businessId = $businessId;
        $this->storeId = $storeId;
    }

    public function businessId(): ?int
    {
        return $this->businessId;
    }

    public function storeId(): ?int
    {
        return $this->storeId;
    }

    public function clear(): void
    {
        $this->businessId = $this->storeId = null;
    }
}
