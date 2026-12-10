<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\Category;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sale;
use App\Services\ActivityLogger;
use App\Support\BusinessContext;
use App\Support\Xlsx;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Updates the drinks already in the system from the client's product list: name, SKU, category,
 * unit and stock. Prices, sales and debts are never touched, and no product is added or removed.
 * Stock is replaced, so it warns when sales or purchases have been recorded.
 */
class UpdateProductsCommand extends Command
{
    protected $signature = 'valence:update-products {file : The .xlsx file} {--business= : Business ID, needed only when there is more than one}';

    protected $description = 'Update product names, SKUs, categories, units and stock from a product list spreadsheet';

    /** How the Daily Record spelt a drink => how the product list does. */
    private const SPELLINGS = [
        '30CL 5ALIVE PULPY' => '30CL 5ALIVE PULPY ORANGE', '85CL 5ALIVE PULPY' => '85CL 5ALIVE PULPY ORANGE',
        '30CL PULPY LEMON' => '30CL 5ALIVE PULPY LEMON', '85CL PULPY LEMON' => '85CL 5ALIVE PULPY LEMON',
        '35CL TROPICAL' => '35CL 5ALIVE TROPICAL', 'COCOPINE' => '78CL 5ALIVE COCOPINE',
        '78CL 5ALIVE CITRUST BURST' => '78CL 5ALIVE CITRUS BURST', '1.50CL EVA WATER' => '1.5CL EVA WATER',
        'CAN SBL' => 'CAN SCHWEPPES BITTER LEMON', 'CAN SHWEEP TONIC' => 'CAN SCHWEPPES TONIC',
        'CAN CHARPMAN' => 'CAN CHAPMAN', 'PET CHARPMAN' => 'PET CHAPMAN', 'MONSTER UTRAL' => 'MONSTER ULTRA',
    ];

    private const UNITS = ['CASES' => 'Cases', 'CRATES' => 'Crate', 'CARTONS' => 'Carton'];

    public function handle(): int
    {
        $code = $this->option('business');
        $found = Business::when($code, fn ($q) => $q->where('code', $code))->get();
        if ($found->count() !== 1) {
            $this->error($found->isEmpty() ? 'No such business.' : 'There is more than one business. Add --business=ID.');

            return self::FAILURE;
        }
        $business = $found->first();
        app(BusinessContext::class)->set($business->id, $business->store?->id);

        try {
            $cells = Xlsx::read($this->argument('file'));
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $head = array_map(fn ($v) => strtoupper(trim($v)), $cells[1] ?? []);
        $at = array_map(fn ($title) => array_search($title, $head, true), ['name' => 'PRODUCT NAME', 'sku' => 'SKU', 'category' => 'CATEGORY', 'unit' => 'UNIT OF MEASUREMENT', 'stock' => 'STOCK']);
        if (in_array(false, $at, true)) {
            $this->error('The first row must have PRODUCT NAME, SKU, CATEGORY, UNIT OF MEASUREMENT and STOCK. Nothing was changed.');

            return self::FAILURE;
        }

        $products = Product::all();
        $changes = [];
        $missing = [];
        $taken = [];
        foreach (array_slice($cells, 1, null, true) as $row) {
            [$name, $sku, $category, $unit, $stock] = array_map(fn ($column) => trim(preg_replace('/\s+/', ' ', $row[$column] ?? '')), array_values($at));
            if ($name === '') {
                continue;
            }
            // By SKU once it has been run, by name the first time.
            $product = $products->first(fn (Product $p) => $sku !== '' && strcasecmp($p->sku, $sku) === 0)
                ?? $products->first(fn (Product $p) => ! isset($taken[$p->id]) && $this->key($p->name) === $this->key($name));
            if (! $product) {
                $missing[] = $name;

                continue;
            }
            $taken[$product->id] = true;
            // A blank unit is a spirit: the client records those as cases.
            $changes[] = [$product, $name, $sku ?: $product->sku, $category, $unit === '' ? 'Cases' : (self::UNITS[strtoupper($unit)] ?? $product->unit),
                is_numeric($stock) && $stock >= 0 ? (float) $stock : (float) $product->stock];
        }

        $this->info("For {$business->name}. Name, SKU, category, unit and stock change; prices stay.");
        $this->table(['Now', 'Becomes', 'SKU', 'Category', 'Unit', 'Stock now', 'New stock'],
            array_map(fn ($c) => [$c[0]->name, $c[1], $c[2], $c[3], $c[4], (float) $c[0]->stock, $c[5]], $changes));
        $this->line('Total stock: '.array_sum(array_map(fn ($c) => (float) $c[0]->stock, $changes)).' now, '.array_sum(array_column($changes, 5)).' after.');
        if (($sales = Sale::count()) + ($purchases = Purchase::count()) > 0) {
            $this->warn("{$sales} sales and {$purchases} purchases are recorded. The new stock REPLACES what they changed.");
        }
        if ($missing) {
            $this->warn('Not in the system, so left out: '.implode(', ', $missing));
        }
        if (! $changes || ! $this->confirm('Update these '.count($changes).' products?')) {
            $this->info('Nothing was changed.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($business, $changes) {
            foreach ($changes as [$product, $name, $sku, $category, $unit, $stock]) {
                $product->update(['name' => $name, 'sku' => $sku, 'unit' => $unit, 'stock' => $stock] + ($category === '' ? [] : [
                    'category_id' => Category::firstOrCreate(['name' => $category, 'type' => 'product'], ['business_id' => $business->id])->id,
                ]));
            }
            ActivityLogger::log('update', 'Products', 'Updated names, SKUs, categories, units and stock of '.count($changes).' products from a spreadsheet',
                $business->users()->get()->first(fn ($u) => $u->isOwner()));
        });
        $this->info('Updated.');

        return self::SUCCESS;
    }

    /** The same drink whatever the capitals, spacing or word order. */
    private function key(string $name): string
    {
        $name = strtoupper(trim(preg_replace('/\s+/', ' ', $name)));
        $name = self::SPELLINGS[$name] ?? $name;
        $words = explode(' ', str_replace(['1.0 LTR', '500 ML', '5 ALIVE', 'FAMOUSE', 'DANIELS'], ['1L', '500ML', '5ALIVE', 'FAMOUS', 'DANIEL'], $name));
        sort($words);

        return implode(' ', $words);
    }
}
