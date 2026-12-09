<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\DamagedStock;
use App\Models\Expense;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/** "Today" on the dashboard: the client's seven figures. */
class DashboardTodayTest extends TestCase
{
    /** One bottle at ₦400.00 with 7.5% VAT. */
    private const BOTTLE = 43000;

    private User $owner;

    private Product $malt;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00', 'Africa/Lagos'));
        $this->owner = $this->registerBusiness();
        $this->malt = Product::create(['business_id' => $this->owner->business_id, 'name' => 'Malt 33cl', 'sku' => 'MALT', 'unit' => 'Bottle',
            'cost' => 30000, 'selling_price' => 40000, 'stock' => 100]);
    }

    private function person(string $name, string $type = 'customer', ?Customer $salesman = null): Customer
    {
        return Customer::create(['business_id' => $this->owner->business_id, 'name' => $name, 'type' => $type,
            'status' => 'active', 'salesman_id' => $salesman?->id]);
    }

    private function sell(int $bottles, array $over = []): Sale
    {
        $this->signedIn($this->owner)->postJson('/sales', array_merge([
            'token' => (string) Str::uuid(),
            'items' => [['type' => 'product', 'id' => $this->malt->id, 'qty' => (string) $bottles]],
            'expected_total' => self::BOTTLE * $bottles,
            'method' => 'Cash',
        ], $over))->assertCreated();

        return Sale::withoutGlobalScope('business')->with('items')->latest('id')->firstOrFail();
    }

    private function onCredit(Customer $buyer, int $bottles): void
    {
        $this->sell($bottles, ['customer_id' => $buyer->id, 'method' => 'Credit Sale', 'amount_paid' => '0']);
    }

    private function cards(?User $user = null): array
    {
        return collect($this->signedIn($user ?? $this->owner)->get('/dashboard')->assertOk()->viewData('stats')['day'])->keyBy('key')->all();
    }

    public function test_debt_is_added_up_salesman_by_salesman(): void
    {
        $emeka = $this->person('Emeka', 'salesman');
        $this->onCredit($this->person('Mama Nkechi', salesman: $emeka), 2);
        $this->onCredit($this->person('Chidi Stores', salesman: $emeka), 3);
        $this->onCredit($emeka, 1);
        $this->onCredit($this->person('Walker'), 10);

        $owed = $this->cards()['owed'];
        $this->assertSame(self::BOTTLE * 16, $owed['value']);
        $this->assertSame(['Emeka', 'No salesman'], array_column($owed['rows'], 'name'), 'unassigned goes last');
        $this->assertSame([self::BOTTLE * 6, self::BOTTLE * 10], array_column($owed['rows'], 'value'));
        $this->assertSame('2 customers owe ₦2,150.00, own debt ₦430.00', $owed['rows'][0]['detail']);
    }

    public function test_everything_that_happened_today_is_shown_with_its_value(): void
    {
        $sale = $this->sell(10);
        $this->signedIn($this->owner)->post('/sales/returns', ['sale' => $sale->id, 'token' => (string) Str::uuid(),
            'qty' => [$sale->items->first()->id => '2'], 'reason' => 'customer_cancelled', 'method' => 'Cash', 'confirm' => '1'])
            ->assertSessionHasNoErrors();

        $nbc = Supplier::create(['business_id' => $this->owner->business_id, 'name' => 'NBC']);
        $this->signedIn($this->owner)->post('/purchases', ['token' => (string) Str::uuid(), 'supplier_id' => $nbc->id,
            'purchase_date' => '2026-12-15', 'tax_rate' => '7.5', 'payment' => 'none',
            'items' => [['what' => "{$this->malt->id}::", 'qty' => '50', 'cost' => '300']]])->assertSessionHasNoErrors();
        $purchase = Purchase::withoutGlobalScope('business')->latest('id')->firstOrFail();
        $line = PurchaseItem::withoutGlobalScope('business')->where('purchase_id', $purchase->id)->firstOrFail();
        $this->signedIn($this->owner)->post("/purchases/{$purchase->id}/return", ['token' => (string) Str::uuid(), 'reason' => 'damaged',
            'qty' => [$line->id => '4'], 'confirm' => '1'])->assertSessionHasNoErrors();

        foreach (['2026-12-15' => 'Diesel for the van', '2026-12-14' => 'Yesterday only'] as $date => $note) {
            Expense::create(['business_id' => $this->owner->business_id, 'user_id' => $this->owner->id, 'category' => Expense::CATEGORIES[0],
                'amount' => 500000, 'note' => $note, 'expense_date' => $date, 'client_token' => (string) Str::uuid()]);
        }

        $cards = $this->cards();
        $this->assertSame(['money_in', 'owed', 'returned', 'received', 'sent_back', 'spent', 'discounts', 'stock'], array_keys($cards));
        $this->assertSame(self::BOTTLE * 10, $cards['money_in']['value']);
        $this->assertSame(['Cash'], array_column($cards['money_in']['rows'], 'name'));
        $this->assertSame(self::BOTTLE * 2, $cards['returned']['value']);
        $this->assertSame(['Malt 33cl'], array_column($cards['returned']['rows'], 'name'));
        $this->assertSame(1612500, $cards['received']['value'], '50 at ₦300 plus 7.5% tax');
        $this->assertSame(129000, $cards['sent_back']['value'], '4 at ₦300 plus tax');
        $this->assertSame(500000, $cards['spent']['value']);
        $this->assertSame(['Diesel for the van'], array_column($cards['spent']['rows'], 'name'));
        // 100 - 10 sold + 2 back + 50 received - 4 sent back = 138 bottles at ₦300.00.
        $this->assertSame(138 * 30000, $cards['stock']['value']);
        $this->assertSame('138 Bottle', $cards['stock']['rows'][0]['detail']);

        $this->signedIn($this->owner)->get('/dashboard')->assertSee('Today · 15/12/2026')->assertSee('Diesel for the van');
    }

    public function test_discounts_given_today_are_listed_sale_by_sale(): void
    {
        $this->sell(10); // no discount: not listed
        $sale = $this->sell(10, ['discount_type' => 'percent', 'discount_value' => '10', 'expected_total' => 387000]);

        $card = $this->cards()['discounts'];
        $this->assertSame('Discounts given today', $card['title']);
        $this->assertSame(40000, $card['value'], '10% of the ₦4,000.00 company price');
        $this->assertSame([$sale->number], array_column($card['rows'], 'name'));
        $this->signedIn($this->owner)->get('/dashboard')->assertSee('Discounts given today')->assertSee($sale->number);

        $this->signedIn($this->owner)->post('/sales/returns', ['sale' => $sale->id, 'token' => (string) Str::uuid(),
            'qty' => [$sale->items->first()->id => '10'], 'reason' => 'customer_cancelled', 'method' => 'Cash', 'confirm' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(0, $this->cards()['discounts']['value'], 'a sale sent back takes its discount back');
    }

    public function test_damaged_drinks_sent_back_to_nbc_count_that_day_without_moving_stock_again(): void
    {
        $nbc = Supplier::create(['business_id' => $this->owner->business_id, 'name' => 'NBC']);
        $this->signedIn($this->owner)->post('/damaged-stock', ['token' => 'd1', 'what' => "{$this->malt->id}::", 'qty' => '5',
            'reason' => 'broken', 'damaged_on' => '2026-12-14', 'confirm' => '1'])->assertSessionHasNoErrors();
        $record = DamagedStock::withoutGlobalScope('business')->latest('id')->firstOrFail();
        $stock = fn () => (float) Product::withoutGlobalScope('business')->find($this->malt->id)->stock;
        $send = fn (array $over = [], ?User $by = null) => $this->signedIn($by ?? $this->owner)
            ->post('/damaged-stock/send-back', $over + ['records' => [$record->id], 'supplier_id' => $nbc->id, 'sent_back_on' => '2026-12-15']);

        $this->assertSame(0, $this->cards()['sent_back']['value']);
        $send(['sent_back_on' => '2026-12-13'])->assertSessionHasErrors('sent_back_on');
        $send(['sent_back_on' => '2026-12-16'])->assertSessionHasErrors('sent_back_on');
        $send([], $this->addMember($this->owner, 'Accountant'))->assertForbidden();
        $send(['supplier_id' => Supplier::create(['business_id' => $this->registerBusiness()->business_id, 'name' => 'Theirs'])->id])
            ->assertSessionHasErrors('supplier_id');

        $send()->assertSessionHasNoErrors();
        $send()->assertSessionHasErrors('records'); // pressing it again changes nothing
        $this->assertSame(95.0, $stock());
        $card = $this->cards()['sent_back'];
        $this->assertSame(150000, $card['value']);
        $this->assertSame(['Malt 33cl · Bottle · NBC'], array_column($card['rows'], 'name'));
        $this->signedIn($this->owner)->get('/damaged-stock?sent=yes')->assertOk()->assertSee($record->number())->assertSee('Undo');
        $this->signedIn($this->owner)->get('/damaged-stock?sent=no')->assertOk()->assertDontSee($record->number());

        $this->signedIn($this->owner)->post("/damaged-stock/{$record->id}/keep")->assertSessionHasNoErrors();
        $this->assertSame(0, $this->cards()['sent_back']['value']);
        $this->assertSame(95.0, $stock());
    }

    public function test_only_those_who_see_the_whole_team_get_it_and_never_another_business(): void
    {
        $this->onCredit($this->person('Mama Nkechi'), 2);

        $this->assertNotEmpty($this->cards($this->addMember($this->owner, 'Manager')));
        foreach (['Accountant', 'Store Keeper', 'Staff'] as $role) {
            $this->assertSame([], $this->cards($this->addMember($this->owner, $role)), $role);
        }
        $other = $this->cards($this->registerBusiness());
        $this->assertSame(0, array_sum(array_column($other, 'value')));
    }

    public function test_a_customer_is_given_a_salesman_on_their_form(): void
    {
        $emeka = $this->person('Emeka', 'salesman');
        $shop = $this->person('Mama Nkechi');
        $stranger = Customer::create(['business_id' => $this->registerBusiness()->business_id, 'name' => 'Not ours', 'type' => 'salesman', 'status' => 'active']);
        $save = fn (Customer $who, array $data) => $this->signedIn($this->owner)->put("/customers/{$who->id}", $data + ['name' => $who->name, 'type' => $who->type]);

        $save($shop, ['salesman_id' => $emeka->id])->assertSessionHasNoErrors();
        $this->assertSame($emeka->id, $shop->fresh()->salesman_id);
        $this->signedIn($this->owner)->get("/customers/{$shop->id}")->assertSee('Emeka');
        $save($shop, ['salesman_id' => $stranger->id])->assertSessionHasErrors('salesman_id');
        $save($shop, ['salesman_id' => $this->person('Just a shop')->id])->assertSessionHasErrors('salesman_id');

        // No longer a salesman: nobody stays filed under them.
        $save($emeka, ['type' => 'customer'])->assertSessionHasNoErrors();
        $this->assertNull($shop->fresh()->salesman_id);
    }
}
