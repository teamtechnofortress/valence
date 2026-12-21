<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\ApiToken;
use App\Models\BulkPrice;
use App\Models\Credit;
use App\Models\Customer;
use App\Models\HeldLoad;
use App\Models\Product;
use App\Models\RegisterEntry;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\SaleReturnItem;
use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Returns & Cancellations — spec Sections 8, 21 and 23, with the client's rules. */
class ReturnsTest extends TestCase
{
    /** One crate with 7.5% VAT: ₦8,500.00 + ₦637.50. */
    private const CRATE = 913750;

    private User $owner;

    private User $keeper;

    private Product $malt;

    private BulkPrice $crate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->registerBusiness();
        $this->keeper = $this->addMember($this->owner, 'Store Keeper');
        $this->malt = Product::create(['business_id' => $this->owner->business_id, 'name' => 'Malt 33cl', 'sku' => 'MALT',
            'cost' => 30000, 'selling_price' => 40000, 'stock' => 480, 'allow_bulk_sale' => true]);
        $this->crate = BulkPrice::create(['business_id' => $this->owner->business_id, 'product_id' => $this->malt->id,
            'bulk_unit' => 'Crate', 'units_per_bulk' => 24, 'price' => 850000]);
    }

    private function buyer(string $name = 'Mama Nkechi', string $type = 'customer'): Customer
    {
        return Customer::create(['business_id' => $this->owner->business_id, 'name' => $name, 'status' => 'active', 'type' => $type]);
    }

    private function sellCrates(int $crates, array $over = []): Sale
    {
        $this->signedIn($this->owner)->postJson('/sales', array_merge([
            'token' => (string) Str::uuid(),
            'items' => [['type' => 'product', 'id' => $this->malt->id, 'bulk_id' => $this->crate->id, 'qty' => (string) $crates]],
            'expected_total' => self::CRATE * $crates,
            'method' => 'Cash',
        ], $over))->assertCreated();

        return Sale::withoutGlobalScope('business')->with('items')->latest('id')->firstOrFail();
    }

    private function sellOnCredit(int $crates, Customer $buyer, string $deposit = '0'): Sale
    {
        return $this->sellCrates($crates, ['customer_id' => $buyer->id, 'method' => 'Credit Sale', 'amount_paid' => $deposit]);
    }

    private function giveBack(User $user, Sale $sale, string $qty, array $over = []): TestResponse
    {
        return $this->signedIn($user)->from('/sales/returns/create')->post('/sales/returns', array_merge([
            'sale' => $sale->id,
            'token' => (string) Str::uuid(),
            'qty' => [$sale->items->first()->id => $qty],
            'reason' => 'customer_cancelled',
            'method' => 'Cash',
            'confirm' => '1',
        ], $over));
    }

    private function stock(): float
    {
        return (float) Product::withoutGlobalScope('business')->find($this->malt->id)->stock;
    }

    private function revenue(): string
    {
        return $this->signedIn($this->owner)->get('/sales')->assertOk()->viewData('stats')['total'];
    }

    // ---- Section 23 ----------------------------------------------------------

    public function test_returning_2_of_10_crates_from_a_paid_order_restores_stock_reduces_the_total_and_records_the_refund(): void
    {
        $sale = $this->sellCrates(10);
        $this->assertSame(240.0, $this->stock());

        $this->giveBack($this->owner, $sale, '2', ['reason' => 'wrong_item'])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(288.0, $this->stock(), 'two crates of 24 are back');
        $sale->refresh();
        $this->assertSame(self::CRATE * 10, $sale->total, 'the original figure is kept');
        $this->assertSame(self::CRATE * 8, $sale->netTotal());
        $return = SaleReturn::firstOrFail();
        $this->assertSame([self::CRATE * 2, self::CRATE * 2, 'Cash', 'returned'], [$return->value, $return->money_back, $return->refund_method, $return->status]);
        $this->assertSame(-self::CRATE * 2, (int) RegisterEntry::where('type', 'refund')->sum('amount'));
        $this->assertSame((string) (self::CRATE * 8), $this->revenue());
        $this->assertSame(192.0, $this->get('/sales')->viewData('stats')['items']);
        $this->get('/sales?tab=refunded')->assertSee($return->number)->assertSee('Wrong item');
        $this->assertTrue(ActivityLog::withoutGlobalScope('business')->where('action', 'refund')->where('description', 'like', "%{$return->number}%")->exists());
    }

    public function test_cancelling_an_unpaid_order_leaves_stock_and_revenue_as_if_it_never_happened(): void
    {
        $before = [$this->stock(), $this->revenue()];
        $sale = $this->sellOnCredit(3, $this->buyer());

        $this->giveBack($this->keeper, $sale, '3')->assertSessionHasNoErrors();

        $this->assertSame($before, [$this->stock(), $this->revenue()]);
        $sale->refresh();
        $this->assertSame('cancelled', $sale->status);
        $this->assertSame(0, $sale->netTotal());
        $this->assertSame(0, Credit::firstOrFail()->outstanding());
        $return = SaleReturn::firstOrFail();
        $this->assertSame(['cancelled', self::CRATE * 3, 0, 0], [$return->status, $return->debt_reduced, $return->money_back, $return->store_credit]);
        $this->assertSame(0, RegisterEntry::where('type', 'refund')->count());
        $this->signedIn($this->owner)->get("/sales/{$sale->id}")->assertSee('Cancelled');
        $this->get("/sales/{$sale->id}/receipt")->assertSee('CANCELLED')->assertDontSee('BALANCE OWED');
    }

    // ---- Debt, money and store credit ---------------------------------------

    public function test_a_part_return_comes_off_the_salesmans_debt(): void
    {
        $sale = $this->sellOnCredit(10, $this->buyer('Emeka', 'salesman'));

        $this->giveBack($this->keeper, $sale, '4')->assertSessionHasNoErrors();

        $this->assertSame(self::CRATE * 6, Credit::firstOrFail()->outstanding());
        $this->assertSame(336.0, $this->stock());
        $this->assertSame('completed', $sale->fresh()->status);
        $this->signedIn($this->owner)->get("/sales/{$sale->id}")->assertSee('Salesman')->assertSee('Emeka');
    }

    public function test_a_store_keeper_cannot_return_drinks_that_are_already_paid_for(): void
    {
        $sale = $this->sellCrates(2);

        $this->giveBack($this->keeper, $sale, '1')->assertSessionHasErrors('sale');

        $this->assertSame(432.0, $this->stock());
        $this->assertDatabaseCount('sale_returns', 0);
    }

    public function test_the_owner_can_keep_the_money_as_store_credit_and_it_can_be_spent_at_the_till(): void
    {
        $buyer = $this->buyer();
        $sale = $this->sellCrates(2, ['customer_id' => $buyer->id]);

        $this->giveBack($this->owner, $sale, '1', ['method' => 'Store Credit'])->assertSessionHasNoErrors();

        $this->assertSame(self::CRATE, $buyer->fresh()->store_credit);
        $this->assertSame(0, RegisterEntry::where('type', 'refund')->count(), 'no money left the till');

        // Two crates, one covered by the credit and one paid in cash.
        $next = $this->sellCrates(2, ['customer_id' => $buyer->id, 'use_store_credit' => true, 'amount_paid' => '9137.50']);

        $this->assertSame(0, $buyer->fresh()->store_credit);
        $this->assertSame('paid', $next->payment_status);
        $this->assertSame(self::CRATE, (int) $next->payments()->where('method', 'Store Credit')->sum('amount'));
        $this->assertSame(0, RegisterEntry::where('sale_id', $next->id)->where('method', 'Store Credit')->count());
    }

    public function test_money_bought_with_store_credit_never_comes_back_as_cash(): void
    {
        $buyer = $this->buyer();
        $buyer->update(['store_credit' => self::CRATE]);
        $sale = $this->sellCrates(2, ['customer_id' => $buyer->id, 'use_store_credit' => true]);

        $this->giveBack($this->owner, $sale, '2')->assertSessionHasNoErrors();

        $return = SaleReturn::firstOrFail();
        $this->assertSame([self::CRATE, self::CRATE], [$return->money_back, $return->store_credit]);
        $this->assertSame(self::CRATE, $buyer->fresh()->store_credit);
    }

    public function test_a_whole_refund_also_gives_store_credit_back_as_credit(): void
    {
        $buyer = $this->buyer();
        $buyer->update(['store_credit' => self::CRATE]);
        $sale = $this->sellCrates(2, ['customer_id' => $buyer->id, 'use_store_credit' => true]);

        $this->signedIn($this->owner)->post("/sales/{$sale->id}/refund", ['method' => 'Cash', 'reason' => 'x', 'confirm' => '1'])->assertSessionHasNoErrors();

        $this->assertSame(self::CRATE, $buyer->fresh()->store_credit);
        $this->assertSame(self::CRATE, (int) DB::table('refunds')->value('amount'));
    }

    public function test_a_part_paid_return_above_the_debt_needs_the_owner(): void
    {
        $sale = $this->sellOnCredit(2, $this->buyer(), '9137.50'); // one crate paid, one owed

        $this->giveBack($this->keeper, $sale, '2')->assertSessionHasErrors('sale');
        $this->giveBack($this->owner, $sale, '2')->assertSessionHasNoErrors();

        $return = SaleReturn::firstOrFail();
        $this->assertSame([self::CRATE, self::CRATE, 'returned'], [$return->debt_reduced, $return->money_back, $return->status]);
        $this->assertSame(0, Credit::firstOrFail()->outstanding());
        $this->assertSame('returned', $sale->fresh()->status);
    }

    public function test_a_walk_in_customer_cannot_be_given_store_credit(): void
    {
        $sale = $this->sellCrates(1);

        $this->giveBack($this->owner, $sale, '1', ['method' => 'Store Credit'])->assertSessionHasErrors('method');
        $this->assertDatabaseCount('sale_returns', 0);
    }

    public function test_store_credit_cannot_be_spent_without_a_buyer_or_beyond_the_balance(): void
    {
        $this->signedIn($this->owner)->postJson('/sales', [
            'token' => 't1', 'items' => [['type' => 'product', 'id' => $this->malt->id, 'qty' => '1']],
            'expected_total' => 43000, 'method' => 'Cash', 'use_store_credit' => true,
        ])->assertJsonValidationErrors('customer_id');

        // A balance smaller than the sale only covers that much; the rest still has to be paid.
        $buyer = $this->buyer();
        $buyer->update(['store_credit' => 1000]);
        $this->postJson('/sales', [
            'token' => 't2', 'items' => [['type' => 'product', 'id' => $this->malt->id, 'qty' => '1']],
            'expected_total' => 43000, 'method' => 'Cash', 'use_store_credit' => true, 'customer_id' => $buyer->id, 'amount_paid' => '100',
        ])->assertJsonValidationErrors('payments');
        $this->assertSame(1000, $buyer->fresh()->store_credit);
        $this->assertDatabaseCount('sales', 0);
    }

    // ---- Damaged -------------------------------------------------------------

    public function test_damaged_drinks_are_swapped_free_and_recorded_as_damaged(): void
    {
        $sale = $this->sellCrates(10);

        $this->giveBack($this->keeper, $sale, '2', ['reason' => 'damaged'])->assertSessionHasNoErrors();

        $this->assertSame(192.0, $this->stock(), 'good replacements left the shelf; damaged ones did not go back');
        $this->assertSame(self::CRATE * 10, $sale->fresh()->netTotal());
        $return = SaleReturn::firstOrFail();
        $this->assertSame(['swapped', 0, 0], [$return->status, $return->value, $return->money_back]);
        $this->assertTrue(SaleReturnItem::firstOrFail()->damaged);
        $this->assertSame(0, RegisterEntry::where('type', 'refund')->count());
    }

    public function test_a_swap_cannot_exceed_what_was_sold_or_the_good_stock_left(): void
    {
        $sale = $this->sellCrates(10);

        $this->giveBack($this->keeper, $sale, '11', ['reason' => 'damaged'])->assertSessionHasErrors('qty');
        Product::withoutGlobalScope('business')->whereKey($this->malt->id)->update(['stock' => 10]);
        $this->giveBack($this->keeper, $sale, '1', ['reason' => 'damaged'])->assertSessionHasErrors('qty');

        $this->assertSame(10.0, $this->stock());
        $this->assertDatabaseCount('sale_returns', 0);
        $this->assertSame(0.0, (float) $sale->items->first()->fresh()->swapped_quantity);
    }

    // ---- Guards --------------------------------------------------------------

    public function test_nothing_can_be_returned_twice(): void
    {
        $sale = $this->sellOnCredit(2, $this->buyer());
        $token = (string) Str::uuid();

        $this->giveBack($this->keeper, $sale, '1', ['token' => $token])->assertSessionHasNoErrors();
        $this->giveBack($this->keeper, $sale, '1', ['token' => $token])->assertSessionHasNoErrors(); // double click
        $this->assertDatabaseCount('sale_returns', 1);

        $this->giveBack($this->keeper, $sale, '2')->assertSessionHasErrors('qty');
        $this->giveBack($this->keeper, $sale, '1')->assertSessionHasNoErrors();
        $this->giveBack($this->keeper, $sale, '1')->assertSessionHasErrors('sale'); // already cancelled
        $this->assertSame(480.0, $this->stock());
    }

    public function test_bad_input_changes_nothing(): void
    {
        $sale = $this->sellCrates(2);
        $item = $sale->items->first()->id;

        foreach (['0', '-1', 'abc', '', '1.5', '99999999999999999999'] as $qty) {
            $this->giveBack($this->owner, $sale, $qty)->assertSessionHasErrors('qty');
        }
        $this->giveBack($this->owner, $sale, '1', ['qty' => [999999 => '1']])->assertSessionHasErrors('qty');
        $this->giveBack($this->owner, $sale, '1', ['qty' => [$item => ['x']]])->assertSessionHasErrors('qty');
        $this->giveBack($this->owner, $sale, '1', ['reason' => 'bored'])->assertSessionHasErrors('reason');
        $this->giveBack($this->owner, $sale, '1', ['method' => 'Bitcoin'])->assertSessionHasErrors('method');
        $this->giveBack($this->owner, $sale, '1', ['confirm' => null])->assertSessionHasErrors('confirm');

        $this->assertDatabaseCount('sale_returns', 0);
        $this->assertSame(432.0, $this->stock());
    }

    public function test_discount_and_odd_amounts_add_up_to_exactly_the_sale_total(): void
    {
        $this->signedIn($this->owner)->postJson('/sales', [
            'token' => 'odd', 'items' => [['type' => 'product', 'id' => $this->malt->id, 'qty' => '3']],
            'discount_type' => 'amount', 'discount_value' => '0.07', 'expected_total' => 128992, 'method' => 'Cash',
        ])->assertCreated();
        $sale = Sale::with('items')->firstOrFail();

        foreach (['1', '1', '1'] as $qty) {
            $this->giveBack($this->owner, $sale, $qty)->assertSessionHasNoErrors();
        }

        $this->assertSame($sale->total, (int) SaleReturn::sum('value'));
        $this->assertSame($sale->total, (int) SaleReturn::sum('money_back'));
        $this->assertSame('returned', $sale->fresh()->status);
    }

    public function test_services_return_money_but_no_stock_and_cannot_be_damaged(): void
    {
        $service = Service::create(['business_id' => $this->owner->business_id, 'name' => 'Delivery', 'price' => 100000, 'status' => 'active']);
        $this->signedIn($this->owner)->postJson('/sales', [
            'token' => 'svc', 'items' => [['type' => 'service', 'id' => $service->id, 'qty' => '1']], 'expected_total' => 107500, 'method' => 'Cash',
        ])->assertCreated();
        $sale = Sale::with('items')->firstOrFail();

        $this->giveBack($this->owner, $sale, '1', ['reason' => 'damaged'])->assertSessionHasErrors('qty');
        $this->giveBack($this->owner, $sale, '1')->assertSessionHasNoErrors();
        $this->assertSame(480.0, $this->stock());
        $this->assertSame(107500, SaleReturn::firstOrFail()->money_back);
    }

    public function test_refunded_and_imported_sales_cannot_be_returned_and_a_returned_sale_cannot_be_refunded(): void
    {
        $refunded = $this->sellCrates(1);
        $this->signedIn($this->owner)->post("/sales/{$refunded->id}/refund", ['method' => 'Cash', 'reason' => 'x', 'confirm' => '1']);
        $this->giveBack($this->owner, $refunded, '1')->assertSessionHasErrors('sale');

        $imported = $this->sellCrates(1);
        $imported->update(['source' => 'import']);
        $this->giveBack($this->owner, $imported, '1')->assertSessionHasErrors('sale');

        $partly = $this->sellCrates(2);
        $this->giveBack($this->owner, $partly, '1')->assertSessionHasNoErrors();
        $this->signedIn($this->owner)->post("/sales/{$partly->id}/refund", ['method' => 'Cash', 'reason' => 'x', 'confirm' => '1'])
            ->assertSessionHasErrors('sale');
        $this->assertSame('completed', $partly->fresh()->status);
    }

    // ---- Screens and access --------------------------------------------------

    public function test_the_screens_walk_from_picking_a_sale_to_the_list(): void
    {
        $sale = $this->sellOnCredit(2, $this->buyer());
        $item = $sale->items->first()->id;

        $this->signedIn($this->keeper)->get('/sales/returns/create?q=Mama')->assertOk()->assertSee($sale->number);
        $this->get("/sales/returns/create?sale={$sale->id}")->assertOk()->assertSee('Malt 33cl')->assertDontSee('id="confirm-form"', false);
        $this->get("/sales/returns/create?sale={$sale->id}&preview=1&reason=customer_cancelled&qty[{$item}]=2")
            ->assertSee('id="confirm-form"', false)->assertSee('Cancel the order')->assertSee('₦18,275.00');
        $this->assertDatabaseCount('sale_returns', 0);

        $this->giveBack($this->keeper, $sale, '2');
        $return = SaleReturn::firstOrFail();
        $this->get("/sales/returns/{$return->id}")->assertOk()->assertSee('Back into stock');
        $this->get('/sales/returns')->assertSee($return->number)->assertSee($sale->number)->assertSee('Mama Nkechi');
        $this->get('/sales/returns?reason=damaged')->assertDontSee($return->number);
        $this->get('/sales/returns?status=cancelled')->assertSee($return->number);
        $this->get('/sales/returns?from=2000-01-01&to=2000-01-02')->assertDontSee($return->number);
        $this->get('/sales/returns?from=nonsense')->assertRedirect('/sales/returns');
        $this->get('/sales/returns?q[]=x&reason[]=y')->assertOk();
    }

    public function test_owner_and_store_keeper_record_returns_the_manager_only_views_and_cashiers_see_nothing(): void
    {
        $manager = $this->addMember($this->owner, 'Manager');
        $cashier = $this->addMember($this->owner, 'Accountant');
        $sale = $this->sellOnCredit(1, $this->buyer());

        $this->signedIn($manager)->get('/sales/returns')->assertOk()->assertDontSee('New Return');
        $this->get('/sales/returns/create')->assertForbidden();
        $this->giveBack($manager, $sale, '1')->assertForbidden();

        $this->signedIn($cashier)->get('/sales/returns')->assertForbidden();
        $this->giveBack($cashier, $sale, '1')->assertForbidden();

        $this->giveBack($this->keeper, $sale, '1')->assertSessionHasNoErrors();
    }

    public function test_one_business_cannot_see_or_return_anothers_sales(): void
    {
        $sale = $this->sellOnCredit(1, $this->buyer());
        $this->giveBack($this->owner, $sale, '1');
        $return = SaleReturn::firstOrFail();

        $other = $this->registerBusiness();
        $this->signedIn($other)->get("/sales/returns/{$return->id}")->assertNotFound();
        $this->get("/sales/returns/create?sale={$sale->id}")->assertNotFound();
        $this->get('/sales/returns')->assertDontSee($return->number);
    }

    public function test_the_till_can_add_a_salesman_and_records_them_as_the_debtor(): void
    {
        $id = $this->signedIn($this->owner)->postJson('/pos/customers', ['name' => 'Emeka', 'type' => 'salesman'])
            ->assertCreated()->assertJsonPath('type', 'salesman')->json('id');
        $this->postJson('/pos/customers', ['name' => 'X', 'type' => 'boss'])->assertJsonValidationErrors('type');
        $this->get('/sales/create')->assertDontSee('id="buyer-type"', false)->assertDontSee('Scan barcode', false);

        $sale = $this->sellOnCredit(1, Customer::findOrFail($id));
        $this->assertSame($id, Credit::firstOrFail()->customer_id);
        $this->signedIn($this->owner)->get("/sales/{$sale->id}/receipt")->assertSeeInOrder(['Salesman', 'Emeka']);
    }

    public function test_businesses_that_already_exist_get_the_new_access(): void
    {
        $roleId = $this->role($this->owner, 'Store Keeper')->id;
        $managerId = $this->role($this->owner, 'Manager')->id;
        DB::table('role_permissions')->where('role_id', $roleId)->where('permission', 'like', 'returns.%')->delete();
        DB::table('role_permissions')->insert(['role_id' => $managerId, 'permission' => 'returns.create']);

        (require database_path('migrations/2026_12_04_000100_give_store_keepers_returns.php'))->up();

        $this->assertSame(23, $this->role($this->owner, 'Store Keeper')->permissionCount());
        $this->assertNotContains('returns.create', $this->role($this->owner, 'Manager')->permissionKeys());
        $this->assertContains('returns.view', $this->role($this->owner, 'Manager')->permissionKeys());
    }
    // ---- Unsold drinks held for a salesman -----------------------------------

    private function hold(Sale $sale, string $qty, ?User $user = null): TestResponse
    {
        return $this->signedIn($user ?? $this->owner)->from('/sales/returns/create')->post('/sales/returns', [
            'sale' => $sale->id,
            'token' => (string) Str::uuid(),
            'action' => 'hold',
            'qty' => [$sale->items->first()->id => $qty],
            'confirm' => '1',
        ]);
    }

    private function release(HeldLoad $held, string $action, ?string $qty = null, ?User $user = null): TestResponse
    {
        return $this->signedIn($user ?? $this->owner)->from('/sales/returns/held')->post("/sales/returns/held/{$held->id}", [
            'action' => $action, 'qty' => $qty, 'token' => (string) Str::uuid(),
        ]);
    }

    public function test_holding_unsold_drinks_changes_neither_stock_nor_debt(): void
    {
        $edwin = $this->buyer('Edwin', 'salesman');
        $sale = $this->sellOnCredit(10, $edwin);
        $debt = $sale->credit()->first()->outstanding();

        $this->hold($sale, '3')->assertSessionHasNoErrors()->assertRedirect(route('sales.returns.held'));

        $this->assertSame(240 - 0.0, $this->stock(), 'nothing goes back on the shelf');
        $this->assertSame($debt, $sale->credit()->first()->outstanding(), 'the value stays on his debt');
        $this->assertSame(0, SaleReturn::count());
        $held = HeldLoad::firstOrFail();
        $this->assertSame('3', $held->remaining());
        $this->get('/sales/returns/held')->assertOk()->assertSee('Edwin')->assertSee('Malt 33cl');
    }

    public function test_only_what_is_still_with_the_salesman_can_be_held_or_returned(): void
    {
        $sale = $this->sellOnCredit(10, $this->buyer('Edwin', 'salesman'));
        $this->hold($sale, '8')->assertSessionHasNoErrors();

        $this->hold($sale, '3')->assertSessionHasErrors('qty');
        $this->giveBack($this->owner, $sale, '3')->assertSessionHasErrors('qty');
        $this->giveBack($this->owner, $sale, '2')->assertSessionHasNoErrors();
    }

    public function test_held_drinks_returned_to_stock_come_off_what_he_owes(): void
    {
        $sale = $this->sellOnCredit(10, $this->buyer('Edwin', 'salesman'));
        $debt = $sale->credit()->first()->outstanding();
        $this->hold($sale, '4');
        $held = HeldLoad::firstOrFail();

        $this->release($held, 'stock', '1')->assertSessionHasNoErrors();

        $this->assertSame(240 + 24.0, $this->stock());
        $this->assertSame($debt - self::CRATE, $sale->credit()->first()->outstanding());
        $this->assertSame('3', $held->fresh()->remaining());

        $this->release($held, 'stock')->assertSessionHasNoErrors();
        $this->assertSame(240 + 96.0, $this->stock());
        $this->assertSame($debt - self::CRATE * 4, $sale->credit()->first()->outstanding());
        $this->get('/sales/returns/held')->assertSee('Nothing is being held for anyone.');
    }

    public function test_held_drinks_that_were_already_paid_for_go_to_his_wallet(): void
    {
        $edwin = $this->buyer('Edwin', 'salesman');
        $sale = $this->sellCrates(10, ['customer_id' => $edwin->id]);
        $this->hold($sale, '2');

        $this->release(HeldLoad::firstOrFail(), 'stock')->assertSessionHasNoErrors();

        $this->assertSame(240 + 48.0, $this->stock());
        $this->assertSame(self::CRATE * 2, $edwin->fresh()->store_credit);
    }

    public function test_marking_held_drinks_sold_leaves_stock_and_debt_alone(): void
    {
        $sale = $this->sellOnCredit(10, $this->buyer('Edwin', 'salesman'));
        $debt = $sale->credit()->first()->outstanding();
        $this->hold($sale, '2');
        $held = HeldLoad::firstOrFail();

        $this->release($held, 'sold')->assertSessionHasNoErrors();

        $this->assertSame('0', $held->fresh()->remaining());
        $this->assertSame(0, SaleReturn::count());
        $this->assertSame($debt, $sale->credit()->first()->outstanding());
        $this->assertSame(240.0, $this->stock());
    }

    public function test_the_same_return_to_stock_form_sent_twice_only_counts_once(): void
    {
        $sale = $this->sellOnCredit(10, $this->buyer('Edwin', 'salesman'));
        $this->hold($sale, '4');
        $held = HeldLoad::firstOrFail();
        $token = (string) Str::uuid();

        for ($i = 0; $i < 2; $i++) {
            $this->signedIn($this->owner)->post("/sales/returns/held/{$held->id}", ['action' => 'stock', 'qty' => '1', 'token' => $token])->assertSessionHasNoErrors();
        }

        $this->assertSame(240 + 24.0, $this->stock());
        $this->assertSame('3', $held->fresh()->remaining());
    }

    public function test_the_phone_can_hold_list_and_return_unsold_drinks_to_stock(): void
    {
        $sale = $this->sellOnCredit(10, $this->buyer('Edwin', 'salesman'));
        $debt = $sale->credit()->first()->outstanding();
        $itemId = $sale->items->first()->id;
        $phone = fn (User $user) => $this->withToken(ApiToken::issue($user, 'Test phone'));
        auth()->logout();

        $phone($this->keeper)->getJson("/api/v1/returns/sales/{$sale->id}")->assertOk()->assertJsonPath('items.0.left', '10');
        $phone($this->keeper)->postJson('/api/v1/returns/hold', ['sale' => $sale->id, 'qty' => [$itemId => '4']])->assertCreated();
        $phone($this->keeper)->getJson("/api/v1/returns/sales/{$sale->id}")->assertJsonPath('items.0.left', '6');
        $phone($this->keeper)->getJson('/api/v1/returns/held')->assertOk()->assertJsonPath('data.0.customer', 'Edwin')->assertJsonPath('data.0.remaining', '4');

        $heldId = HeldLoad::firstOrFail()->id;
        $phone($this->keeper)->postJson("/api/v1/returns/held/{$heldId}", ['action' => 'stock', 'qty' => '4'])->assertOk();

        $this->assertSame(240 + 96.0, $this->stock());
        $this->assertSame($debt - self::CRATE * 4, $sale->credit()->first()->outstanding());
        $phone($this->keeper)->getJson('/api/v1/returns/held')->assertJsonCount(0, 'data');

        $manager = $this->addMember($this->owner, 'Manager');
        auth()->logout();
        $phone($manager)->postJson('/api/v1/returns/hold', ['sale' => $sale->id, 'qty' => [$itemId => '1']])->assertForbidden();
    }
}
