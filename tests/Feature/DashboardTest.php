<?php

namespace Tests\Feature;

use App\Models\BulkPrice;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Dashboard — spec Section 6, plus the client's money received, debt and returned value. */
class DashboardTest extends TestCase
{
    /** One crate with 7.5% VAT: ₦8,500.00 + ₦637.50. Its 24 bottles cost ₦7,200.00. */
    private const CRATE = 913750;

    private User $owner;

    private Product $malt;

    private BulkPrice $crate;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00', 'Africa/Lagos'));
        $this->owner = $this->registerBusiness();
        $this->malt = Product::create(['business_id' => $this->owner->business_id, 'name' => 'Malt 33cl', 'sku' => 'MALT',
            'cost' => 30000, 'selling_price' => 40000, 'stock' => 480, 'min_stock_level' => 48, 'allow_bulk_sale' => true]);
        $this->crate = BulkPrice::create(['business_id' => $this->owner->business_id, 'product_id' => $this->malt->id,
            'bulk_unit' => 'Crate', 'units_per_bulk' => 24, 'price' => 850000]);
    }

    private function sell(int $crates, array $over = [], ?User $by = null): Sale
    {
        $this->signedIn($by ?? $this->owner)->postJson('/sales', array_merge([
            'token' => (string) Str::uuid(),
            'items' => [['type' => 'product', 'id' => $this->malt->id, 'bulk_id' => $this->crate->id, 'qty' => (string) $crates]],
            'expected_total' => self::CRATE * $crates,
            'method' => 'Cash',
        ], $over))->assertCreated();

        return Sale::withoutGlobalScope('business')->with('items')->latest('id')->firstOrFail();
    }

    private function buyer(string $name = 'Mama Nkechi'): Customer
    {
        return Customer::create(['business_id' => $this->owner->business_id, 'name' => $name, 'status' => 'active']);
    }

    private function giveBack(Sale $sale, string $qty, array $over = []): void
    {
        $this->signedIn($this->owner)->post('/sales/returns', array_merge([
            'sale' => $sale->id,
            'token' => (string) Str::uuid(),
            'qty' => [$sale->items->first()->id => $qty],
            'reason' => 'customer_cancelled',
            'method' => 'Cash',
            'confirm' => '1',
        ], $over))->assertSessionHasNoErrors()->assertRedirect();
    }

    private function stats(?User $user = null): array
    {
        return $this->signedIn($user ?? $this->owner)->get('/dashboard')->assertOk()->viewData('stats');
    }

    public function test_a_new_business_shows_zeros_and_asks_for_products(): void
    {
        $other = $this->registerBusiness();

        $this->signedIn($other)->get('/dashboard')->assertOk()
            ->assertSee('Money received from customers')->assertSee('₦0.00')
            ->assertSee('No products yet')->assertSee('No sales in the last 30 days.')
            ->assertSee('Nobody owes you anything.');
    }

    public function test_a_sale_today_updates_the_figures(): void
    {
        $this->sell(2);
        $stats = $this->stats();

        $this->assertSame(self::CRATE * 2, $stats['money']['month']['received']);
        $this->assertSame(self::CRATE * 2, $stats['money']['allTime']);
        $this->assertSame(self::CRATE * 2, $stats['sales']['today']['revenue']);
        $this->assertSame(2.0, $stats['sales']['month']['cases']);
        $this->assertSame((850000 - 720000) * 2, $stats['sales']['month']['profit'], 'tax is not profit');
        $this->assertSame(self::CRATE * 2, $stats['sales']['trend']['2026-12-15']);
        $this->assertCount(30, $stats['sales']['trend']);
        $this->assertSame(['Malt 33cl'], $stats['sales']['top']->pluck('name')->all());
        $this->assertSame(['Cash'], $stats['money']['methods']->pluck('label')->all());
        $this->assertSame(1, $stats['sales']['transactions']);
        $this->assertSame('18 Crate', $stats['stock']['list'][0]['stock']);
    }

    public function test_debt_counts_only_what_is_unpaid_and_ages_from_the_due_date(): void
    {
        $buyer = $this->buyer();
        $this->sell(2, ['customer_id' => $buyer->id, 'method' => 'Credit Sale', 'amount_paid' => '5000', 'due_date' => '2026-12-20']);

        $stats = $this->stats();
        $this->assertSame(500000, $stats['money']['month']['received']);
        $this->assertSame(self::CRATE * 2 - 500000, $stats['debt']['total']);
        $this->assertSame(0, $stats['debt']['overdue']);
        $this->assertSame(1, $stats['sales']['owing']);

        Carbon::setTestNow(Carbon::parse('2026-12-23 09:00', 'Africa/Lagos'));
        $debt = $this->stats()['debt'];
        $this->assertSame(3, $debt['list'][0]['days']);
        $this->assertSame($debt['total'], $debt['overdue']);
        $this->assertSame('Mama Nkechi', $debt['list'][0]['name']);
    }

    public function test_a_cash_return_comes_off_money_received_and_counts_as_returned(): void
    {
        $this->giveBack($this->sell(3), '1');
        $stats = $this->stats();

        $this->assertSame(self::CRATE * 2, $stats['money']['month']['received']);
        $this->assertSame(self::CRATE, $stats['money']['month']['out']);
        $this->assertSame(self::CRATE, $stats['money']['month']['returned']);
        $this->assertSame(self::CRATE * 2, $stats['money']['allTime']);
        $this->assertSame(1, $stats['money']['returnCount']);
        $this->assertSame(self::CRATE * 2, $stats['sales']['month']['revenue']);
        $this->assertSame(2.0, $stats['sales']['month']['cases']);
        $this->assertSame(130000 * 2, $stats['sales']['month']['profit']);
    }

    public function test_a_return_on_an_unpaid_order_lowers_debt_and_touches_no_money(): void
    {
        $buyer = $this->buyer();
        $sale = $this->sell(3, ['customer_id' => $buyer->id, 'method' => 'Credit Sale', 'amount_paid' => '0']);
        $this->giveBack($sale, '1');
        $stats = $this->stats();

        $this->assertSame(0, $stats['money']['month']['received']);
        $this->assertSame(self::CRATE * 2, $stats['debt']['total']);
        $this->assertSame(self::CRATE, $stats['money']['month']['returned']);
    }

    public function test_a_refunded_sale_leaves_no_money_and_counts_as_returned(): void
    {
        $sale = $this->sell(1);
        $this->signedIn($this->owner)->post("/sales/{$sale->id}/refund", ['method' => 'Cash', 'reason' => 'x', 'confirm' => '1'])
            ->assertSessionHasNoErrors();
        $stats = $this->stats();

        $this->assertSame(0, $stats['money']['month']['received']);
        $this->assertSame(self::CRATE, $stats['money']['month']['returned']);
        $this->assertSame(1, $stats['money']['refundCount']);
        $this->assertSame(0, $stats['sales']['month']['revenue']);
    }

    public function test_a_damaged_swap_is_not_returned_value_and_store_credit_is_not_new_money(): void
    {
        $buyer = $this->buyer();
        $sale = $this->sell(2, ['customer_id' => $buyer->id]);
        $this->giveBack($sale, '1', ['reason' => 'damaged']);
        $this->assertSame(0, $this->stats()['money']['month']['returned']);

        $this->giveBack($sale->fresh('items'), '1', ['method' => 'Store Credit']);
        $this->sell(1, ['customer_id' => $buyer->id, 'use_store_credit' => true, 'amount_paid' => '0']);
        $stats = $this->stats();

        $this->assertSame(self::CRATE * 2, $stats['money']['month']['received']);
        $this->assertSame(self::CRATE * 2, $stats['money']['allTime']);
        $this->assertSame(['Cash'], $stats['money']['methods']->pluck('label')->all());
    }

    public function test_this_month_is_compared_with_the_same_days_of_last_month(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-10 12:00', 'Africa/Lagos'));
        $this->sell(1);
        Carbon::setTestNow(Carbon::parse('2026-11-25 12:00', 'Africa/Lagos')); // later than the 15th: left out
        $this->sell(4);
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00', 'Africa/Lagos'));
        $this->sell(2);

        $this->signedIn($this->owner)->get('/dashboard')->assertSee('▲ 100% vs last month');
        $stats = $this->stats();
        $this->assertSame(self::CRATE, $stats['money']['last']['received']);
        $this->assertSame(self::CRATE * 2, $stats['money']['month']['received']);
        $this->assertSame(self::CRATE * 7, $stats['money']['allTime']);
        $this->assertSame(self::CRATE * 4, $stats['sales']['trend']['2026-11-25']);
    }

    public function test_low_stock_raises_the_count_and_the_banner(): void
    {
        $this->assertSame(0, $this->stats()['stock']['low']);
        $this->malt->update(['stock' => 20]);

        $this->signedIn($this->owner)->get('/dashboard')
            ->assertSee('1 product at or below the reorder level')->assertSee('Critical');
        $this->assertSame(1, $this->stats()['stock']['low']);
    }

    public function test_each_role_sees_only_what_it_may(): void
    {
        $cashier = $this->addMember($this->owner, 'Cashier');
        $this->sell(3);
        $this->sell(1, [], $cashier);

        $mine = $this->stats($cashier);
        $this->assertSame(self::CRATE, $mine['money']['month']['received']);
        $this->assertSame(self::CRATE, $mine['sales']['month']['revenue']);
        $this->assertNull($mine['debt']);
        $this->signedIn($cashier)->get('/dashboard')->assertSee('showing your own sales only')
            ->assertDontSee('Gross profit')->assertDontSee('Debtors');

        $manager = $this->addMember($this->owner, 'Manager');
        $this->assertSame(self::CRATE * 4, $this->stats($manager)['money']['month']['received']);
        $this->signedIn($manager)->get('/dashboard')->assertSee('Gross profit')->assertSee('Debtors');

        $keeper = $this->addMember($this->owner, 'Store Keeper');
        $this->assertNull($this->stats($keeper)['money']);
        $this->signedIn($keeper)->get('/dashboard')->assertSee('Inventory')
            ->assertDontSee('Money received')->assertDontSee('₦');
    }

    public function test_another_business_sees_none_of_it(): void
    {
        $this->sell(2, ['customer_id' => $this->buyer()->id, 'method' => 'Credit Sale', 'amount_paid' => '5000']);
        $stats = $this->stats($this->registerBusiness());

        $this->assertSame(0, $stats['money']['allTime']);
        $this->assertSame(0, $stats['debt']['total']);
        $this->assertSame(0, $stats['stock']['products']);
        $this->assertSame(0, $stats['sales']['transactions']);
    }
}
