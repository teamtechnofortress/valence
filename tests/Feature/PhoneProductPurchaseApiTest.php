<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\User;
use Tests\TestCase;

/** Opening, editing and buying products from the phone. */
class PhoneProductPurchaseApiTest extends TestCase
{
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->registerBusiness();
        auth()->logout();
    }

    private function phone(User $user): static
    {
        return $this->withToken(ApiToken::issue($user, 'Test phone'));
    }

    private function product(): Product
    {
        $this->phone($this->owner)->postJson('/api/v1/products', [
            'name' => 'Eva Water', 'cost' => '150', 'selling_price' => '200', 'stock' => '24', 'status' => 'active',
            'allow_bulk_sale' => true, 'bulk_unit' => ['Crate'], 'units_per_bulk' => [12], 'bulk_price' => ['2200'],
        ])->assertCreated();

        return Product::withoutGlobalScopes()->where('name', 'Eva Water')->firstOrFail();
    }

    public function test_changing_one_field_leaves_the_stock_and_bulk_prices_alone(): void
    {
        $product = $this->product();

        $this->getJson("/api/v1/products/{$product->id}")->assertOk()->assertJsonPath('data.price_input', '200.00');
        $this->putJson("/api/v1/products/{$product->id}", ['selling_price' => '250'])->assertOk()
            ->assertJsonPath('data.price', money(25000));

        $product->refresh();
        $this->assertSame(24.0, (float) $product->stock);
        $this->assertSame(15000, (int) $product->cost);
        $this->assertSame(220000, (int) $product->bulkPrices()->firstOrFail()->price);
    }

    public function test_a_purchase_from_the_phone_adds_stock_once(): void
    {
        $product = $this->product();
        $supplier = Supplier::create(['business_id' => $this->owner->business_id, 'name' => 'Nigerian Bottling']);
        $options = $this->getJson('/api/v1/purchases/options')->assertOk()->assertJsonPath('suppliers.0.name', 'Nigerian Bottling');
        $form = [
            'token' => $options->json('token'), 'supplier_id' => $supplier->id, 'purchase_date' => $options->json('today'),
            'payment' => 'none', 'items' => [['what' => "{$product->id}::", 'qty' => '10', 'cost' => '160']],
        ];

        $this->postJson('/api/v1/purchases', $form)->assertCreated();
        $this->postJson('/api/v1/purchases', $form)->assertCreated();

        $this->assertSame(34.0, (float) $product->refresh()->stock);
        $this->assertSame(1, Purchase::withoutGlobalScopes()->count());
    }

    public function test_staff_cannot_edit_products_or_record_purchases(): void
    {
        $product = $this->product();
        $this->phone($this->addMember($this->owner, 'Staff'));

        $this->putJson("/api/v1/products/{$product->id}", ['selling_price' => '1'])->assertForbidden();
        $this->getJson('/api/v1/purchases/options')->assertForbidden();
        $this->postJson('/api/v1/purchases', [])->assertForbidden();
    }
}
