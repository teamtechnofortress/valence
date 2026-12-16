<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\BulkPrice;
use App\Models\CrateEntry;
use App\Models\CrateType;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Empty crates — spec Sections 14 and 23. */
class CratesTest extends TestCase
{
    private User $owner;

    private CrateType $glass;

    private Product $lager;

    private BulkPrice $crate;

    private Customer $buyer;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00', 'Africa/Lagos'));
        $this->owner = $this->registerBusiness();
        $bid = $this->owner->business_id;
        $this->glass = CrateType::create(['business_id' => $bid, 'name' => '24-bottle crate']);
        $this->lager = Product::create(['business_id' => $bid, 'name' => 'Lager 60cl', 'sku' => 'LGR', 'unit' => 'Bottle',
            'cost' => 30000, 'selling_price' => 40000, 'stock' => 2400, 'allow_bulk_sale' => true, 'crate_type_id' => $this->glass->id]);
        $this->crate = BulkPrice::create(['business_id' => $bid, 'product_id' => $this->lager->id,
            'bulk_unit' => 'Crate', 'units_per_bulk' => 24, 'price' => 900000]);
        $this->buyer = Customer::create(['business_id' => $bid, 'name' => 'Mama Nkechi', 'status' => 'active']);
    }

    private function sell(string $qty, array $line = [], ?Customer $to = null, bool $walkIn = false): Sale
    {
        $line += ['type' => 'product', 'id' => $this->lager->id, 'qty' => $qty, 'bulk_id' => $this->crate->id];
        $price = $line['bulk_id']
            ? BulkPrice::withoutGlobalScope('business')->findOrFail($line['bulk_id'])->price
            : Product::withoutGlobalScope('business')->findOrFail($line['id'])->selling_price;
        $this->signedIn($this->owner)->post('/sales', [
            'token' => (string) Str::uuid(),
            'expected_total' => intdiv($price * (int) $qty * 1075 + 500, 1000), // with 7.5% VAT
            'customer_id' => $walkIn ? null : ($to ?? $this->buyer)->id,
            'method' => 'Cash',
            'items' => [$line],
        ])->assertSessionHasNoErrors();

        return Sale::withoutGlobalScope('business')->latest('id')->firstOrFail();
    }

    private function giveBack(array $over = [], ?User $by = null): TestResponse
    {
        return $this->signedIn($by ?? $this->owner)->from('/crates/return')->post('/crates/return', array_merge([
            'token' => (string) Str::uuid(),
            'customer_id' => $this->buyer->id,
            'crate_type_id' => $this->glass->id,
            'returned' => '0',
            'damaged' => '0',
            'entry_date' => '2026-12-10',
        ], $over));
    }

    private function owes(?Customer $customer = null): int
    {
        return (int) CrateEntry::withoutGlobalScope('business')->where('customer_id', ($customer ?? $this->buyer)->id)
            ->selectRaw('SUM(crates_out) - SUM(crates_returned) - SUM(crates_damaged) AS b')->value('b');
    }

    private function returnDrinks(Sale $sale, string $qty, string $reason = 'customer_cancelled'): void
    {
        $item = $sale->items()->withoutGlobalScopes()->first();
        $this->signedIn($this->owner)->post('/sales/returns', [
            'sale' => $sale->id, 'token' => (string) Str::uuid(), 'qty' => [$item->id => $qty],
            'reason' => $reason, 'method' => 'Cash', 'confirm' => '1',
        ])->assertSessionHasNoErrors();
    }

    private function text(string $url, ?User $by = null): string
    {
        $page = $this->signedIn($by ?? $this->owner)->get($url)->assertOk()->getContent();

        // A space between table cells, so a row reads as its figures.
        return preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace('</td>', ' </td>', $page))));
    }

    private function money(Sale $sale): array
    {
        return Sale::withoutGlobalScope('business')->findOrFail($sale->id)->only(['total', 'amount_paid', 'returned_total', 'status']);
    }

    private function stock(): float
    {
        return (float) Product::withoutGlobalScope('business')->findOrFail($this->lager->id)->stock;
    }

    public function test_ten_sold_six_returned_one_damaged_leaves_three(): void
    {
        $sale = $this->sell('10');
        $this->assertSame(10, $this->owes());
        $this->assertSame(2160.0, $this->stock());
        $before = $this->money($sale);

        $this->giveBack(['returned' => '6'])->assertSessionHasNoErrors()->assertRedirect('/crates');
        $this->assertSame(4, $this->owes());

        $this->giveBack(['damaged' => '1', 'note' => 'Broken slats'])->assertSessionHasNoErrors();
        $this->assertSame(3, $this->owes());

        // Crate returns change no sale total and no drink stock.
        $this->assertSame($before, $this->money($sale));
        $this->assertSame(2160.0, $this->stock());

        $this->flushSession();
        $this->assertStringContainsString('Mama Nkechi 24-bottle crate 10 6 1 3', $this->text('/crates'));
        $this->assertStringContainsString('24-bottle crate 10 6 1 3', $this->text("/customers/{$this->buyer->id}"));
        $damaged = $this->text('/damaged-stock');
        $this->assertStringContainsString('Damaged empty crates — 1 in total', $damaged);
        $this->assertStringContainsString('Broken slats', $damaged);

        $log = ActivityLog::withoutGlobalScope('business')->where('module', 'Empty Crates')->orderBy('id')->pluck('description')->all();
        $this->assertSame(['Mama Nkechi: 6 × 24-bottle crate returned. Balance 4.',
            'Mama Nkechi: 0 × 24-bottle crate returned, 1 damaged. Balance 3.'], $log);
    }

    public function test_a_balance_of_nothing_is_settled_and_the_list_filters_on_it(): void
    {
        $other = Customer::create(['business_id' => $this->owner->business_id, 'name' => 'Chidi Stores', 'status' => 'active']);
        $this->sell('2');
        $this->sell('5', [], $other);
        $this->giveBack(['returned' => '2'])->assertSessionHasNoErrors();
        $this->flushSession();

        $this->assertStringContainsString('Mama Nkechi 24-bottle crate 2 2 0 Settled', $this->text('/crates'));
        $outstanding = $this->text('/crates?status=outstanding');
        $this->assertStringContainsString('Chidi Stores', $outstanding);
        $this->assertStringNotContainsString('Mama Nkechi', $outstanding);
        $this->assertStringNotContainsString('Chidi Stores', $this->text('/crates?status=settled'));
        $this->assertStringNotContainsString('Mama Nkechi', $this->text('/crates?q=Chidi'));
        $this->assertStringContainsString('Nothing matches.', $this->text('/crates?from=2026-12-11'));
        // The date picks the rows; the figures stay whole.
        $this->assertStringContainsString('Chidi Stores 24-bottle crate 5 0 0 5', $this->text('/crates?from=2026-12-10&to=2026-12-10'));
    }

    public function test_only_whole_crates_of_returnable_drinks_sold_to_a_named_customer_are_counted(): void
    {
        $this->sell('30', ['bulk_id' => null]);          // loose bottles
        $this->sell('3', [], null, walkIn: true);        // nobody to owe them
        $bid = $this->owner->business_id;
        $pet = Product::create(['business_id' => $bid, 'name' => 'Water', 'sku' => 'H2O', 'unit' => 'Crate',
            'cost' => 100000, 'selling_price' => 150000, 'stock' => 50]);
        $this->sell('4', ['id' => $pet->id, 'bulk_id' => null]); // no crate type
        $this->assertSame(0, CrateEntry::withoutGlobalScope('business')->count());

        // A drink whose own unit is the crate.
        $pet->update(['crate_type_id' => $this->glass->id]);
        $this->sell('4', ['id' => $pet->id, 'bulk_id' => null]);
        $this->assertSame(4, $this->owes());
    }

    public function test_drinks_coming_back_take_their_crates_off_but_a_damaged_swap_does_not(): void
    {
        $sale = $this->sell('10');
        $this->returnDrinks($sale, '2');
        $this->assertSame(8, $this->owes());
        $this->assertSame(2208.0, $this->stock()); // 8 crates of 24 still out

        $this->returnDrinks($sale, '1', 'damaged');
        $this->assertSame(8, $this->owes());

        $this->returnDrinks($sale, '8');
        $this->assertSame(0, $this->owes());
        $this->assertStringContainsString('Came back with returned drinks', $this->text("/customers/{$this->buyer->id}"));
    }

    public function test_a_refunded_sale_and_a_cancelled_invoice_take_their_crates_off(): void
    {
        $sale = $this->sell('6');
        $this->signedIn($this->owner)->post("/sales/{$sale->id}/refund", ['method' => 'Cash', 'reason' => 'x', 'confirm' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(0, $this->owes());

        $this->signedIn($this->owner)->post('/invoices', [
            'token' => (string) Str::uuid(), 'customer_id' => $this->buyer->id, 'order_channel' => 'Phone',
            'due_date' => '2026-12-10', 'delivery_address' => '4 Allen Avenue',
            'items' => [['what' => "product:{$this->lager->id}::{$this->crate->id}", 'qty' => '7']],
        ])->assertSessionHasNoErrors();
        $invoice = $this->invoiceOnCredit(Invoice::withoutGlobalScope('business')->latest('id')->firstOrFail(), $this->owner);
        $this->assertSame(7, $this->owes());

        // The balance is printed on the invoice and the delivery note.
        $note = $invoice->deliveryNote()->withoutGlobalScopes()->first();
        $line = 'Empty crates held by this salesman: 7 × 24-bottle crate';
        foreach (["/invoices/{$invoice->id}", "/invoices/{$invoice->id}/print", "/delivery-notes/{$note->id}", "/delivery-notes/{$note->id}/print"] as $url) {
            $this->flushSession();
            $this->assertStringContainsString($line, $this->text($url), $url);
        }

        $this->signedIn($this->owner)->post("/invoices/{$invoice->id}/cancel", ['confirm' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(0, $this->owes());
        $this->assertStringNotContainsString('Empty crates held', $this->text("/invoices/{$invoice->id}/print"));
    }

    public function test_drinks_returned_after_the_empties_leave_us_owing_crates(): void
    {
        $sale = $this->sell('3');
        $this->giveBack(['returned' => '3'])->assertSessionHasNoErrors();
        $this->returnDrinks($sale, '1');

        $this->assertSame(-1, $this->owes());
        $this->flushSession();
        $this->assertStringContainsString('1 extra with us', $this->text('/crates?status=outstanding'));
    }

    public function test_a_return_cannot_take_more_than_is_owed_and_counts_once(): void
    {
        $this->sell('5');

        $this->giveBack(['returned' => '6'])->assertSessionHasErrors(['returned' => 'Mama Nkechi has only 5 × 24-bottle crate to give back.']);
        $this->giveBack(['returned' => '4', 'damaged' => '2'])->assertSessionHasErrors('returned');
        $this->giveBack()->assertSessionHasErrors('returned');
        $this->giveBack(['returned' => '1.5'])->assertSessionHasErrors('returned');
        $this->giveBack(['returned' => '-1'])->assertSessionHasErrors('returned');
        $this->giveBack(['returned' => '1', 'entry_date' => '2026-12-11'])->assertSessionHasErrors('entry_date');
        $this->assertSame(5, $this->owes());

        $token = (string) Str::uuid();
        $this->giveBack(['token' => $token, 'returned' => '2'])->assertSessionHasNoErrors();
        $this->giveBack(['token' => $token, 'returned' => '2'])->assertSessionHasNoErrors();
        $this->assertSame(3, $this->owes());
    }

    public function test_only_the_owner_can_delete_a_crate_return_and_never_one_tied_to_a_sale(): void
    {
        $this->sell('10');
        $this->giveBack(['returned' => '6'])->assertSessionHasNoErrors();
        $return = CrateEntry::withoutGlobalScope('business')->whereNull('sale_id')->firstOrFail();
        $out = CrateEntry::withoutGlobalScope('business')->whereNotNull('sale_id')->firstOrFail();

        $keeper = $this->addMember($this->owner, 'Store Keeper');
        $this->signedIn($keeper)->delete("/crates/entries/{$return->id}")->assertForbidden();
        $this->assertSame(4, $this->owes());

        $this->signedIn($this->owner)->from("/customers/{$this->buyer->id}")->delete("/crates/entries/{$out->id}")->assertSessionHasErrors('entry');
        $this->assertSame(4, $this->owes());

        $this->delete("/crates/entries/{$return->id}")->assertSessionHas('success');
        $this->assertSame(10, $this->owes());
        $this->assertSame(1, ActivityLog::withoutGlobalScope('business')->where('module', 'Empty Crates')->where('action', 'delete')->count());
    }

    public function test_roles_and_businesses_are_kept_apart(): void
    {
        $this->sell('5');
        $cashier = $this->addMember($this->owner, 'Accountant');
        $keeper = $this->addMember($this->owner, 'Store Keeper');

        $this->signedIn($cashier)->get('/crates')->assertForbidden();
        $this->giveBack(['returned' => '1'], $cashier)->assertForbidden();
        $this->flushSession();
        $this->assertStringNotContainsString('Empty crates', $this->text("/customers/{$this->buyer->id}", $this->addMember($this->owner, 'Staff')));
        $this->signedIn($keeper)->get('/crates')->assertOk()->assertSee('Record a Return');
        $this->signedIn($keeper)->get('/crates/return')->assertOk();
        $this->giveBack(['returned' => '1'], $keeper)->assertSessionHasNoErrors();
        $this->assertSame(4, $this->owes());

        $stranger = $this->registerBusiness();
        $this->flushSession();
        $this->assertStringNotContainsString('Mama Nkechi', $this->text('/crates', $stranger));
        $this->giveBack(['returned' => '1'], $stranger)->assertSessionHasErrors('crate_type_id');
        $this->signedIn($stranger)->put("/settings-crates/{$this->glass->id}", ['name' => 'Mine'])->assertNotFound();
        $this->assertSame(4, $this->owes()); // only the store keeper's one came back
    }

    public function test_existing_store_keepers_get_crate_returns(): void
    {
        $role = $this->addMember($this->owner, 'Store Keeper')->role_id;
        $has = fn () => DB::table('role_permissions')->where('role_id', $role)->where('permission', 'crates.manage')->exists();
        DB::table('role_permissions')->where('role_id', $role)->where('permission', 'crates.manage')->delete();

        (require database_path('migrations/2026_12_07_000500_give_store_keepers_crate_returns.php'))->up();

        $this->assertTrue($has());
    }

    public function test_crate_types_are_set_up_in_settings_and_picked_on_the_product(): void
    {
        $this->signedIn($this->owner)->post('/settings-crates', ['name' => '12-bottle crate'])->assertSessionHasNoErrors();
        $small = CrateType::withoutGlobalScope('business')->where('name', '12-bottle crate')->firstOrFail();
        $this->assertSame(0, $small->deposit_value);
        $this->signedIn($this->owner)->post('/settings-crates', ['name' => '12-bottle crate'])->assertSessionHasErrors('name');

        // A deposit is only noted: the drink total does not move.
        $without = $this->sell('1')->total;
        $this->signedIn($this->owner)->put("/settings-crates/{$this->glass->id}", ['name' => '24-bottle crate', 'deposit' => '1500'])->assertSessionHasNoErrors();
        $this->assertSame(150000, CrateType::withoutGlobalScope('business')->findOrFail($this->glass->id)->deposit_value);
        $this->assertSame($without, $this->sell('1')->total);

        $this->signedIn($this->owner)->delete("/settings-crates/{$this->glass->id}");
        $this->assertNotNull(CrateType::withoutGlobalScope('business')->find($this->glass->id));
        $this->signedIn($this->owner)->delete("/settings-crates/{$small->id}");
        $this->assertNull(CrateType::withoutGlobalScope('business')->find($small->id));

        $loose = Product::create(['business_id' => $this->owner->business_id, 'name' => 'Cola RGB', 'sku' => 'RGB', 'unit' => 'Crate',
            'cost' => 100000, 'selling_price' => 150000, 'stock' => 50]);
        $this->flushSession();
        $this->assertStringContainsString('their crates are not counted: Cola RGB.', $this->text('/settings/crates'));
        $this->signedIn($this->owner)->put("/products/{$loose->id}", ['name' => 'Cola RGB', 'unit' => 'Crate', 'status' => 'active',
            'cost' => '1000', 'selling_price' => '1500', 'stock' => '50', 'crate_type_id' => $this->glass->id])->assertSessionHasNoErrors();
        $this->assertSame($this->glass->id, (int) Product::withoutGlobalScope('business')->findOrFail($loose->id)->crate_type_id);

        $this->signedIn($this->addMember($this->owner, 'Accountant'))->post('/settings-crates', ['name' => 'Sneaky'])->assertForbidden();
    }
}
