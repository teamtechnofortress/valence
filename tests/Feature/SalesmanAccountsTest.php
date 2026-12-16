<?php

namespace Tests\Feature;

use App\Models\BulkPrice;
use App\Models\Credit;
use App\Models\CreditPayment;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\RegisterEntry;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The client's rules: salesmen do not use the app. The store keeper runs deliveries and returns, the
 * cashier records the salesmen's money, unpaid money is on the salesman, the owner fixes mistakes.
 */
class SalesmanAccountsTest extends TestCase
{
    /** Two crates at ₦8,500.00 with 7.5% VAT. */
    private const TOTAL = 1827500;

    private const HALF = 913750;

    private User $owner;

    private User $cashier;

    private User $keeper;

    private Driver $driver;

    private Product $malt;

    private BulkPrice $crate;

    private Customer $buyer;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00', 'Africa/Lagos'));
        $this->owner = $this->registerBusiness();
        $bid = $this->owner->business_id;
        $this->malt = Product::create(['business_id' => $bid, 'name' => 'Malt 33cl', 'sku' => 'MALT',
            'cost' => 30000, 'selling_price' => 40000, 'stock' => 240, 'allow_bulk_sale' => true]);
        $this->crate = BulkPrice::create(['business_id' => $bid, 'product_id' => $this->malt->id,
            'bulk_unit' => 'Crate', 'units_per_bulk' => 24, 'price' => 850000]);
        $this->buyer = Customer::create(['business_id' => $bid, 'name' => 'Mama Nkechi', 'status' => 'active', 'address' => '4 Allen Avenue']);
        $this->driver = Driver::create(['business_id' => $bid, 'name' => 'Emeka', 'vehicle' => 'Truck 1', 'is_active' => true]);
        $this->cashier = $this->addMember($this->owner, 'Accountant');
        $this->keeper = $this->addMember($this->owner, 'Store Keeper');
    }

    /** An order put on a truck: the invoice is issued with the salesman on it. */
    private function load(): Delivery
    {
        $this->signedIn($this->owner)->post('/invoices', [
            'token' => (string) Str::uuid(),
            'customer_id' => $this->buyer->id,
            'items' => [['what' => "product:{$this->malt->id}::{$this->crate->id}", 'qty' => '2']],
            'order_channel' => 'Phone',
            'due_date' => '2026-12-10',
            'delivery_address' => '4 Allen Avenue',
            'driver_id' => $this->driver->id,
        ])->assertSessionHasNoErrors();
        $this->invoiceOnCredit(Invoice::withoutGlobalScope('business')->latest('id')->firstOrFail(), $this->owner);
        $this->signedIn($this->owner);

        return Delivery::withoutGlobalScope('business')->latest('id')->firstOrFail();
    }

    private function deliver(Delivery $delivery): void
    {
        foreach (['out', 'delivered'] as $step) {
            $this->signedIn($this->keeper)->post("/deliveries/{$delivery->id}/status", ['to' => $step])->assertSessionHasNoErrors();
        }
    }

    private function receive(array $amounts, Credit $credit, ?string $token = null, ?User $by = null): TestResponse
    {
        return $this->signedIn($by ?? $this->cashier)->from("/salesman-accounts/{$this->driver->id}")
            ->post("/salesman-accounts/{$this->driver->id}/money", ['token' => $token ?? (string) Str::uuid(), 'money' => [$credit->id => $amounts]]);
    }

    private function credit(Delivery $delivery): Credit
    {
        return Credit::withoutGlobalScope('business')->where('sale_id', $delivery->sale_id)->firstOrFail();
    }

    private function till(): int
    {
        return (int) RegisterEntry::withoutGlobalScope('business')->where('type', 'debt_payment')->sum('amount');
    }

    public function test_the_store_keeper_runs_deliveries_and_unpaid_money_is_on_the_salesman(): void
    {
        $delivery = $this->load();
        $this->assertNull($this->credit($delivery)->driver_id); // not on them until it is delivered

        $this->signedIn($this->keeper)->get("/deliveries/{$delivery->id}")->assertOk()->assertSee('Record drinks sent back');
        $this->deliver($delivery);

        $this->assertSame($this->driver->id, (int) $this->credit($delivery)->driver_id);
        $this->signedIn($this->owner)->get('/dashboard')->assertSee('Owed, by salesman')->assertSee('Emeka');
        $this->signedIn($this->owner)->get('/salesman-accounts')->assertOk()->assertSee('Emeka')->assertSee('₦18,275.00')
            ->assertSee('<h1>Drivers</h1>', false)->assertSeeInOrder(['MANAGEMENT / REPORTS', 'Salesmen', 'Expenses'])->assertDontSee('Salesman Accounts');
        $this->signedIn($this->keeper)->get('/salesman-accounts')->assertForbidden(); // money is the cashier's
    }

    public function test_drinks_sent_back_show_on_the_salesmans_day(): void
    {
        $delivery = $this->load();
        $sale = Sale::withoutGlobalScope('business')->findOrFail($delivery->sale_id);
        $item = $sale->items()->withoutGlobalScopes()->first();

        $this->signedIn($this->keeper)->post('/sales/returns', ['sale' => $sale->id, 'token' => (string) Str::uuid(),
            'reason' => 'no_money', 'qty' => [$item->id => '1'], 'confirm' => '1'])->assertSessionHasNoErrors();

        $this->signedIn($this->cashier)->get("/salesman-accounts/{$this->driver->id}")->assertOk()
            ->assertSee('Customer had no money')->assertSee('₦9,137.50');
    }

    public function test_the_cashier_records_the_money_a_salesman_brings(): void
    {
        $delivery = $this->load();
        $this->deliver($delivery);
        $credit = $this->credit($delivery);
        $this->signedIn($this->cashier)->get("/salesman-accounts/{$this->driver->id}")->assertOk()->assertSee('Mama Nkechi')->assertSee('Moniepoint - Valence 1');

        $this->receive(['Cash' => '18000', 'UBA' => '1000'], $credit)->assertSessionHasErrors('money'); // more than is owed
        $this->assertSame(0, CreditPayment::withoutGlobalScope('business')->count()); // refused as a whole

        $token = (string) Str::uuid();
        $this->receive(['Cash' => '5,000', 'Bank Transfer' => '4137.50'], $credit, $token)->assertSessionHasNoErrors();
        $this->receive(['Cash' => '5,000', 'Bank Transfer' => '4137.50'], $credit, $token)->assertSessionHasNoErrors();

        $this->assertSame(self::TOTAL - self::HALF, $this->credit($delivery)->outstanding());
        $this->assertSame(2, CreditPayment::withoutGlobalScope('business')->where('driver_id', $this->driver->id)->count());
        $this->assertSame(self::HALF, $this->till());
        $this->signedIn($this->owner)->get('/salesman-accounts')->assertSee('Cash ₦5,000.00');

        $this->receive(['Cash' => '100'], $credit, null, $this->keeper)->assertForbidden();
    }

    public function test_a_salesman_cannot_be_paid_for_someone_elses_order(): void
    {
        $delivery = $this->load();
        $credit = $this->credit($delivery);
        $tunde = Driver::create(['business_id' => $this->owner->business_id, 'name' => 'Tunde', 'is_active' => true]);

        $this->signedIn($this->cashier)->from('/salesman-accounts')->post("/salesman-accounts/{$tunde->id}/money",
            ['token' => 'x', 'money' => [$credit->id => ['Cash' => '100']]])->assertSessionHasErrors('money');
        $this->signedIn($this->registerBusiness())->get("/salesman-accounts/{$tunde->id}")->assertNotFound();
    }

    public function test_only_the_owner_removes_a_wrong_payment(): void
    {
        $delivery = $this->load();
        $this->deliver($delivery);
        $credit = $this->credit($delivery);
        $this->receive(['Cash' => '18275'], $credit)->assertSessionHasNoErrors();
        $payment = CreditPayment::withoutGlobalScope('business')->sole();

        $manager = $this->addMember($this->owner, 'Manager');
        $this->signedIn($manager)->delete("/credit-payments/{$payment->id}", ['reason' => 'x'])->assertForbidden();
        $this->signedIn($manager)->get("/credits/{$credit->id}")->assertDontSee('>Wrong<', false);
        $this->signedIn($this->owner)->get("/credits/{$credit->id}")->assertSee('>Wrong<', false);
        $this->signedIn($this->owner)->from("/credits/{$credit->id}")->delete("/credit-payments/{$payment->id}")->assertSessionHasErrors('reason');
        $this->signedIn($this->owner)->delete("/credit-payments/{$payment->id}", ['reason' => 'Wrong customer'])->assertSessionHasNoErrors();

        $credit = $this->credit($delivery);
        $this->assertSame([0, self::TOTAL, 'open'], [$credit->amount_paid, $credit->outstanding(), $credit->status]);
        $this->assertSame($this->driver->id, (int) $credit->driver_id);
        $this->assertSame(0, $this->till());
        $this->assertSame(0, CreditPayment::withoutGlobalScope('business')->count());
        $removed = CreditPayment::withoutGlobalScope('business')->withTrashed()->sole();
        $this->assertSame([$this->owner->id, 'Wrong customer'], [(int) $removed->removed_by, $removed->removed_reason]);
    }

    public function test_the_manager_cancels_invoices(): void
    {
        $delivery = $this->load();
        $invoice = Invoice::withoutGlobalScope('business')->where('sale_id', $delivery->sale_id)->sole();

        $this->signedIn($this->addMember($this->owner, 'Manager'))->post("/invoices/{$invoice->id}/cancel", ['confirm' => '1'])->assertSessionHasNoErrors();

        $this->assertSame(240.0, (float) Product::withoutGlobalScope('business')->whereKey($this->malt->id)->value('stock'));
    }

    public function test_the_manager_sends_a_walk_in_sale_with_a_salesman(): void
    {
        $this->signedIn($this->owner)->post('/sales', ['token' => 'walk', 'items' => [['type' => 'product', 'id' => $this->malt->id, 'qty' => '2']],
            'expected_total' => 86000, 'method' => 'Cash'])->assertCreated();
        $sale = Sale::withoutGlobalScope('business')->latest('id')->first();

        $this->signedIn($this->cashier)->post('/deliveries', ['sale_id' => $sale->id, 'driver_id' => $this->driver->id, 'delivery_date' => '2026-12-10'])->assertForbidden();
        $this->signedIn($this->addMember($this->owner, 'Manager'))->post('/deliveries', ['sale_id' => $sale->id, 'driver_id' => $this->driver->id, 'delivery_date' => '2026-12-10'])->assertSessionHasNoErrors();

        $this->assertSame($this->driver->id, (int) Delivery::withoutGlobalScope('business')->where('sale_id', $sale->id)->sole()->driver_id);
    }
}
