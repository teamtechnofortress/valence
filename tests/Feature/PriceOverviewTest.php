<?php

namespace Tests\Feature;

use App\Models\PriceChange;
use App\Models\Product;
use App\Models\Supplier;
use Illuminate\Support\Str;
use Tests\TestCase;

class PriceOverviewTest extends TestCase
{
    public function test_the_old_price_stays_when_a_purchase_brings_a_new_one(): void
    {
        $owner = $this->registerBusiness();
        $supplier = Supplier::create(['business_id' => $owner->business_id, 'name' => 'NBC']);
        $coke = Product::create(['business_id' => $owner->business_id, 'name' => '50cl RGB Coke', 'sku' => 'RGB-COK-50', 'unit' => 'Crate', 'cost' => 500000, 'selling_price' => 500000, 'stock' => 0]);

        $this->signedIn($owner)->post('/purchases', ['token' => (string) Str::uuid(), 'supplier_id' => $supplier->id, 'purchase_date' => now('Africa/Lagos')->toDateString(),
            'payment' => 'full', 'method' => 'Cash', 'items' => [['what' => "{$coke->id}::", 'qty' => '2', 'cost' => '7000']]])->assertSessionHasNoErrors();

        $change = PriceChange::sole();
        $this->assertSame([500000, 700000, $owner->id], [$change->old_cost, $change->new_cost, $change->user_id]);
        $this->get('/price-overview')->assertOk()->assertSeeInOrder(['50cl RGB Coke', '₦5,000.00', '₦7,000.00', '₦2,000.00', 'NBC']);
        $this->get("/price-overview/{$coke->id}")->assertOk()->assertSee('₦5,000.00')->assertSee('₦7,000.00')->assertSee('NBC')->assertSee('First order');

        // Ordering again at the same price is still its own row.
        $this->post('/purchases', ['token' => (string) Str::uuid(), 'supplier_id' => $supplier->id, 'purchase_date' => now('Africa/Lagos')->toDateString(),
            'payment' => 'full', 'method' => 'Cash', 'items' => [['what' => "{$coke->id}::", 'qty' => '1', 'cost' => '7000']]])->assertSessionHasNoErrors();
        $this->get('/price-overview/orders')->assertOk()->assertSeeInOrder(['No change', 'First order'])->assertSee('RGB-COK-50');
        $this->get('/price-overview')->assertSee('RGB-COK-50')->assertSee('+40%')->assertSee('Download Excel');
        $this->get('/price-overview/download.xlsx')->assertOk()->assertHeader('content-disposition', 'attachment; filename="product-price-overview.xlsx"');
    }

    public function test_only_the_owner_can_clear_the_price_history_and_current_prices_stay(): void
    {
        $owner = $this->registerBusiness();
        $coke = Product::create(['business_id' => $owner->business_id, 'name' => 'Coke', 'sku' => 'COKE', 'cost' => 100, 'selling_price' => 200, 'stock' => 0]);
        $coke->update(['cost' => 150]);
        $this->assertSame(1, PriceChange::count());

        $keeper = $this->addMember($owner, 'Store Keeper');
        $this->signedIn($keeper)->delete('/price-overview')->assertForbidden();
        $this->assertSame(1, PriceChange::count());

        $this->signedIn($owner)->get('/price-overview')->assertSee('Clear Price History');
        $this->delete('/price-overview')->assertRedirect('/price-overview');
        $this->assertSame(0, PriceChange::count());
        $this->assertSame(150, $coke->fresh()->cost);
    }

    public function test_changing_stock_alone_records_nothing_and_other_roles_are_kept_out(): void
    {
        $owner = $this->registerBusiness();
        $coke = Product::create(['business_id' => $owner->business_id, 'name' => 'Coke', 'sku' => 'COKE', 'cost' => 100, 'selling_price' => 200, 'stock' => 0]);

        $coke->update(['stock' => 5]);

        $this->assertSame(0, PriceChange::count());
        $this->signedIn($this->addMember($owner, 'Staff'))->get('/price-overview')->assertForbidden();
    }
}
