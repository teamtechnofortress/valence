<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Support\Format;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Products master data — spec Section 9, with the Section 23 acceptance lines
 * that apply to this module (CSV merges same-name rows into variants; low-stock
 * and expiring-soon filters; NGN amounts; DD/MM/YYYY dates).
 */
class ProductsTest extends TestCase
{
    private function base(array $over = []): array
    {
        return array_merge([
            'name' => 'Star Lager 60cl',
            'cost' => '1,200', 'selling_price' => '1,500',
            'stock' => '48', 'min_stock_level' => '12', 'unit' => 'Bottle',
            'status' => 'active',
        ], $over);
    }

    public function test_a_product_can_be_added_edited_and_shown_with_stock_cost_and_price(): void
    {
        $owner = $this->registerBusiness();
        $cat = Category::create(['name' => 'Beer', 'type' => 'product', 'business_id' => $owner->business_id]);

        $this->signedIn($owner)->post('/products', $this->base(['category_id' => $cat->id, 'barcode' => '6001234500011']))
            ->assertRedirect('/products');

        $product = Product::firstOrFail();
        $this->assertSame('Star Lager 60cl', $product->name);
        $this->assertSame(120000, $product->cost);          // kobo
        $this->assertSame(150000, $product->selling_price);
        $this->assertSame('48', $product->displayStock());
        $this->assertNotEmpty($product->sku, 'SKU is auto-generated');
        $this->assertSame($cat->id, $product->category_id);

        // Edit
        $this->signedIn($owner)->put("/products/{$product->id}", $this->base(['selling_price' => '1,750', 'stock' => '40']))
            ->assertRedirect('/products');
        $this->assertSame(175000, $product->fresh()->selling_price);

        // Shown with stock, cost and selling price (NGN)
        $this->signedIn($owner)->get('/products')->assertOk()
            ->assertSee('Star Lager 60cl')->assertSee('₦1,750.00')->assertSee('40 Bottle');
    }

    public function test_products_are_searchable_by_name_sku_and_barcode(): void
    {
        $owner = $this->registerBusiness();
        $this->signedIn($owner)->post('/products', $this->base(['name' => 'Gulder 60cl', 'sku' => 'GULD-001', 'barcode' => '6009999']));
        $this->signedIn($owner)->post('/products', $this->base(['name' => 'Heineken 33cl', 'sku' => 'HEIN-001', 'barcode' => '6008888']));
        $this->signedIn($owner)->get('/products'); // flush the "…added." flash so it can't pollute assertDontSee

        // Assert on SKUs (row-only tokens; the search box echoes the query, flash echoes the name).
        $this->signedIn($owner)->get('/products?q=Gulder')->assertSee('GULD-001')->assertDontSee('HEIN-001');
        $this->signedIn($owner)->get('/products?q=HEIN-001')->assertSee('Heineken 33cl')->assertDontSee('GULD-001');
        $this->signedIn($owner)->get('/products?q=6009999')->assertSee('GULD-001')->assertDontSee('HEIN-001');
    }

    /** Section 23: CSV import merges same-name rows into variants. */
    public function test_csv_import_merges_same_name_rows_into_color_size_variants(): void
    {
        $owner = $this->registerBusiness();
        $csv = <<<'CSV'
        Name,Description,Category,Brand,SKU,Barcode,Cost,Selling Price,Stock,Min Stock,Unit,Color,Size,Expiry Date,Image URL
        Coca-Cola 50cl,Chilled,Soft Drinks,Coca-Cola,,111,1200,1500,240,24,Bottle,Red,50cl,,http://img/red
        Coca-Cola 50cl,Chilled,Soft Drinks,Coca-Cola,,112,1200,1600,120,24,Bottle,Blue,50cl,,http://img/blue
        Peak Milk Tin,Milk,Groceries,Peak,,,900,1100,60,10,Piece,,,31/12/2027,
        CSV;
        // strip the heredoc indentation
        $csv = implode("\n", array_map('ltrim', explode("\n", $csv)));

        $file = UploadedFile::fake()->createWithContent('import.csv', $csv);
        $this->signedIn($owner)->post('/products/import', ['file' => $file])->assertRedirect('/products');

        $this->assertSame(2, Product::count(), 'two distinct product names → two products');

        $coke = Product::where('name', 'Coca-Cola 50cl')->firstOrFail();
        $this->assertTrue($coke->has_variants);
        $this->assertSame(2, $coke->variants()->count());
        $this->assertEqualsCanonicalizing(['Red', 'Blue'], $coke->variants()->pluck('color')->all());
        $this->assertSame('360', $coke->displayStock(), 'product stock is the sum of its variants');
        $this->assertSame(150000, $coke->selling_price, 'product price rolls up to the lowest variant price');

        $peak = Product::where('name', 'Peak Milk Tin')->firstOrFail();
        $this->assertFalse($peak->has_variants);
        $this->assertSame('60', $peak->displayStock());

        // Category and Brand columns are auto-created
        $this->assertNotNull(Category::where('name', 'Soft Drinks')->first());
        $this->assertNotNull(Brand::where('name', 'Coca-Cola')->first());
    }

    public function test_csv_template_is_downloadable(): void
    {
        $owner = $this->registerBusiness();
        $res = $this->signedIn($owner)->get('/products/import/template');
        $res->assertOk();
        $text = $this->sheetText($res->getContent());
        $this->assertStringContainsString('Name,Description,Category', $text);
        $this->assertStringContainsString('Color', $text);
    }

    /** Section 23: low-stock and expiring-soon filters match the thresholds. */
    public function test_low_stock_and_expiring_soon_filters_match_thresholds(): void
    {
        $owner = $this->registerBusiness();

        $this->signedIn($owner)->post('/products', $this->base(['name' => 'Below Min', 'stock' => '5', 'min_stock_level' => '10']));
        $this->signedIn($owner)->post('/products', $this->base(['name' => 'Well Stocked', 'stock' => '500', 'min_stock_level' => '10']));
        $this->signedIn($owner)->post('/products', $this->base(['name' => 'Expiring Soon', 'stock' => '500', 'min_stock_level' => '1', 'expiry_date' => now()->addDays(10)->toDateString()]));
        $this->signedIn($owner)->post('/products', $this->base(['name' => 'Fresh For Ages', 'stock' => '500', 'min_stock_level' => '1', 'expiry_date' => now()->addDays(120)->toDateString()]));

        $this->signedIn($owner)->get('/products?status=low')
            ->assertSee('Below Min')->assertDontSee('Well Stocked');

        $this->signedIn($owner)->get('/products?status=expiring')
            ->assertSee('Expiring Soon')->assertDontSee('Fresh For Ages');
    }

    /** Section 23: amounts in NGN (₦); dates in DD/MM/YYYY by default. */
    public function test_amounts_are_naira_and_dates_are_ddmmyyyy(): void
    {
        $owner = $this->registerBusiness();
        $this->signedIn($owner)->post('/products', $this->base(['name' => 'Fanta 50cl', 'selling_price' => '1,234.50']));

        $this->signedIn($owner)->get('/products')->assertSee('₦1,234.50');
        // default date format is DD/MM/YYYY
        $this->assertSame('31/12/2027', Format::date('2027-12-31'));
    }

    /** Sell by crate / pack / unit — a bulk tier is stored so a crate sells as one unit. */
    public function test_bulk_pricing_tiers_are_saved_for_crate_pack_unit_selling(): void
    {
        $owner = $this->registerBusiness();
        $this->signedIn($owner)->post('/products', $this->base(['name' => 'Malta Guinness', 'selling_price' => '400']) + [
            'allow_bulk_sale' => '1',
            'bulk_unit' => ['Crate'],
            'units_per_bulk' => ['24'],
            'bulk_price' => ['8,500'],   // a crate sells at ₦8,500, not 24 × ₦400
        ]);

        $product = Product::where('name', 'Malta Guinness')->firstOrFail();
        $this->assertTrue($product->allow_bulk_sale);
        $tier = $product->bulkPrices()->firstOrFail();
        $this->assertSame('Crate', $tier->bulk_unit);
        $this->assertSame(24, $tier->units_per_bulk);
        $this->assertSame(850000, $tier->price);   // crate priced as a unit
    }

    public function test_bulk_add_tab_creates_multiple_products_and_skips_blank_rows(): void
    {
        $owner = $this->registerBusiness();
        $this->signedIn($owner)->post('/products', ['rows' => [
            ['name' => 'Eva Water 75cl', 'cost' => '150', 'selling_price' => '250', 'stock' => '300', 'unit' => 'Bottle'],
            ['name' => '', 'cost' => '0'],                          // skipped
            ['name' => 'Aquafina 75cl', 'cost' => '160', 'selling_price' => '260', 'stock' => '200', 'unit' => 'Bottle'],
        ]])->assertRedirect('/products');

        $this->assertSame(2, Product::count());
        $this->assertSame(25000, Product::where('name', 'Eva Water 75cl')->value('selling_price'));
    }

    public function test_inline_add_creates_a_new_category_and_brand_from_the_product_form(): void
    {
        $owner = $this->registerBusiness();
        // Mirror the real form payload: the "+ Add new…" option posts "__new__".
        $this->signedIn($owner)->post('/products', $this->base([
            'category_id' => '__new__', 'category_new' => 'Spirits',
            'brand_id' => '__new__', 'brand_new' => 'Chelsea',
        ]))->assertRedirect('/products');

        $product = Product::firstOrFail();
        $this->assertSame('Spirits', $product->category->name);
        $this->assertSame('Chelsea', $product->brand->name);
    }

    public function test_categories_and_brands_can_be_managed(): void
    {
        $owner = $this->registerBusiness();
        $this->signedIn($owner)->post('/categories', ['name' => 'Soft Drinks', 'type' => 'product'])->assertSessionHas('success');
        $this->signedIn($owner)->post('/brands', ['name' => 'Pepsi'])->assertSessionHas('success');

        $cat = Category::where('name', 'Soft Drinks')->firstOrFail();
        $this->signedIn($owner)->put("/categories/{$cat->id}", ['name' => 'Beverages', 'type' => 'product'])->assertSessionHas('success');
        $this->assertSame('Beverages', $cat->fresh()->name);

        // a category in use cannot be deleted
        Product::create(['name' => 'X', 'sku' => 'X1', 'category_id' => $cat->id, 'business_id' => $owner->business_id]);
        $this->signedIn($owner)->delete("/categories/{$cat->id}")->assertSessionHasErrors('category');
    }

    public function test_services_are_separate_sellables_with_no_stock_column(): void
    {
        $owner = $this->registerBusiness();
        $svcCat = Category::create(['name' => 'Delivery', 'type' => 'service', 'business_id' => $owner->business_id]);
        $this->signedIn($owner)->post('/services', ['name' => 'Home Delivery', 'price' => '500', 'category_id' => $svcCat->id, 'status' => 'active'])
            ->assertRedirect('/services');

        $service = Service::firstOrFail();
        $this->assertSame(50000, $service->price);
        $this->assertFalse(Schema::hasColumn('services', 'stock'), 'services never carry stock');
        $this->signedIn($owner)->get('/services')->assertSee('Home Delivery')->assertSee('₦500.00');
    }

    public function test_product_permissions_are_enforced_server_side(): void
    {
        $owner = $this->registerBusiness();
        $cashier = $this->addMember($owner, 'Accountant');      // products.view only
        $keeper = $this->addMember($owner, 'Store Keeper');  // products.view/create/edit, no delete

        // Cashier cannot create
        $this->signedIn($cashier)->get('/products/create')->assertForbidden();
        $this->signedIn($cashier)->post('/products', $this->base())->assertForbidden();

        // Store Keeper can create
        $this->signedIn($keeper)->post('/products', $this->base(['name' => 'Keeper Product']))->assertRedirect('/products');
        $product = Product::where('name', 'Keeper Product')->firstOrFail();

        // Store Keeper cannot delete
        $this->signedIn($keeper)->delete("/products/{$product->id}")->assertForbidden();

        // Owner can delete
        $this->signedIn($owner)->delete("/products/{$product->id}")->assertRedirect('/products');
        $this->assertSoftDeleted('products', ['id' => $product->id]);
    }

    private function import(User $owner, string $csv): TestResponse
    {
        return $this->signedIn($owner)->post('/products/import', ['file' => UploadedFile::fake()->createWithContent('i.csv', $csv)]);
    }

    public function test_csv_accepts_iso_dates_excel_bom_thousands_separators_and_images_column(): void
    {
        $owner = $this->registerBusiness();
        $this->import($owner, "\xEF\xBB\xBFName,Selling Price,Stock,Expiry Date,Images\nMalt,\"1,500\",\"1,200\",2027-12-31,http://x.test/a.jpg\n")
            ->assertSessionHas('success');

        $p = Product::firstOrFail();
        $this->assertSame(150000, $p->selling_price);
        $this->assertSame('1200', $p->displayStock());
        $this->assertSame('2027-12-31', $p->expiry_date->toDateString());
        $this->assertSame('http://x.test/a.jpg', $p->image_url);
    }

    public function test_a_bad_csv_is_rejected_whole_with_row_numbers(): void
    {
        $owner = $this->registerBusiness();
        $bad = [
            "Name,Stock\nGood,5\nBad,lots\n" => 'Row 3: Stock',
            "Name,Expiry Date\nGood,\nBad,31/02/2027\n" => 'Row 3: Expiry Date',
            "Name,Color,Stock\nCoke,Red,5\nCoke,Red,5\n" => 'Row 3: repeats',
            "Name,Stock\nGood,5\n,7\n" => 'Row 3: Name is empty',
            "Product,Stock\nGood,5\n" => 'needs a “Name” column',
        ];
        foreach ($bad as $csv => $message) {
            $this->import($owner, $csv)->assertSessionHasErrors('file');
            $this->assertStringContainsString($message, implode(' ', session('errors')->get('file')));
            $this->assertDatabaseCount('products', 0);
        }
    }

    public function test_another_business_category_or_brand_is_refused(): void
    {
        $owner = $this->registerBusiness();
        $other = $this->registerBusiness();
        $cat = Category::create(['name' => 'Theirs', 'type' => 'product', 'business_id' => $other->business_id]);
        $brand = Brand::create(['name' => 'Theirs', 'business_id' => $other->business_id]);

        $this->signedIn($owner)->post('/products', $this->base(['category_id' => $cat->id, 'brand_id' => $brand->id]))
            ->assertSessionHasErrors(['category_id', 'brand_id']);
        $this->assertDatabaseCount('products', 0);
    }

    public function test_bad_numbers_and_half_filled_bulk_tiers_are_reported_not_dropped(): void
    {
        $owner = $this->registerBusiness();
        $this->signedIn($owner)->post('/products', $this->base(['cost' => 'abc']))->assertSessionHasErrors('cost');
        $this->signedIn($owner)->post('/products', $this->base() + ['bulk_unit' => ['Crate'], 'units_per_bulk' => [''], 'bulk_price' => ['5000']])
            ->assertSessionHasErrors('bulk_unit');
        $this->assertDatabaseCount('products', 0);
    }

    public function test_product_list_is_paginated(): void
    {
        $owner = $this->registerBusiness();
        foreach (range(1, 30) as $i) {
            Product::create(['name' => sprintf('Item %02d', $i), 'sku' => "S$i", 'business_id' => $owner->business_id]);
        }

        $this->signedIn($owner)->get('/products')->assertSee('Item 25')->assertDontSee('Item 26');
        $this->signedIn($owner)->get('/products?page=2')->assertSee('Item 26');
    }

    public function test_a_picture_is_attached_to_a_product_and_kept_until_changed(): void
    {
        $owner = $this->registerBusiness();

        $this->signedIn($owner)->post('/products', $this->base(['image' => UploadedFile::fake()->create('malt.jpg', 100, 'image/jpeg')]))
            ->assertSessionHasNoErrors();
        $product = Product::latest('id')->first();
        $path = public_path(ltrim($product->image_url, '/'));
        $this->assertStringStartsWith("/uploads/products/{$owner->business_id}/", $product->image_url);
        $this->assertFileExists($path);

        $this->put("/products/{$product->id}", $this->base())->assertSessionHasNoErrors();
        $this->assertNotNull($product->fresh()->image_url);

        $this->put("/products/{$product->id}", $this->base(['remove_image' => '1']))->assertSessionHasNoErrors();
        $this->assertNull($product->fresh()->image_url);

        $this->put("/products/{$product->id}", $this->base(['image' => UploadedFile::fake()->create('list.pdf', 10, 'application/pdf')]))
            ->assertSessionHasErrors('image');
        unlink($path);
    }

    public function test_the_selling_price_follows_a_new_cost_unless_it_is_set_by_hand(): void
    {
        $owner = $this->registerBusiness();
        $this->signedIn($owner)->post('/products', $this->base(['selling_price' => '']));
        $product = Product::firstOrFail();
        $this->assertSame(120000, $product->selling_price, 'an empty price is set to the cost');

        $this->signedIn($owner)->put("/products/{$product->id}", $this->base(['cost' => '1,300', 'selling_price' => '1,200']))->assertRedirect('/products');
        $this->assertSame([130000, 130000], [$product->fresh()->cost, $product->fresh()->selling_price], 'the new cost carries the price with it');

        $this->signedIn($owner)->put("/products/{$product->id}", $this->base(['cost' => '1,400', 'selling_price' => '1,600']))->assertRedirect('/products');
        $this->assertSame(160000, $product->fresh()->selling_price, 'a price changed by hand is kept');
    }
}
