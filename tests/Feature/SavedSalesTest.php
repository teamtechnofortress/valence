<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Sale;
use App\Models\SavedSale;
use App\Services\Checkout;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Client's flow: the store keeper makes up a sale and saves it; the accountant loads and completes it. */
class SavedSalesTest extends TestCase
{
    public function test_a_store_keeper_saves_a_sale_and_the_accountant_completes_it_once(): void
    {
        config(['wholesale.defaults.tax_active' => false]);
        $owner = $this->registerBusiness();
        $keeper = $this->addMember($owner, 'Store Keeper');
        $accountant = $this->addMember($owner, 'Accountant');
        $this->signedIn($owner);
        $product = Product::create(['business_id' => $owner->business_id, 'store_id' => $owner->store()?->id, 'name' => 'Malt', 'sku' => 'MALT', 'unit' => 'Cases',
            'selling_price' => 850000, 'cost' => 720000, 'stock' => 10, 'status' => 'active']);
        $items = [['type' => 'product', 'id' => $product->id, 'qty' => '2']];

        $this->signedIn($keeper)->get('/sales/create')->assertOk();
        $id = $this->postJson('/pos/saved', ['items' => $items])->assertCreated()->json('id');
        $this->assertSame(1700000, SavedSale::find($id)->total);
        $this->assertSame('10.000', (string) $product->fresh()->stock);
        $this->postJson('/sales', ['token' => (string) Str::uuid(), 'items' => $items, 'method' => 'Cash', 'expected_total' => 1700000])
            ->assertForbidden();

        $this->signedIn($accountant)->getJson('/pos/saved')->assertOk()->assertJsonPath('0.id', $id)->assertJsonPath('0.by', $keeper->name);
        $pay = fn () => $this->postJson('/sales', ['token' => (string) Str::uuid(), 'saved_id' => $id, 'items' => $items,
            'method' => 'Moniepoint - Valence 1', 'expected_total' => 1700000]);
        $pay()->assertCreated();
        $this->get('/sales/'.Sale::first()->id.'/receipt')->assertOk()->assertSeeInOrder(['Total items', '2', 'Subtotal']);
        $this->assertSame(0, SavedSale::count());
        $this->assertSame('8.000', (string) $product->fresh()->stock);

        // A second till still holding the same saved cart gets nothing sold.
        $pay()->assertStatus(422)->assertJsonValidationErrors('saved_id');
        $this->assertSame(1, Sale::count());
    }

    public function test_only_the_clients_payment_methods_are_offered(): void
    {
        $owner = $this->registerBusiness();

        $this->assertSame(['Cash', 'Bank Transfer', 'Moniepoint - Valence 1', 'Moniepoint - Valence 2', 'Moniepoint - Valence 3',
            'Moniepoint - Valence 4', 'Moniepoint - Valence 5', 'Wallet', 'Split Payment', 'Credit Sale', 'First Bank', 'UBA'],
            app(Checkout::class)->methods($owner->business_id));
    }
}
