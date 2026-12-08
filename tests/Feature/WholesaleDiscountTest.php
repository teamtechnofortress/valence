<?php

namespace Tests\Feature;

use App\Models\BulkPrice;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Services\Settings;
use App\Services\WholesaleDiscount;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** The client's pricing rules: fixed company prices, wholesale discount limits by quantity. */
class WholesaleDiscountTest extends TestCase
{
    /** One crate at ₦8,500.00 before 7.5% VAT. */
    private const CRATE = 850000;

    private User $owner;

    private User $cashier;

    private Product $malt;

    private BulkPrice $crate;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00', 'Africa/Lagos'));
        $this->owner = $this->registerBusiness();
        $this->cashier = $this->addMember($this->owner, 'Accountant');
        $this->malt = Product::create(['business_id' => $this->owner->business_id, 'name' => 'Malt 33cl', 'sku' => 'MALT', 'unit' => 'Bottle',
            'cost' => 30000, 'selling_price' => 40000, 'stock' => 4800, 'allow_bulk_sale' => true]);
        $this->crate = BulkPrice::create(['business_id' => $this->owner->business_id, 'product_id' => $this->malt->id,
            'bulk_unit' => 'Crate', 'units_per_bulk' => 24, 'price' => self::CRATE]);
    }

    private function steps(): void
    {
        $this->signedIn($this->owner)->put('/settings/discount_limits', ['wholesale_max' => '3.2', 'tiers' => [
            ['from' => '50', 'percent' => '3.2'], ['from' => '10', 'percent' => '1.5'], ['from' => '', 'percent' => ''],
        ]])->assertSessionHasNoErrors();
    }

    private function sell(int $crates, string $percent, ?Customer $buyer = null, ?User $by = null): TestResponse
    {
        $subtotal = self::CRATE * $crates;
        $net = $subtotal - intdiv($subtotal * (int) round((float) $percent * 100), 10000);

        return $this->signedIn($by ?? $this->cashier)->postJson('/sales', [
            'token' => (string) Str::uuid(),
            'items' => [['type' => 'product', 'id' => $this->malt->id, 'bulk_id' => $this->crate->id, 'qty' => (string) $crates]],
            'expected_total' => $net + (int) round($net * 0.075),
            'customer_id' => $buyer?->id,
            'discount_type' => 'percent',
            'discount_value' => $percent,
            'method' => 'Cash',
        ]);
    }

    private function buyer(string $name, string $group = 'wholesale'): Customer
    {
        return Customer::create(['business_id' => $this->owner->business_id, 'name' => $name, 'price_group' => $group, 'status' => 'active']);
    }

    public function test_the_limit_follows_the_quantity_for_wholesale_and_walk_in_buyers(): void
    {
        $this->steps();
        $shop = $this->buyer('Mama Nkechi');

        $this->sell(9, '0.5', $shop)->assertStatus(422); // under the first step
        $this->sell(10, '1.6', $shop)->assertStatus(422)->assertJsonPath('errors.discount_value.0', 'This order of 10 crates or packs may have a discount of at most 1.5%.');
        $this->sell(10, '1.5', $shop)->assertCreated(); // a cashier may give what the limit allows
        $this->sell(50, '3.2')->assertCreated(); // walk-in: same treatment
        $this->sell(50, '3.3', $shop, $this->owner)->assertStatus(422); // nobody goes above it
        $this->sell(50, '3.2', $this->buyer('Corner Kiosk', 'retail'))->assertStatus(422)
            ->assertJsonPath('errors.discount_value.0', 'Corner Kiosk is a retail customer and pays the company price.');

        // The price is the company's; the discount is kept on its own.
        $sale = Sale::withoutGlobalScope('business')->with('items')->latest('id')->firstOrFail();
        $this->assertSame(self::CRATE, (int) $sale->items->first()->unit_price);
        $this->assertSame(1360000, (int) $sale->discount);
    }

    public function test_the_company_price_cannot_be_changed_at_the_till(): void
    {
        $this->assertFalse(app(Settings::class)->get($this->owner->business_id, 'price_override'));
        $this->signedIn($this->owner)->postJson('/sales', ['token' => 'p', 'expected_total' => 1, 'method' => 'Cash',
            'items' => [['type' => 'product', 'id' => $this->malt->id, 'qty' => '1', 'price' => '350']]])->assertForbidden();
    }

    public function test_a_step_may_not_pass_the_highest_discount_and_only_the_owner_sets_them(): void
    {
        $save = fn (array $tiers, ?User $by = null) => $this->signedIn($by ?? $this->owner)
            ->put('/settings/discount_limits', ['wholesale_max' => '3.2', 'tiers' => $tiers]);

        $save([['from' => '10', 'percent' => '5']])->assertSessionHasErrors('tiers.0.percent');
        $save([['from' => '10', 'percent' => '']])->assertSessionHasErrors('tiers.0.percent');
        $save([['from' => '10', 'percent' => '1']], $this->addMember($this->owner, 'Manager'))->assertForbidden();
        $this->assertSame([], app(WholesaleDiscount::class)->get($this->owner->business_id)['tiers']);

        $this->steps();
        $this->signedIn($this->owner)->get('/settings/discount_limits')->assertOk()->assertSee('Highest discount allowed');
        $this->signedIn($this->cashier)->get('/sales/create')->assertOk()->assertSee('"wholesale":[{"from":10', false);
    }

    public function test_discounts_are_totalled_for_month_end(): void
    {
        $this->steps();
        $this->sell(10, '1.5', $this->buyer('Mama Nkechi'))->assertCreated();
        $this->sell(50, '3.2')->assertCreated();
        $this->sell(1, '0')->assertCreated();

        $stats = $this->signedIn($this->owner)->get('/dashboard')->assertSee('Discounts given')->viewData('stats');
        $this->assertSame(127500 + 1360000, $stats['sales']['month']['discount']);

        $cards = $this->signedIn($this->owner)->get('/reports/discounts')->assertOk()->assertSee('Mama Nkechi')->viewData('cards');
        $this->assertSame(1487500, $cards[0]['value']);
        $this->assertSame(2, $cards[1]['value']);
        $this->signedIn($this->owner)->get('/reports/discounts/excel')->assertOk();
        $this->signedIn($this->owner)->get('/reports/discounts/pdf')->assertOk();
    }

    public function test_a_pre_sold_invoice_carries_the_discount(): void
    {
        $this->steps();
        $shop = $this->buyer('Mama Nkechi');
        $form = ['token' => (string) Str::uuid(), 'customer_id' => $shop->id, 'order_channel' => 'Phone', 'due_date' => '2026-12-15',
            'items' => [['what' => "product:{$this->malt->id}::{$this->crate->id}", 'qty' => '10']], 'action' => 'draft'];

        $this->signedIn($this->owner)->post('/invoices', $form + ['discount_percent' => '3.2'])->assertSessionHasErrors('discount_value');
        $this->signedIn($this->owner)->post('/invoices', $form + ['discount_percent' => '1.5'])->assertSessionHasNoErrors();
        $invoice = Invoice::withoutGlobalScope('business')->latest('id')->firstOrFail();
        $this->signedIn($this->owner)->get("/invoices/{$invoice->id}")->assertOk()->assertSee('-₦1,275.00');

        $this->signedIn($this->owner)->post("/invoices/{$invoice->id}/issue")->assertSessionHasNoErrors();
        $this->assertSame(127500, (int) $invoice->fresh()->sale->discount);
        $this->signedIn($this->owner)->get("/invoices/{$invoice->id}/print")->assertOk()->assertSee('-₦1,275.00');
    }
}
