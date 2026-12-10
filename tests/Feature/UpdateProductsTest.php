<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Support\Xlsx;
use Tests\TestCase;

class UpdateProductsTest extends TestCase
{
    public function test_names_skus_categories_units_and_stock_change_but_not_prices(): void
    {
        $owner = $this->registerBusiness();
        foreach (['COCOPINE', '50CL RGB COKE', '700ML JACK DANIEL'] as $n => $name) {
            Product::create(['business_id' => $owner->business_id, 'name' => $name, 'sku' => "DRK-$n", 'unit' => 'Bottle', 'cost' => 100, 'selling_price' => 200, 'stock' => 7]);
        }
        $file = tempnam(sys_get_temp_dir(), 'list');
        file_put_contents($file, Xlsx::build(['Sheet1' => array_map(fn ($row) => array_map(fn ($v) => [$v], $row), [
            ['PRODUCT NAME', 'SKU', 'CATEGORY', 'STOCK', 'COST PRICE', 'UNIT OF MEASUREMENT'],
            ['78cl 5alive Cocopine', '5AL-COC', 'JUICE', '99', '999', 'Cases'],
            ['50cl RGB Coke', 'RGB-COK-50', 'CSD-RGB', '99', '999', 'Crates'],
            ['700ml Jack Daniels', 'JD-700', 'SPIRIT-JD', '99', '999', ''],
            ['Empties Plus NBC', 'EMP-NBC', 'EMPTIES', '0', '2500', 'Crates'],
        ])]));

        foreach ([1, 2] as $run) {
            $this->artisan('valence:update-products', ['file' => $file])->expectsConfirmation('Update these 3 products?', 'yes')->assertSuccessful();
        }

        $this->assertSame([
            ['78cl 5alive Cocopine', '5AL-COC', 'JUICE', 'Cases'],
            ['50cl RGB Coke', 'RGB-COK-50', 'CSD-RGB', 'Crate'],
            ['700ml Jack Daniels', 'JD-700', 'SPIRIT-JD', 'Cases'],
        ], Product::with('category')->orderBy('id')->get()->map(fn ($p) => [$p->name, $p->sku, $p->category->name, $p->unit])->all());
        $this->assertSame([[100, 200, 99.0]], Product::all()->map(fn ($p) => [$p->cost, $p->selling_price, (float) $p->stock])->unique()->values()->all());
    }
}
