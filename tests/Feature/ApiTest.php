<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Services\Settings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The Android app's API: spec Section 20, "same account trades on web and Android with one ledger". */
class ApiTest extends TestCase
{
    private User $owner;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->registerBusiness();
        $this->signedIn($this->owner);
        $this->product = Product::create(['business_id' => $this->owner->business_id, 'store_id' => $this->owner->store()?->id,
            'name' => 'Malt', 'sku' => 'MALT', 'barcode' => '5449000000996', 'unit' => 'Piece',
            'selling_price' => 100000, 'cost' => 70000, 'stock' => 48, 'status' => 'active', 'allow_bulk_sale' => true]);
        $this->product->bulkPrices()->create(['business_id' => $this->owner->business_id, 'bulk_unit' => 'Crate', 'units_per_bulk' => 24, 'price' => 2200000]);
        Auth::logout();
    }

    /** Sends the following requests as that person's phone. */
    private function phone(User $user): static
    {
        return $this->withToken(ApiToken::issue($user, 'Test phone'));
    }

    public function test_a_receipt_and_docket_on_the_phone_carry_the_website_whatsapp_message(): void
    {
        $customer = Customer::create(['business_id' => $this->owner->business_id, 'name' => 'Musa', 'phone' => '08035550101', 'status' => 'active']);
        $body = ['items' => $this->cart('2'), 'customer_id' => $customer->id];
        $this->phone($this->owner);

        $sale = $this->postJson('/api/v1/sales', $body + ['token' => (string) Str::uuid(), 'method' => 'Cash', 'expected_total' => 215000])
            ->assertCreated();
        $receipt = $this->getJson("/api/v1/sales/{$sale->json('id')}/receipt")->assertOk()->json('share_url');
        $this->assertStringStartsWith('https://wa.me/2348035550101?text=', $receipt);
        $this->assertStringContainsString('Receipt '.$sale->json('number'), rawurldecode($receipt));
        $this->assertStringContainsString('2 × Malt', rawurldecode($receipt));

        $saved = $this->postJson('/api/v1/saved-sales', $body)->assertCreated();
        $docket = $this->getJson("/api/v1/saved-sales/{$saved->json('id')}/docket")->assertOk()->json('share_url');
        $this->assertStringContainsString("Docket {$saved->json('code')} — not a receipt", rawurldecode($docket));
    }

    public function test_the_phone_downloads_the_receipt_and_docket_as_the_website_pdf(): void
    {
        $body = ['items' => $this->cart()];
        $this->phone($this->owner);

        $sale = $this->postJson('/api/v1/sales', $body + ['token' => (string) Str::uuid(), 'method' => 'Cash', 'expected_total' => 107500])
            ->assertCreated();
        $saved = $this->postJson('/api/v1/saved-sales', $body)->assertCreated();

        foreach (["/api/v1/sales/{$sale->json('id')}/receipt/pdf", "/api/v1/saved-sales/{$saved->json('id')}/docket/pdf"] as $address) {
            $response = $this->get($address)->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF', $response->getContent());
        }

        $this->phone($this->addMember($this->owner, 'Store Keeper'));
        $this->get("/api/v1/sales/{$sale->json('id')}/receipt/pdf")->assertForbidden();
    }

    private function cart(string $quantity = '1', array $extra = []): array
    {
        return [['type' => 'product', 'id' => $this->product->id, 'qty' => $quantity] + $extra];
    }

    public function test_a_picture_added_on_the_phone_is_the_picture_the_website_shows(): void
    {
        $this->phone($this->owner);
        $png = UploadedFile::fake()->image('malt.jpg', 300, 300);

        $answer = $this->post("/api/v1/products/{$this->product->id}/image", ['image' => $png], ['Accept' => 'application/json'])->assertOk();

        $stored = $this->product->fresh()->image_url;
        $this->assertStringStartsWith("/uploads/products/{$this->owner->business_id}/", $stored);
        $this->assertSame(url($stored), $answer->json('data.image'));
        $this->assertFileExists(public_path(ltrim($stored, '/')));
        @unlink(public_path(ltrim($stored, '/')));

        $this->post("/api/v1/products/{$this->product->id}/image", ['image' => 'x'], ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_an_invoice_made_on_the_phone_moves_stock_only_when_it_is_paid(): void
    {
        $customer = Customer::create(['business_id' => $this->owner->business_id, 'name' => 'Musa', 'status' => 'active', 'type' => 'customer']);
        $this->phone($this->owner);
        $options = $this->getJson('/api/v1/invoices/options')->assertOk();

        $id = $this->postJson('/api/v1/invoices', [
            'token' => $options->json('token'), 'customer_id' => (string) $customer->id, 'order_channel' => $options->json('channels.0'),
            'due_date' => $options->json('today'), 'items' => [['what' => "product:{$this->product->id}::", 'qty' => '2']],
        ])->assertCreated()->json('id');

        $this->assertEquals(48, $this->product->fresh()->stock);
        $this->getJson("/api/v1/invoices/{$id}")->assertOk()->assertJsonPath('state', 'Unpaid')->assertJsonPath('can_pay', true)->assertJsonPath('total_kobo', 215000);
        $this->getJson('/api/v1/invoices?q=Musa')->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('stats.open', '1');
        $this->get("/api/v1/invoices/{$id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $this->postJson("/api/v1/invoices/{$id}/paid", ['method' => 'Cash', 'type' => 'part', 'amount' => '1000'])->assertOk();

        $this->assertEquals(46, $this->product->fresh()->stock);
        $this->getJson("/api/v1/invoices/{$id}")->assertOk()->assertJsonPath('state', 'Part paid')->assertJsonPath('can_pay', false);
    }

    public function test_salesmen_and_customers_are_listed_separately_on_the_phone(): void
    {
        foreach (['Ade' => 'salesman', 'Bola' => 'customer'] as $name => $type) {
            Customer::create(['business_id' => $this->owner->business_id, 'name' => $name, 'status' => 'active', 'type' => $type]);
        }
        $this->phone($this->owner);

        $this->getJson('/api/v1/customers?type=salesman')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Ade');
        $this->postJson('/api/v1/customers', ['name' => 'Chidi', 'type' => 'customer'])->assertCreated();
        $this->getJson('/api/v1/customers?type=customer')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_the_app_signs_in_with_the_website_password_and_a_signed_out_key_stops_working(): void
    {
        $this->postJson('/api/v1/login', ['identifier' => $this->owner->email, 'password' => 'wrong'])->assertUnprocessable();
        $login = $this->postJson('/api/v1/login', ['identifier' => $this->owner->email, 'password' => self::PASSWORD])->assertOk();
        $this->assertSame($this->owner->name, $login->json('user.name'));

        $this->withToken($login->json('token'))->getJson('/api/v1/me')->assertOk();
        $this->postJson('/api/v1/logout')->assertOk();
        $this->getJson('/api/v1/me')->assertUnauthorized();
        $this->withToken('nonsense')->getJson('/api/v1/till')->assertUnauthorized();
    }

    public function test_a_deactivated_member_or_a_changed_password_signs_the_phone_out(): void
    {
        $member = $this->addMember($this->owner, 'Manager');
        $this->phone($member)->getJson('/api/v1/me')->assertOk();
        $member->update(['status' => 'inactive']);
        $this->getJson('/api/v1/me')->assertUnauthorized();

        $this->phone($this->owner)->getJson('/api/v1/me')->assertOk();
        $this->owner->update(['password' => 'Another123!']);
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_a_sale_made_on_the_phone_is_the_same_sale_on_the_website(): void
    {
        $till = $this->phone($this->owner)->getJson('/api/v1/till')->assertOk();
        $this->assertSame('5449000000996', $till->json('products.0.barcode'));
        $this->assertArrayNotHasKey('cost', $till->json('products.0'));

        $items = $this->cart('1', ['bulk_id' => $till->json('products.0.bulk.0.id')]);
        $total = $this->postJson('/api/v1/till/quote', ['items' => $items])->assertOk()->json('total');
        $body = ['token' => (string) Str::uuid(), 'items' => $items, 'method' => 'Cash', 'expected_total' => $total];
        $id = $this->postJson('/api/v1/sales', $body)->assertCreated()->json('id');
        $this->postJson('/api/v1/sales', $body)->assertCreated()->assertJsonPath('id', $id);

        $this->assertSame(1, Sale::count());
        $this->assertSame('24.000', (string) $this->product->fresh()->stock);
        $number = Sale::find($id)->number;
        $this->getJson('/api/v1/sales')->assertOk()->assertJsonPath('data.0.number', $number)->assertJsonPath('stats.count', 1);
        $this->getJson("/api/v1/sales/{$id}/receipt")->assertOk()->assertJsonPath('title', $number);

        $this->flushHeaders()->signedIn($this->owner)->get('/sales')->assertSee($number);
    }

    public function test_discount_and_price_limits_are_the_same_on_the_phone(): void
    {
        $settings = app(Settings::class);
        $manager = $this->addMember($this->owner, 'Manager');
        $cashier = $this->addMember($this->owner, 'Accountant');
        $settings->setRaw($this->owner->business_id, 'discount_limits', [$manager->role_id => 10, $cashier->role_id => 0]);
        $settings->setRaw($this->owner->business_id, 'wholesale_discount', ['tiers' => []]);
        $quote = fn (array $extra, array $items) => $this->postJson('/api/v1/till/quote', ['items' => $items] + $extra);

        $settings->set($this->owner->business_id, 'price_override', true);

        $this->phone($manager);
        $quote(['discount_type' => 'percent', 'discount_value' => '10'], $this->cart())->assertOk();
        $quote(['discount_type' => 'percent', 'discount_value' => '11'], $this->cart())->assertUnprocessable();
        $quote([], $this->cart('1', ['price' => '900']))->assertOk();

        $this->phone($this->addMember($this->owner, 'Store Keeper'));
        $quote([], $this->cart('1', ['price' => '900']))->assertForbidden();
        $this->postJson('/api/v1/sales', ['token' => (string) Str::uuid(), 'items' => $this->cart(), 'method' => 'Cash', 'expected_total' => 100000])->assertForbidden();
    }

    public function test_a_presale_saved_on_the_phone_loads_by_code_and_moves_no_stock(): void
    {
        $saved = $this->phone($this->owner)->postJson('/api/v1/saved-sales', ['items' => $this->cart('3')])->assertCreated();
        $this->getJson('/api/v1/saved-sales?code='.$saved->json('code'))->assertOk()->assertJsonCount(1);
        $this->getJson('/api/v1/saved-sales/'.$saved->json('id').'/docket')->assertOk()->assertJsonPath('title', $saved->json('code'));
        $this->assertSame('48.000', (string) $this->product->fresh()->stock);
    }

    public function test_products_and_customers_added_on_the_phone_appear_on_the_website(): void
    {
        $this->phone($this->owner)->postJson('/api/v1/products', ['name' => 'Chivita', 'selling_price' => '1,500', 'stock' => '12', 'status' => 'active'])
            ->assertCreated()->assertJsonPath('data.stock', '12');
        $customer = $this->postJson('/api/v1/customers', ['name' => 'Musa', 'phone' => '08031234567'])->assertCreated();
        $this->getJson('/api/v1/products?q=Chiv')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/customers/'.$customer->json('data.id'))->assertOk()->assertJsonPath('data.name', 'Musa');
        $this->getJson('/api/v1/dashboard')->assertOk()->assertJsonStructure(['sections']);

        $this->flushHeaders()->signedIn($this->owner)->get('/products')->assertSee('Chivita');
    }

    public function test_one_business_never_reaches_anothers_records(): void
    {
        $other = $this->registerBusiness(['email' => 'other@example.com']);
        $mine = Customer::create(['business_id' => $this->owner->business_id, 'name' => 'Musa', 'status' => 'active', 'type' => 'salesman']);

        $this->phone($other)->getJson('/api/v1/customers/'.$mine->id)->assertNotFound();
        $this->getJson('/api/v1/products')->assertOk()->assertJsonCount(0, 'data');
    }
}
