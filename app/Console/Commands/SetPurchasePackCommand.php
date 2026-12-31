<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\Product;
use App\Services\ActivityLogger;
use Illuminate\Console\Command;

/**
 * Sets how many sold units one bought pack holds, for the products whose SKU ends as given.
 * Stock already on the shelf and prices are not touched.
 */
class SetPurchasePackCommand extends Command
{
    protected $signature = 'valence:set-purchase-pack {--sku-ends=CAN : Products whose SKU ends with this} {--size=4 : Units in one bought pack} {--unit=Carton : What the bought pack is called} {--business= : Business code, needed only when there is more than one}';

    protected $description = 'Make a purchase of cartons add (cartons x size) units to stock, for products whose SKU ends as given';

    public function handle(): int
    {
        $found = Business::when($this->option('business'), fn ($q, $code) => $q->where('code', $code))->get();
        if ($found->count() !== 1) {
            $this->error($found->isEmpty() ? 'No such business.' : 'There is more than one business. Add --business=CODE, one of: '.$found->map(fn ($b) => "{$b->code} ({$b->name})")->implode(', '));

            return self::FAILURE;
        }
        $business = $found->first();
        $ends = (string) $this->option('sku-ends');
        $size = max(1, (int) $this->option('size'));
        $unit = (string) $this->option('unit');

        $products = Product::withoutGlobalScope('business')->where('business_id', $business->id)->where('sku', 'like', '%'.$ends)->orderBy('name')->get();
        if ($products->isEmpty()) {
            $this->warn("No product has a SKU ending in {$ends}.");

            return self::FAILURE;
        }

        $this->table(['Product', 'SKU', 'Sold as', 'Now bought as'], $products->map(fn (Product $p) => [$p->name, $p->sku, $p->unit, $p->purchase_pack_size > 1 ? "{$p->purchase_pack_unit} of {$p->purchase_pack_size}" : 'same as sold'])->all());
        $this->line("{$products->count()} product(s). A purchase of 1 {$unit} will add {$size} sold units to stock for each product. Stock already on the shelf is not changed.");
        if (! $this->confirm("Set these {$products->count()} products to be bought in {$unit}s of {$size}?")) {
            $this->info('Nothing was changed.');

            return self::FAILURE;
        }

        foreach ($products as $product) {
            $product->update(['purchase_pack_size' => $size, 'purchase_pack_unit' => $unit]);
        }
        ActivityLogger::log('update', 'Products', "{$products->count()} product(s) ending {$ends} are now bought in {$unit}s of {$size}", businessId: $business->id);
        $this->info('Done.');

        return self::SUCCESS;
    }
}
