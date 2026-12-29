<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Services\ActivityLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The clean slate before official launch: sales history, saved sales, debts, empty crates, invoices,
 * returns, stock adjustments, purchases, expenses, damaged stock, price history and the activity log go.
 * Products, prices, salesmen, customers, suppliers, staff logins and business details stay.
 * This cannot be undone: back up the database first.
 */
class ClearForLaunchCommand extends Command
{
    protected $signature = 'valence:clear-for-launch {--business= : Business code, needed only when there is more than one}';

    protected $description = 'Delete sales, saved sales, debts, empty crates, invoices, returns, stock adjustments and activity logs; keep products, salesmen, customers, suppliers, logins and business details';

    /** Emptied, children before parents. Each group is one thing the client asked to clear. */
    public const CLEAR = [
        'Sales history' => ['register_entries', 'payments', 'refunds', 'deliveries', 'delivery_notes', 'sale_items', 'sales'],
        'Saved sales' => ['saved_sales'],
        'Credit sales / debts' => ['credit_payments', 'credits'],
        'Empty crates' => ['crate_ledger'],
        'Invoices' => ['invoices'],
        'Returns / cancellations' => ['held_loads', 'sale_return_items', 'sale_returns'],
        'Stock adjustments' => ['stock_count_items', 'stock_counts'],
        'Purchases' => ['batches', 'purchase_return_items', 'purchase_returns', 'purchase_payments', 'purchase_items', 'purchases'],
        'Expenses' => ['expenses'],
        'Damaged stock' => ['damaged_stock'],
        'Price Overview history' => ['price_changes'],
        'Activity logs' => ['activity_logs'],
    ];

    public function handle(): int
    {
        $code = $this->option('business');
        $found = Business::when($code, fn ($q) => $q->where('code', $code))->get();
        if ($found->count() !== 1) {
            $this->error($found->isEmpty() ? 'No such business.' : 'There is more than one business. Add --business=CODE, one of: '.$found->map(fn ($b) => "{$b->code} ({$b->name})")->implode(', '));

            return self::FAILURE;
        }
        $business = $found->first();
        // Cash register lines go only when they belong to a sale or an expense.
        $rows = fn (string $table) => DB::table($table)->where('business_id', $business->id)
            ->when($table === 'register_entries', fn ($q) => $q->where(fn ($w) => $w->whereNotNull('sale_id')->orWhereNotNull('expense_id')));
        $tables = collect(self::CLEAR)->flatten();

        $this->warn("This deletes for good, from {$business->name}:");
        $this->table(['What', 'Records'], collect(self::CLEAR)->map(fn ($list, $what) => [$what, collect($list)->sum(fn ($t) => $rows($t)->count())])->values()->all());
        $wallets = $rows('customers')->where('store_credit', '!=', 0)->count();
        $this->line("Wallet balances reset to zero for {$wallets} salesman/customer(s), because the payments behind them are going.");
        $this->line('Kept: products, prices and pictures, salesmen, staff logins, roles, business details, settings and bank accounts.');
        if ($this->ask('Back up the database first. To go on, type the business name exactly') !== $business->name) {
            $this->info('Nothing was deleted.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($rows, $tables) {
            foreach ($tables as $table) {
                $rows($table)->delete();
            }
            $rows('customers')->update(['store_credit' => 0]);
        });

        // Numbering starts again from 1 where a table is now empty. MySQL commits on ALTER, so never inside a transaction.
        if (DB::getDriverName() === 'mysql' && DB::transactionLevel() === 0) {
            foreach ($tables as $table) {
                if (DB::table($table)->doesntExist()) {
                    DB::statement("ALTER TABLE `{$table}` AUTO_INCREMENT = 1");
                }
            }
        }

        ActivityLogger::log('delete', 'Settings', 'Cleared sales, debts, invoices, returns, crates, stock adjustments and old logs before launch', businessId: $business->id);
        $this->info('Done. Everything else was left as it was.');

        return self::SUCCESS;
    }
}
