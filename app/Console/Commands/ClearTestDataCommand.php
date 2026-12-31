<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\Customer;
use App\Services\ActivityLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * Empties a business of everything entered while trying the system out, before real use begins.
 * This cannot be undone: back up the database first.
 */
class ClearTestDataCommand extends Command
{
    protected $signature = 'valence:clear-test-data {--business= : Business ID, needed only when there is more than one}';

    protected $description = 'Delete all products, salesmen, stock, sales and money records; keep logins, roles and settings';

    /** Emptied, children before parents. */
    public const CLEAR = [
        'register_entries', 'crate_ledger', 'credit_payments', 'credits', 'deliveries', 'delivery_notes', 'invoices', 'damaged_stock',
        'escalation_events', 'escalations', 'held_loads', 'sale_return_items', 'sale_returns', 'refunds', 'payments', 'sale_items', 'saved_sales', 'sales', 'registers', 'expenses',
        'batches', 'supply_items', 'supplies', 'purchase_return_items', 'purchase_returns', 'purchase_payments', 'purchase_items', 'purchases',
        'purchase_order_items', 'purchase_orders', 'stock_count_items', 'stock_counts', 'price_changes', 'product_bulk_prices', 'product_variants', 'products',
        'services', 'categories', 'brands', 'crate_types', 'suppliers', 'drivers', 'customers', 'customer_groups', 'activity_logs',
    ];

    /** Left alone: signing in and how the business is set up (bank accounts and logo are settings). */
    public const KEEP = ['users', 'roles', 'stores', 'settings', 'tax_rates', 'customer_fields'];

    public function handle(): int
    {
        $code = $this->option('business');
        $found = Business::when($code, fn ($q) => $q->where('code', $code))->get();
        if ($found->count() !== 1) {
            $this->error($found->isEmpty() ? 'No such business.' : 'There is more than one business. Add --business=ID, one of: '.$found->map(fn ($b) => "{$b->code} ({$b->name})")->implode(', '));

            return self::FAILURE;
        }
        $business = $found->first();
        $rows = fn (string $table) => DB::table($table)->where('business_id', $business->id);

        $this->warn("This deletes for good, from {$business->name}:");
        $this->table(['What', 'Records'], collect(self::CLEAR)->map(fn ($t) => [str_replace('_', ' ', $t), $rows($t)->count()])->filter(fn ($r) => $r[1] > 0)->values()->all());
        $this->line('Kept: staff logins, roles, business details, settings, bank accounts and logo.');
        if ($this->ask('Back up the database first. To go on, type the business name exactly') !== $business->name) {
            $this->info('Nothing was deleted.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($rows) {
            $rows('customers')->update(['salesman_id' => null]); // customers point at each other
            foreach (self::CLEAR as $table) {
                $rows($table)->delete();
            }
        });

        File::deleteDirectory(public_path("uploads/products/{$business->id}"));
        Storage::disk('local')->deleteDirectory("purchase-invoices/{$business->id}");

        // Numbering starts again from 1 where a table is now empty. MySQL commits on ALTER, so never inside a transaction.
        if (DB::getDriverName() === 'mysql' && DB::transactionLevel() === 0) {
            foreach (self::CLEAR as $table) {
                DB::statement("ALTER TABLE `{$table}` AUTO_INCREMENT = 1");
            }
        }

        // Warehouse buyers who do not come through a salesman.
        Customer::create(['business_id' => $business->id, 'name' => 'Special Event', 'type' => Customer::SALESMAN, 'status' => 'active']);

        ActivityLogger::log('delete', 'Settings', 'Cleared all test data before starting for real', businessId: $business->id);
        $this->info('Done. The business is empty, with a salesman called "Special Event" ready.');

        return self::SUCCESS;
    }
}
