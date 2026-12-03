<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Reference data only. A brand-new business starts empty (spec Section 1):
 * no demo products, customers or sales are ever seeded here.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Nothing to seed: roles, store and tax records are created per business at registration.
    }
}
