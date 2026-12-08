<?php

namespace Tests\Feature;

use App\Mail\AuthorizationCodeMail;
use App\Models\ActivityLog;
use App\Models\BulkPrice;
use App\Models\Credit;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Register;
use App\Models\RegisterEntry;
use App\Models\Sale;
use App\Models\Service;
use App\Models\User;
use App\Services\Settings;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** POS checkout — spec Sections 7 and 21, with the Section 23 selling lines that apply. */
class PosCheckoutTest extends TestCase
{
    private User $owner;

    private Product $malt;

    private BulkPrice $crate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->registerBusiness();
        $this->malt = $this->product(['name' => 'Malt 33cl', 'sku' => 'MALT', 'barcode' => '600111', 'cost' => 30000, 'selling_price' => 40000, 'stock' => 240, 'allow_bulk_sale' => true]);
        $this->crate = BulkPrice::create(['business_id' => $this->owner->business_id, 'product_id' => $this->malt->id, 'bulk_unit' => 'Crate', 'units_per_bulk' => 24, 'price' => 850000]);
    }

    private function product(array $attrs): Product
    {
        return Product::create($attrs + ['business_id' => $this->owner->business_id]);
    }

    private function setting(string $key, mixed $value): void
    {
        app(Settings::class)->set($this->owner->business_id, $key, $value);
    }

    /** One single bottle at ₦400 + 7.5% VAT = ₦430, unless overridden. */
    private function sell(User $user, array $over = []): TestResponse
    {
        return $this->signedIn($user)->postJson('/sales', array_merge([
            'token' => (string) Str::uuid(),
            'items' => [['type' => 'product', 'id' => $this->malt->id, 'qty' => '1']],
            'expected_total' => 43000,
            'method' => 'Cash',
        ], $over));
    }

    private function stock(): float
    {
        return (float) Product::withoutGlobalScope('business')->find($this->malt->id)->stock;
    }

    private function assertNothingSold(): void
    {
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('register_entries', 0);
        $this->assertSame(240.0, $this->stock());
    }

    public function test_a_full_sale_writes_sale_payment_register_entry_and_moves_stock(): void
    {
        $cashier = $this->addMember($this->owner, 'Accountant');
        $this->sell($cashier, ['amount_paid' => '500'])->assertCreated();

        $sale = Sale::firstOrFail();
        $this->assertStringStartsWith('SALE-', $sale->number);
        $this->assertNull($sale->customer_id, 'defaults to Walk-in Customer');
        $this->assertSame([40000, 3000, 43000], [$sale->subtotal, $sale->tax, $sale->total]);
        $this->assertSame([50000, 7000, 'paid'], [$sale->amount_tendered, $sale->change_given, $sale->payment_status]);
        $this->assertSame(['Cash', 43000], [Payment::first()->method, Payment::first()->amount]);
        $this->assertSame(43000, RegisterEntry::first()->amount, 'register holds what stayed in the drawer');
        $this->assertSame('open', Register::first()->status);
        $this->assertSame(239.0, $this->stock());
        $this->assertTrue(ActivityLog::where('module', 'Sales')->where('action', 'create')->exists());
    }

    /** Section 23: pack/carton sells at bulk price and decrements the right unit count. */
    public function test_a_crate_sells_at_the_crate_price_and_takes_24_units(): void
    {
        $this->sell($this->owner, [
            'items' => [['type' => 'product', 'id' => $this->malt->id, 'bulk_id' => $this->crate->id, 'qty' => '2']],
            'expected_total' => 1827500, // 2 × ₦8,500 + 7.5%
        ])->assertCreated();

        $item = Sale::first()->items()->first();
        $this->assertSame([850000, 'Crate', 24], [$item->unit_price, $item->bulk_unit, $item->units_per_bulk]);
        $this->assertSame(48.0, (float) $item->base_units);
        $this->assertSame(192.0, $this->stock());
    }

    public function test_variant_stock_and_product_total_both_drop_and_services_move_no_stock(): void
    {
        $coke = $this->product(['name' => 'Coke', 'sku' => 'COKE', 'has_variants' => true, 'stock' => 15, 'selling_price' => 20000]);
        $red = $coke->variants()->create(['business_id' => $this->owner->business_id, 'color' => 'Red', 'sku' => 'COKE-R', 'selling_price' => 20000, 'stock' => 5]);
        $blue = $coke->variants()->create(['business_id' => $this->owner->business_id, 'color' => 'Blue', 'sku' => 'COKE-B', 'selling_price' => 20000, 'stock' => 10]);
        $delivery = Service::create(['business_id' => $this->owner->business_id, 'name' => 'Delivery', 'price' => 50000]);

        $this->sell($this->owner, ['items' => [
            ['type' => 'product', 'id' => $coke->id, 'variant_id' => $red->id, 'qty' => '3'],
            ['type' => 'service', 'id' => $delivery->id, 'qty' => '1'],
        ], 'expected_total' => 118250])->assertCreated();

        $this->assertSame([2.0, 10.0, 12.0], [(float) $red->fresh()->stock, (float) $blue->fresh()->stock, (float) $coke->fresh()->stock]);

        // only 2 red left, even though the product as a whole has 12
        $this->sell($this->owner, ['items' => [['type' => 'product', 'id' => $coke->id, 'variant_id' => $red->id, 'qty' => '3']], 'expected_total' => 64500])
            ->assertStatus(422);
        $this->assertSame(2.0, (float) $red->fresh()->stock);
    }

    public function test_overselling_is_refused_and_leaves_nothing_behind_unless_negative_stock_is_on(): void
    {
        $order = ['items' => [['type' => 'product', 'id' => $this->malt->id, 'bulk_id' => $this->crate->id, 'qty' => '11']], 'expected_total' => 10051250];
        $this->sell($this->owner, $order)->assertStatus(422)->assertJsonValidationErrors('items');
        $this->assertNothingSold();

        $this->setting('negative_stock', true);
        $this->sell($this->owner, $order)->assertCreated();
        $this->assertSame(-24.0, $this->stock());
    }

    /** Section 23: Cashier at 0% cannot discount; Manager at 10% can give 10% but not 11%. */
    public function test_discount_limits_are_enforced_by_the_server(): void
    {
        $cashier = $this->addMember($this->owner, 'Accountant');
        $manager = $this->addMember($this->owner, 'Manager');

        $this->sell($cashier, ['discount_type' => 'percent', 'discount_value' => '1', 'expected_total' => 42570])
            ->assertStatus(422)->assertJsonPath('errors.discount_value.0', 'Your role (Accountant) may give a discount of at most 0%.');
        $this->sell($manager, ['discount_type' => 'percent', 'discount_value' => '11', 'expected_total' => 38270])
            ->assertStatus(422)->assertJsonPath('errors.discount_value.0', 'Your role (Manager) may give a discount of at most 10%.');
        $this->sell($manager, ['discount_type' => 'amount', 'discount_value' => '40.01', 'expected_total' => 38699])->assertStatus(422);
        $this->assertNothingSold();
        $this->assertTrue(ActivityLog::where('action', 'discount blocked')->exists());

        $this->sell($manager, ['discount_type' => 'percent', 'discount_value' => '10', 'expected_total' => 38700])->assertCreated();
        $this->assertSame(4000, Sale::first()->discount);
        $this->sell($this->owner, ['discount_type' => 'percent', 'discount_value' => '20', 'expected_total' => 34400])->assertCreated();
    }

    /** Section 23: Cashier cannot override price; Manager can. */
    public function test_price_override_needs_the_permission_and_the_setting(): void
    {
        $cashier = $this->addMember($this->owner, 'Accountant');
        $manager = $this->addMember($this->owner, 'Manager');
        $cheap = ['items' => [['type' => 'product', 'id' => $this->malt->id, 'qty' => '1', 'price' => '350']], 'expected_total' => 37625];

        $this->sell($cashier, $cheap)->assertForbidden();
        $this->setting('price_override', false);
        $this->sell($manager, $cheap)->assertForbidden();
        $this->assertNothingSold();

        $this->setting('price_override', true);
        $this->sell($manager, $cheap)->assertCreated();
        $this->assertSame([40000, 35000], [Sale::first()->items->first()->list_price, Sale::first()->items->first()->unit_price]);
        $this->assertTrue(ActivityLog::where('action', 'price change')->exists());
    }

    public function test_selling_below_cost_is_blocked_when_switched_off(): void
    {
        $this->setting('price_override', true);
        $this->sell($this->owner, ['items' => [['type' => 'product', 'id' => $this->malt->id, 'qty' => '1', 'price' => '299']], 'expected_total' => 32143])
            ->assertStatus(422);
        $this->sell($this->owner, ['discount_type' => 'percent', 'discount_value' => '50', 'expected_total' => 21500])->assertStatus(422);
        $this->assertNothingSold();
    }

    /** Section 23: split payment sums correctly; change/balance is right. */
    public function test_split_payment(): void
    {
        $split = fn (array $rows) => ['method' => 'Split Payment', 'payments' => $rows];

        $this->sell($this->owner, $split([['method' => 'Cash', 'amount' => '100'], ['method' => 'UBA', 'amount' => '200']]))->assertStatus(422);
        // a card cannot be over-charged to produce change
        $this->sell($this->owner, $split([['method' => 'UBA', 'amount' => '500']]))->assertStatus(422);
        $this->assertNothingSold();

        $this->sell($this->owner, $split([['method' => 'UBA', 'amount' => '300'], ['method' => 'Cash', 'amount' => '200']]))->assertCreated();
        $sale = Sale::first();
        $this->assertSame([43000, 7000], [$sale->amount_paid, $sale->change_given]);
        $this->assertSame(['UBA' => 30000, 'Cash' => 13000], Payment::pluck('amount', 'method')->all());
        $this->assertSame(43000, (int) RegisterEntry::sum('amount'));
    }

    public function test_credit_sale_needs_a_customer_and_records_what_is_owed(): void
    {
        $this->sell($this->owner, ['method' => 'Credit Sale'])->assertStatus(422)->assertJsonValidationErrors('customer_id');
        $blocked = Customer::create(['business_id' => $this->owner->business_id, 'name' => 'Bad Debtor', 'status' => 'blocked']);
        $this->sell($this->owner, ['method' => 'Credit Sale', 'customer_id' => $blocked->id])->assertStatus(422);
        $this->assertNothingSold();

        $buyer = Customer::create(['business_id' => $this->owner->business_id, 'name' => 'Mama Nkechi']);
        $this->sell($this->owner, ['method' => 'Credit Sale', 'customer_id' => $buyer->id, 'amount_paid' => '100', 'deposit_method' => 'Cash'])->assertCreated();

        $credit = Credit::firstOrFail();
        $this->assertSame(33000, $credit->outstanding());
        $this->assertSame(now('Africa/Lagos')->addDays(30)->toDateString(), $credit->due_date->toDateString());
        $this->assertSame('partial', Sale::first()->payment_status);
        $this->assertSame(10000, (int) RegisterEntry::sum('amount'), 'only money received reaches the register');
        $this->assertSame(239.0, $this->stock());
    }

    public function test_credit_sale_asks_for_an_authorization_code_when_the_business_requires_it(): void
    {
        Mail::fake();
        $this->setting('auth_enabled', true);
        $this->setting('auth_credit_sale', true);
        $buyer = Customer::create(['business_id' => $this->owner->business_id, 'name' => 'Mama Nkechi']);
        $order = ['method' => 'Credit Sale', 'customer_id' => $buyer->id];

        $this->sell($this->owner, $order)->assertStatus(422)->assertJsonValidationErrors('auth_code');
        $this->signedIn($this->owner)->postJson('/pos/authorization-code')->assertOk();
        $code = null;
        Mail::assertSent(AuthorizationCodeMail::class, function ($m) use (&$code) {
            $code = $m->code;

            return true;
        });
        $this->sell($this->owner, $order + ['auth_code' => $code])->assertCreated();
    }

    /** Section 23: back-dated sale is blocked without permission, allowed with it. */
    public function test_back_dating_is_permission_gated(): void
    {
        $cashier = $this->addMember($this->owner, 'Accountant');
        $manager = $this->addMember($this->owner, 'Manager');
        $lastWeek = now('Africa/Lagos')->subDays(7)->toDateString();

        $this->sell($cashier, ['sale_date' => $lastWeek])->assertForbidden();
        $this->sell($manager, ['sale_date' => now('Africa/Lagos')->addDay()->toDateString()])->assertStatus(422);
        $this->setting('backdated_sales', false);
        $this->sell($manager, ['sale_date' => $lastWeek])->assertForbidden();
        $this->assertNothingSold();

        $this->setting('backdated_sales', true);
        $this->sell($manager, ['sale_date' => $lastWeek])->assertCreated();
        $sale = Sale::first();
        $this->assertTrue($sale->is_backdated);
        $this->assertSame($lastWeek, $sale->sold_at->setTimezone('Africa/Lagos')->toDateString());
    }

    /** Section 23 / 21: tax inclusive and exclusive examples. */
    public function test_tax_exclusive_and_inclusive_examples(): void
    {
        $big = $this->product(['name' => 'Pallet', 'sku' => 'PAL', 'selling_price' => 10_000_000, 'stock' => 10]);
        $this->sell($this->owner, ['items' => [['type' => 'product', 'id' => $big->id, 'qty' => '1']], 'expected_total' => 10_750_000])->assertCreated();

        $this->setting('tax_mode', 'inclusive');
        $big->update(['selling_price' => 10_750_000]);
        $this->sell($this->owner, ['items' => [['type' => 'product', 'id' => $big->id, 'qty' => '1']], 'expected_total' => 10_750_000])->assertCreated();

        $this->assertSame([750_000, 750_000], Sale::orderBy('id')->pluck('tax')->all());
        $this->assertSame([10_750_000, 10_750_000], Sale::orderBy('id')->pluck('total')->all());
    }

    public function test_a_repeated_submit_creates_one_sale_and_a_stale_total_is_refused(): void
    {
        $token = (string) Str::uuid();
        $first = $this->sell($this->owner, ['token' => $token])->assertCreated();
        $second = $this->sell($this->owner, ['token' => $token])->assertCreated();
        $this->assertSame($first->json('number'), $second->json('number'));
        $this->assertDatabaseCount('sales', 1);
        $this->assertSame(239.0, $this->stock());

        $this->malt->update(['selling_price' => 45000]);
        $this->sell($this->owner)->assertStatus(422)->assertJsonValidationErrors('total');
        $this->assertDatabaseCount('sales', 1);
    }

    public function test_bad_input_is_refused(): void
    {
        $line = fn (array $over) => ['items' => [array_merge(['type' => 'product', 'id' => $this->malt->id, 'qty' => '1'], $over)]];

        foreach (['0', '-1', 'abc', '1.5'] as $qty) {
            $this->sell($this->owner, $line(['qty' => $qty]))->assertStatus(422);
        }
        $this->sell($this->owner, ['items' => []])->assertStatus(422);
        $this->sell($this->owner, ['method' => 'Bitcoin'])->assertStatus(422);
        $this->sell($this->owner, ['amount_paid' => '100'])->assertStatus(422);

        $other = $this->registerBusiness();
        $theirs = Product::create(['business_id' => $other->business_id, 'name' => 'Theirs', 'sku' => 'T', 'selling_price' => 40000, 'stock' => 5]);
        $stranger = Customer::create(['business_id' => $other->business_id, 'name' => 'Stranger']);
        $this->sell($this->owner, $line(['id' => $theirs->id]))->assertStatus(422);
        $this->sell($this->owner, ['customer_id' => $stranger->id])->assertStatus(422);
        $this->assertNothingSold();
    }

    public function test_who_may_use_the_till_and_see_receipts(): void
    {
        $staff = $this->addMember($this->owner, 'Staff');
        $cashier = $this->addMember($this->owner, 'Accountant');
        $this->signedIn($staff)->get('/sales/create')->assertForbidden();
        $this->sell($staff)->assertForbidden();

        $this->signedIn($cashier)->get('/sales/create')->assertOk()->assertSee('Complete Sale')
            ->assertDontSee('"cost"', false);

        $mine = $this->sell($cashier)->json('receipt');
        $this->signedIn($cashier)->get($mine)->assertOk()->assertSee('₦430.00')->assertSee('size: 80mm auto', false)->assertSee('Print receipt');
        $ownerSale = $this->sell($this->owner)->json('receipt');
        $this->signedIn($cashier)->get($ownerSale)->assertForbidden();
        $this->signedIn($this->registerBusiness())->get($mine)->assertNotFound();

        $this->signedIn($cashier)->postJson('/pos/customers', ['name' => 'New Buyer'])->assertCreated();
        $this->signedIn($staff)->postJson('/pos/customers', ['name' => 'Nope'])->assertForbidden();
    }
}
