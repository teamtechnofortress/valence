<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Sale;
use App\Models\SavedSale;
use App\Services\Checkout;
use App\Services\Settings;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Client's flow: the store keeper makes up a sale and saves it; the accountant loads and completes it. */
class SavedSalesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // The real Accountant role, as the client wants it.
        config(['permissions.roles.Accountant.permissions' => array_values(array_diff(config('permissions.roles.Accountant.permissions'), ['sales.create']))]);
    }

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

        $this->signedIn($accountant)->get('/sales/saved')->assertSee('Saved Sales')->assertSee('(1)');
        $this->signedIn($accountant)->get('/sales/saved')->assertOk()->assertSee($keeper->name)->assertSee("/sales/saved/{$id}", false);
        $pay = fn () => $this->postJson('/sales', ['token' => (string) Str::uuid(), 'saved_id' => $id, 'items' => $items,
            'method' => 'Moniepoint - Valence 1', 'expected_total' => 1700000]);
        $pay()->assertCreated();
        $this->get('/sales/'.Sale::first()->id.'/receipt')->assertOk()->assertSeeInOrder(['Total items', '2', 'Subtotal']);
        $this->assertSame(0, SavedSale::count());
        $this->get('/sales/saved')->assertDontSee('(1)');
        $this->assertSame('8.000', (string) $product->fresh()->stock);

        // A second till still holding the same saved cart gets nothing sold.
        $pay()->assertStatus(422)->assertJsonValidationErrors('saved_id');
        $this->assertSame(1, Sale::count());
    }

    public function test_the_accountant_cannot_create_or_change_a_sale(): void
    {
        config(['wholesale.defaults.tax_active' => false]);
        $owner = $this->registerBusiness();
        $keeper = $this->addMember($owner, 'Store Keeper');
        $accountant = $this->addMember($owner, 'Accountant');
        $this->signedIn($owner);
        $product = Product::create(['business_id' => $owner->business_id, 'store_id' => $owner->store()?->id, 'name' => 'Malt', 'sku' => 'MALT', 'unit' => 'Cases',
            'selling_price' => 850000, 'cost' => 720000, 'stock' => 10, 'status' => 'active']);
        $items = [['type' => 'product', 'id' => $product->id, 'qty' => '2']];

        $this->signedIn($accountant)->get('/sales/create')->assertForbidden();
        $this->postJson('/pos/saved', ['items' => $items])->assertForbidden();
        $this->postJson('/sales', ['token' => (string) Str::uuid(), 'items' => $items, 'method' => 'Cash', 'expected_total' => 1700000])
            ->assertStatus(422)->assertJsonValidationErrors('saved_id');
        $this->get('/sales/saved')->assertOk()->assertSee('No saved sales are waiting')->assertSee('Saved Sales')->assertDontSee('New Sale');

        $id = $this->signedIn($keeper)->postJson('/pos/saved', ['items' => $items])->json('id');
        $this->get('/sales/saved')->assertForbidden();

        $this->signedIn($accountant)->get('/sales/saved')->assertSee($keeper->name)->assertSee('₦17,000.00');
        $this->get("/sales/saved/{$id}")->assertOk()->assertSee('"locked":true', false);

        // Whatever the screen sends, what is sold is what the store keeper saved.
        $token = (string) Str::uuid();
        $tampered = ['token' => $token, 'saved_id' => $id, 'items' => [['type' => 'product', 'id' => $product->id, 'qty' => '5']],
            'method' => 'Cash', 'expected_total' => 1700000];
        $this->postJson('/sales', $tampered)->assertCreated();
        $this->assertSame(1700000, Sale::first()->total);
        $this->assertSame('8.000', (string) $product->fresh()->stock);
        $this->postJson('/sales', $tampered)->assertCreated(); // sent twice, sold once
        $this->assertSame(1, Sale::count());
        $this->get("/sales/saved/{$id}")->assertRedirect('/sales/saved');

        $second = $this->signedIn($keeper)->postJson('/pos/saved', ['items' => $items])->json('id');
        // Only the owner deletes.
        $this->signedIn($accountant)->get('/sales/saved')->assertSee('View &amp; Complete', false)->assertDontSee('Delete');
        $this->delete("/pos/saved/{$second}")->assertForbidden();
        $this->signedIn($keeper)->deleteJson("/pos/saved/{$second}")->assertForbidden();
        $this->assertSame(1, SavedSale::count());
        $this->signedIn($owner)->get('/sales/saved')->assertSee('Delete');
        $this->delete("/pos/saved/{$second}")->assertRedirect('/sales/saved');
        $this->assertSame(0, SavedSale::count());
    }

    public function test_only_the_clients_payment_methods_are_offered(): void
    {
        $owner = $this->registerBusiness();

        $this->assertSame(['Cash', 'Bank Transfer', 'Moniepoint - Valence 1', 'Moniepoint - Valence 2',
            'Moniepoint - Valence 4', 'Moniepoint - Valence 5', 'Moniepoint - Valence 6', 'Wallet', 'Split Payment', 'Credit Sale', 'First Bank', 'UBA', 'UBA POS'],
            app(Checkout::class)->methods($owner->business_id));
    }

    /** Section 23: a presale or docket loads by code and never touched stock. */
    public function test_a_presale_or_docket_loads_by_code_and_moves_no_stock(): void
    {
        $owner = $this->registerBusiness();
        $this->signedIn($owner);
        $product = Product::create(['business_id' => $owner->business_id, 'store_id' => $owner->store()?->id, 'name' => 'Malt', 'sku' => 'MALT', 'unit' => 'Cases',
            'selling_price' => 850000, 'cost' => 720000, 'stock' => 10, 'status' => 'active']);

        $saved = $this->postJson('/pos/saved', ['items' => [['type' => 'product', 'id' => $product->id, 'qty' => '2']]])->assertCreated();
        $code = $saved->json('code');
        $this->assertMatchesRegularExpression('/^PS-[A-Z2-9]{5}$/', $code);

        $this->getJson('/pos/saved?code='.strtolower(substr($code, 3)))->assertOk()->assertJsonCount(1)->assertJsonPath('0.code', $code);
        $this->getJson('/pos/saved?code=PS-NOPE1')->assertOk()->assertJsonCount(0);
        $this->get('/sales/saved?code='.$code)->assertRedirect('/sales/saved/'.$saved->json('id'));
        $this->get($saved->json('docket'))->assertOk()->assertSee('DOCKET — NOT A RECEIPT')->assertSee($code)->assertSee('Share on WhatsApp');
        $pdf = $this->get($saved->json('docket').'?pdf=1')->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $this->assertSame('10.000', (string) $product->fresh()->stock);
        $this->assertSame(0, Sale::count());

        app(Settings::class)->set($owner->business, 'dockets_enabled', false);
        $this->get($saved->json('docket'))->assertNotFound();
    }

    public function test_the_accountant_adds_a_note_and_gives_a_discount_within_her_limit(): void
    {
        config(['wholesale.defaults.tax_active' => false]);
        $owner = $this->registerBusiness();
        $keeper = $this->addMember($owner, 'Store Keeper');
        $accountant = $this->addMember($owner, 'Accountant');
        $this->signedIn($owner);
        $product = Product::create(['business_id' => $owner->business_id, 'store_id' => $owner->store()?->id, 'name' => 'Malt', 'sku' => 'MALT', 'unit' => 'Cases',
            'selling_price' => 850000, 'cost' => 720000, 'stock' => 10, 'status' => 'active']);
        $items = [['type' => 'product', 'id' => $product->id, 'qty' => '2']];
        $id = $this->signedIn($keeper)->postJson('/pos/saved', ['items' => $items, 'note' => 'Deliver before noon'])->json('id');
        $body = fn (array $over = []) => array_merge(['token' => (string) Str::uuid(), 'saved_id' => $id, 'items' => $items, 'method' => 'Cash',
            'discount_type' => 'percent', 'discount_value' => '5', 'accountant_note' => 'Paid by his wife, 5% agreed with the boss'], $over);

        // No limit set for the accountant yet: the discount is refused and nothing is sold.
        $this->signedIn($accountant)->postJson('/sales', $body(['expected_total' => 1615000]))->assertStatus(422)->assertJsonValidationErrors('discount_value');
        $this->assertSame(0, Sale::count());

        $this->signedIn($owner)->put('/settings/discount_limits', ['limits' => [$this->role($owner, 'Owner')->id => 100, $this->role($owner, 'Accountant')->id => 5]])->assertSessionHas('success');
        $this->signedIn($accountant)->postJson('/sales', $body(['expected_total' => 1615000]))->assertCreated();

        $sale = Sale::firstOrFail();
        $this->assertSame([1700000, 85000, 1615000], [$sale->subtotal, $sale->discount, $sale->total]);
        $this->assertSame('Deliver before noon', $sale->note, 'the store keeper\'s note is kept');
        $this->assertSame('Paid by his wife, 5% agreed with the boss', $sale->accountant_note);
        $this->signedIn($owner)->get("/sales/{$sale->id}")->assertOk()->assertSee("Accountant's note:", false)->assertSee('Paid by his wife');
    }
}
