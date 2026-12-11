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
        $this->get("/price-overview/{$coke->id}")->assertOk()->assertSee('₦5,000.00')->assertSee('₦7,000.00')->assertSee('NBC');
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
