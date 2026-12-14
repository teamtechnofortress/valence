<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\BulkPrice;
use App\Models\Credit;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Refund;
use App\Models\RegisterEntry;
use App\Models\Sale;
use App\Models\User;
use App\Services\Settings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Sales History and refunds — spec Sections 8 and 21, with the Section 23 refund lines. */
class SalesHistoryTest extends TestCase
{
    private User $owner;

    private Product $malt;

    private BulkPrice $crate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->registerBusiness();
        $this->malt = $this->product(['name' => 'Malt 33cl', 'sku' => 'MALT', 'cost' => 30000, 'selling_price' => 40000, 'stock' => 240, 'allow_bulk_sale' => true]);
        $this->crate = BulkPrice::create(['business_id' => $this->owner->business_id, 'product_id' => $this->malt->id, 'bulk_unit' => 'Crate', 'units_per_bulk' => 24, 'price' => 850000]);
    }

    private function product(array $attrs): Product
    {
        return Product::create($attrs + ['business_id' => $this->owner->business_id]);
    }

    private function customer(string $name = 'Mama Nkechi'): Customer
    {
        return Customer::create(['business_id' => $this->owner->business_id, 'name' => $name, 'status' => 'active']);
    }

    /** Sell through the real till. One bottle is ₦430 with VAT; one crate is ₦9,137.50. */
    private function sell(User $user, array $over = []): Sale
    {
        $this->signedIn($user)->postJson('/sales', array_merge([
            'token' => (string) Str::uuid(),
            'items' => [['type' => 'product', 'id' => $this->malt->id, 'qty' => '1']],
            'expected_total' => 43000,
            'method' => 'Cash',
        ], $over))->assertCreated();

        return Sale::withoutGlobalScope('business')->latest('id')->firstOrFail();
    }

    private function refund(User $user, Sale $sale, array $over = []): TestResponse
    {
        return $this->signedIn($user)->from("/sales/{$sale->id}")->post("/sales/{$sale->id}/refund", array_merge([
            'method' => 'Cash',
            'reason' => 'Customer cancelled',
            'confirm' => '1',
        ], $over));
    }

    private function stock(?Product $product = null): float
    {
        return (float) Product::withoutGlobalScope('business')->withTrashed()->find(($product ?? $this->malt)->id)->stock;
    }

    private function excelImport(User $user, string $bytes): TestResponse
    {
        return $this->signedIn($user)->from('/sales')->post('/sales/import', ['file' => UploadedFile::fake()->createWithContent('sales.xlsx', $bytes)]);
    }

    private function csvImport(User $user, string $csv): TestResponse
    {
        return $this->signedIn($user)->from('/sales')->post('/sales/import', ['file' => UploadedFile::fake()->createWithContent('sales.csv', $csv)]);
    }

    /** The download's text, one line per row. */
    private function export(User $user, string $query = ''): string
    {
        return $this->sheetText($this->exportFile($user, $query));
    }

    private function exportFile(User $user, string $query = ''): string
    {
        return $this->signedIn($user)->get('/sales/export'.$query)->assertOk()->getContent();
    }

    // ---- Refunds -------------------------------------------------------------

    public function test_a_refund_restores_stock_records_it_and_shows_in_refunded_history(): void
    {
        $sale = $this->sell($this->owner, [
            'items' => [
                ['type' => 'product', 'id' => $this->malt->id, 'qty' => '2', 'bulk_id' => $this->crate->id],
                ['type' => 'product', 'id' => $this->malt->id, 'qty' => '3'],
            ],
            'expected_total' => 1956500,
        ]);
        $this->assertSame(189.0, $this->stock()); // 240 - (2×24) - 3

        $this->get('/sales?tab=refunded')->assertOk()->assertSee('No refunds yet');

        $this->refund($this->owner, $sale)->assertRedirect("/sales/{$sale->id}")->assertSessionHas('success');

        $this->assertSame(240.0, $this->stock());
        $this->assertSame('refunded', $sale->fresh()->status);
        $refund = Refund::firstOrFail();
        $this->assertSame([1956500, 'Cash', 'Customer cancelled', $this->owner->id], [$refund->amount, $refund->method, $refund->reason, $refund->user_id]);

        $entry = RegisterEntry::where('type', 'refund')->firstOrFail();
        $this->assertSame([-1956500, 'Cash'], [$entry->amount, $entry->method]);
        $this->assertSame(0, (int) RegisterEntry::sum('amount'), 'the drawer is back where it started');

        $this->get('/sales?tab=refunded')->assertSee($sale->number)->assertSee('Customer cancelled')->assertSee('₦19,565.00');
        $this->get('/sales')->assertSee('Refunded');
        $this->get("/sales/{$sale->id}")->assertSee('Money returned')->assertDontSee('Process Refund');
        $this->get("/sales/{$sale->id}/receipt")->assertSee('REFUNDED')->assertSee('Share on WhatsApp');
        $pdf = $this->get("/sales/{$sale->id}/receipt?pdf=1")->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $log = ActivityLog::where('module', 'Sales')->where('action', 'refund')->firstOrFail();
        $this->assertStringContainsString($sale->number, $log->description);
    }

    public function test_variant_and_deleted_product_stock_comes_back(): void
    {
        $coke = $this->product(['name' => 'Coke', 'sku' => 'COKE', 'selling_price' => 40000, 'stock' => 15, 'has_variants' => true]);
        $red = ProductVariant::create(['business_id' => $this->owner->business_id, 'product_id' => $coke->id, 'color' => 'Red', 'sku' => 'COKE-R', 'selling_price' => 40000, 'stock' => 10]);
        $sale = $this->sell($this->owner, [
            'items' => [['type' => 'product', 'id' => $coke->id, 'variant_id' => $red->id, 'qty' => '4']],
            'expected_total' => 172000,
        ]);
        $this->assertSame(11.0, $this->stock($coke));
        $coke->delete();

        $this->refund($this->owner, $sale)->assertSessionHasNoErrors();

        $this->assertSame(15.0, $this->stock($coke));
        $this->assertSame(10.0, (float) $red->fresh()->stock);
    }

    public function test_a_sale_cannot_be_refunded_twice(): void
    {
        $sale = $this->sell($this->owner);
        $this->refund($this->owner, $sale)->assertSessionHasNoErrors();
        $this->refund($this->owner, $sale)->assertSessionHasErrors('sale');

        $this->assertSame(240.0, $this->stock());
        $this->assertDatabaseCount('refunds', 1);
        $this->assertSame(1, RegisterEntry::where('type', 'refund')->count());
    }

    public function test_only_the_owner_can_delete_a_sale_and_the_stock_comes_back(): void
    {
        $manager = $this->addMember($this->owner, 'Manager');
        $sale = $this->sell($manager);
        $this->assertSame(239.0, $this->stock());

        $this->signedIn($manager)->get("/sales/{$sale->id}")->assertDontSee('Delete Sale');
        $this->delete("/sales/{$sale->id}")->assertForbidden();
        $this->assertDatabaseCount('sales', 1);

        $this->signedIn($this->owner)->get("/sales/{$sale->id}")->assertSee('Delete Sale');
        $this->delete("/sales/{$sale->id}")->assertRedirect('/sales')->assertSessionHas('success');

        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('sale_items', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertSame(0, (int) RegisterEntry::sum('amount'));
        $this->assertSame(240.0, $this->stock());
        $this->assertSame(1, ActivityLog::where('module', 'Sales')->where('action', 'delete')->count());
    }

    public function test_a_refunded_sale_is_deleted_without_putting_stock_back_twice(): void
    {
        $sale = $this->sell($this->owner);
        $this->refund($this->owner, $sale);
        $this->assertSame(240.0, $this->stock());

        $this->delete("/sales/{$sale->id}")->assertRedirect('/sales');
        $this->assertSame(240.0, $this->stock());
        $this->assertDatabaseCount('refunds', 0);
    }

    public function test_a_sale_with_returns_cannot_be_deleted(): void
    {
        $sale = $this->sell($this->owner, ['items' => [['type' => 'product', 'id' => $this->malt->id, 'qty' => '2']], 'expected_total' => 86000]);
        $this->signedIn($this->owner)->post('/sales/returns', [
            'sale' => $sale->id, 'token' => (string) Str::uuid(), 'qty' => [$sale->items()->first()->id => '1'],
            'reason' => 'customer_cancelled', 'method' => 'Cash', 'confirm' => '1',
        ]);

        $this->from("/sales/{$sale->id}")->delete("/sales/{$sale->id}")->assertSessionHasErrors('sale');
        $this->assertDatabaseCount('sales', 1);
    }

    public function test_refunding_needs_the_process_refunds_permission(): void
    {
        $cashier = $this->addMember($this->owner, 'Accountant');
        $sale = $this->sell($cashier);

        $this->get("/sales/{$sale->id}")->assertOk()->assertDontSee('Process Refund');
        $this->refund($cashier, $sale)->assertForbidden();

        $this->assertSame(239.0, $this->stock());
        $this->assertDatabaseCount('refunds', 0);

        // Money has been paid, so the permission is not enough: only the owner hands it back.
        $manager = $this->addMember($this->owner, 'Manager');
        $this->signedIn($manager)->get("/sales/{$sale->id}")->assertDontSee('Process Refund');
        $this->refund($manager, $sale)->assertForbidden();
        $this->assertDatabaseCount('refunds', 0);

        $this->refund($this->owner, $sale)->assertSessionHasNoErrors();
        $this->assertSame($this->owner->id, Refund::firstOrFail()->user_id);
    }

    public function test_an_incomplete_refund_request_changes_nothing(): void
    {
        $sale = $this->sell($this->owner);

        $this->refund($this->owner, $sale, ['reason' => ''])->assertSessionHasErrors('reason');
        $this->refund($this->owner, $sale, ['confirm' => null])->assertSessionHasErrors('confirm');
        $this->refund($this->owner, $sale, ['method' => 'Bitcoin'])->assertSessionHasErrors('method');

        $this->assertSame('completed', $sale->fresh()->status);
        $this->assertSame(239.0, $this->stock());
        $this->assertDatabaseCount('refunds', 0);
    }

    public function test_refunding_a_part_paid_credit_sale_returns_what_was_paid_and_cancels_the_debt(): void
    {
        $sale = $this->sell($this->owner, ['method' => 'Credit Sale', 'customer_id' => $this->customer()->id, 'amount_paid' => '100']);

        $this->refund($this->owner, $sale)->assertSessionHasNoErrors();

        $this->assertSame(10000, Refund::firstOrFail()->amount);
        $this->assertSame(-10000, RegisterEntry::where('type', 'refund')->firstOrFail()->amount);
        $credit = Credit::firstOrFail();
        $this->assertSame(['cancelled', 0, 33000], [$credit->status, $credit->outstanding(), $credit->amount_owed]);
        $this->get("/sales/{$sale->id}")->assertSee('Cancelled by refund');
        $this->get("/sales/{$sale->id}/receipt")->assertDontSee('BALANCE OWED');
    }

    public function test_refunding_an_unpaid_credit_sale_returns_no_money(): void
    {
        $sale = $this->sell($this->owner, ['method' => 'Credit Sale', 'customer_id' => $this->customer()->id]);

        $this->refund($this->owner, $sale, ['method' => null])->assertSessionHasNoErrors();

        $refund = Refund::firstOrFail();
        $this->assertSame([0, null], [$refund->amount, $refund->method]);
        $this->assertDatabaseCount('register_entries', 0);
        $this->assertSame(240.0, $this->stock());
    }

    // ---- List, stats, filters ------------------------------------------------

    public function test_stats_count_single_units_and_leave_refunds_out(): void
    {
        $kept = $this->sell($this->owner, [
            'items' => [['type' => 'product', 'id' => $this->malt->id, 'qty' => '1', 'bulk_id' => $this->crate->id]],
            'expected_total' => 913750,
        ]);
        $gone = $this->sell($this->owner);
        $this->refund($this->owner, $gone);

        $stats = $this->get('/sales')->assertOk()->viewData('stats');

        $this->assertSame(['total' => $kept->total, 'count' => 1, 'items' => 24.0], $stats);
    }

    public function test_users_without_view_all_see_only_their_own_sales_and_no_totals(): void
    {
        $ada = $this->addMember($this->owner, 'Accountant');
        $bola = $this->addMember($this->owner, 'Accountant');
        $mine = $this->sell($ada);
        $theirs = $this->sell($bola);

        $page = $this->signedIn($ada)->get('/sales')->assertOk()->assertSee($mine->number)->assertDontSee($theirs->number);
        $this->assertNull($page->viewData('stats'));
        $this->get("/sales/{$theirs->id}")->assertForbidden();
        $this->assertStringNotContainsString($theirs->number, $this->export($ada));
        $this->signedIn($this->owner)->get('/sales')->assertSee($mine->number)->assertSee($theirs->number);
    }

    public function test_another_business_cannot_see_or_refund_a_sale(): void
    {
        $sale = $this->sell($this->owner);
        $other = $this->registerBusiness();

        $this->signedIn($other)->get('/sales')->assertDontSee($sale->number);
        $this->get("/sales/{$sale->id}")->assertNotFound();
        $this->refund($other, $sale)->assertNotFound();
        $this->assertStringNotContainsString($sale->number, $this->export($other));
        $this->assertSame(239.0, $this->stock());
    }

    public function test_filters_by_search_payment_method_date_and_amount(): void
    {
        // 23:30 UTC on 1 March is already 2 March in Lagos.
        Carbon::setTestNow('2026-03-01 23:30:00');
        $early = $this->sell($this->owner, ['customer_id' => $this->customer()->id]);
        Carbon::setTestNow('2026-03-05 10:00:00');
        $late = $this->sell($this->owner, [
            'items' => [['type' => 'product', 'id' => $this->malt->id, 'qty' => '1', 'bulk_id' => $this->crate->id]],
            'expected_total' => 913750,
            'method' => 'UBA',
        ]);

        $numbers = fn (string $query) => $this->get('/sales?'.$query)->assertOk()->viewData('sales')->pluck('number')->all();

        $this->assertSame([$late->number, $early->number], $numbers(''));
        $this->assertSame([$early->number], $numbers('q=nkechi'));
        $this->assertSame([$late->number], $numbers('q='.$late->number));
        $this->assertSame([$late->number, $early->number], $numbers('q=malt'));
        $this->assertSame([$late->number], $numbers('q=walk-in'));
        $this->assertSame([$late->number], $numbers('method=UBA'));
        $this->assertSame([$early->number], $numbers('from=2026-03-02&to=2026-03-02'));
        $this->assertSame([], $numbers('from=2026-03-01&to=2026-03-01'));
        $this->assertSame([$late->number], $numbers('min=1,000'));
        $this->assertSame([$early->number], $numbers('max=430'));

        $this->get('/sales?min=abc')->assertRedirect('/sales')->assertSessionHasErrors('min');
        $this->get('/sales?from=2026-03-05&to=2026-03-01')->assertSessionHasErrors('to');
        $this->get('/sales?q[]=x')->assertOk();

        // Refunded History dates are the refund's, not the sale's.
        Carbon::setTestNow('2026-03-09 10:00:00');
        $this->refund($this->owner, $early);
        $this->assertSame([$early->number], $numbers('tab=refunded&from=2026-03-09'));
        $this->assertSame([], $numbers('tab=refunded&to=2026-03-08'));
        Carbon::setTestNow();
    }

    // ---- CSV -----------------------------------------------------------------

    public function test_export_lists_each_line_follows_filters_and_neutralises_formulas(): void
    {
        $sale = $this->sell($this->owner, ['customer_id' => $this->customer('=HYPERLINK("x")')->id]);
        $card = $this->sell($this->owner, ['method' => 'UBA']);
        $this->refund($this->owner, $card, ['method' => 'UBA']);

        $csv = $this->export($this->owner);
        $this->assertStringContainsString('Sale Number,Date,Time,Customer', $csv);
        $this->assertStringContainsString($sale->number, $csv);
        $this->assertStringContainsString('Cash:430.00', $csv);
        $this->assertStringContainsString('=HYPERLINK("x")', $csv); // text in the file, never run as a formula
        $this->assertStringContainsString(fmt_date($sale->sold_at), $csv);

        $refunded = $this->export($this->owner, '?tab=refunded');
        $this->assertStringContainsString($card->number, $refunded);
        $this->assertStringContainsString('Customer cancelled', $refunded);
        $this->assertStringNotContainsString($sale->number, $refunded);
        $this->assertStringNotContainsString($card->number, $this->export($this->owner, '?method=Cash'));
    }

    public function test_an_exported_file_imports_as_history_without_touching_stock(): void
    {
        $this->sell($this->owner, [
            'items' => [['type' => 'product', 'id' => $this->malt->id, 'qty' => '1', 'bulk_id' => $this->crate->id], ['type' => 'product', 'id' => $this->malt->id, 'qty' => '2']],
            'expected_total' => 999750,
            'method' => 'Split Payment',
            'payments' => [['method' => 'UBA', 'amount' => '9000'], ['method' => 'Cash', 'amount' => '997.50']],
            'customer_id' => $this->customer()->id,
        ]);
        $file = $this->exportFile($this->owner);

        // The same business already has it.
        $this->excelImport($this->owner, $file)->assertSessionHasErrors('file');
        $this->assertSame(1, Sale::count());

        $other = $this->registerBusiness();
        $this->excelImport($other, $file)->assertSessionHasNoErrors()->assertSessionHas('success');

        $copy = Sale::withoutGlobalScope('business')->where('business_id', $other->business_id)->firstOrFail();
        $this->assertSame(['import', 999750, 69750, 'paid'], [$copy->source, $copy->total, $copy->tax, $copy->payment_status]);
        $this->assertStringStartsWith('SALE-IMP-', $copy->number);
        $this->assertSame(2, $copy->items()->withoutGlobalScope('business')->count());
        $this->assertSame(999750, (int) $copy->payments()->withoutGlobalScope('business')->sum('amount'));
        $this->assertSame(214.0, $this->stock(), 'only the original sale moved stock');
        $this->assertSame(2, RegisterEntry::withoutGlobalScope('business')->count(), 'no register entries for the import');
    }

    public function test_imported_sales_cannot_be_refunded(): void
    {
        $this->csvImport($this->owner, "Sale Number,Date,Item,SKU,Quantity,Unit Price,Payments\nOLD-1,15/01/2026,Malt 33cl,MALT,2,400,Cash\n")
            ->assertSessionHasNoErrors();
        $sale = Sale::firstOrFail();
        $this->assertSame([80000, $this->malt->id], [$sale->total, $sale->items->first()->product_id]);
        $this->assertSame('15/01/2026', fmt_date($sale->sold_at));

        $this->get("/sales/{$sale->id}")->assertSee('cannot be refunded')->assertDontSee('Process Refund');
        $this->refund($this->owner, $sale)->assertSessionHasErrors('sale');
        $this->assertSame(240.0, $this->stock());
        $this->assertSame('completed', $sale->fresh()->status);
    }

    public function test_one_bad_row_rejects_the_whole_file_with_row_numbers(): void
    {
        $this->csvImport($this->owner, implode("\n", [
            'Sale Number,Date,Item,Quantity,Unit Price,Total,Payments',
            'A1,2026-01-15,Good,1,400,400,Cash',
            'A2,31/02/2026,Bad date,1,400,400,Cash',
            'A3,2027-01-01,Future,1,400,400,Cash',
            'A4,2026-01-15,Bad qty,two,400,400,Cash',
            'A5,2026-01-15,Short paid,1,400,400,Cash:100',
            'A6,2026-01-15,Wrong total,1,400,900,Cash',
            'A7,2026-01-15,No method,1,400,400,',
        ]))->assertSessionHasErrors('file');

        $messages = implode(' ', session('errors')->get('file'));
        foreach (['Row 3: Date', 'Row 4: A sale cannot be dated in the future', 'Row 5: Quantity', 'Row 6: Payments do not add up', 'Row 7: Total does not match', 'Row 8: Payments is empty'] as $expected) {
            $this->assertStringContainsString($expected, $messages);
        }
        $this->assertDatabaseCount('sales', 0);

        $this->csvImport($this->owner, "Item,Quantity\nMalt,1\n")->assertSessionHasErrors('file');
        $this->csvImport($this->owner, "Sale Number,Date,Item,Quantity,Unit Price,Payments\n")->assertSessionHasErrors('file');
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_oversized_numbers_and_excel_encoding_are_handled(): void
    {
        $this->signedIn($this->owner)->get('/sales?min=99999999999999999999')->assertRedirect('/sales')->assertSessionHasErrors('min');

        $head = "Sale Number,Date,Item,Quantity,Unit Price,Payments\n";
        $this->csvImport($this->owner, $head."H1,2026-01-15,X,9999999,999999999999,Cash\n")->assertSessionHasErrors('file');
        $this->assertDatabaseCount('sales', 0);

        // "Café" as Excel on Windows writes it (one byte for é).
        $this->csvImport($this->owner, $head."L1,2026-01-15,Caf\xe9,1,400,Cash\n")->assertSessionHasNoErrors();
        $this->assertSame('Café', Sale::firstOrFail()->items->first()->name);
    }

    public function test_importing_needs_both_edit_and_backdate_permissions(): void
    {
        $csv = "Sale Number,Date,Item,Quantity,Unit Price,Payments\nOLD-1,2026-01-15,Malt,1,400,Cash\n";
        $cashier = $this->addMember($this->owner, 'Accountant');
        $this->csvImport($cashier, $csv)->assertForbidden();
        $this->get('/sales')->assertDontSee('Import CSV');
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_no_register_entry_when_the_cash_register_is_switched_off(): void
    {
        app(Settings::class)->set($this->owner->business_id, 'cash_register', false);
        $sale = $this->sell($this->owner);

        $this->refund($this->owner, $sale)->assertSessionHasNoErrors();

        $this->assertDatabaseCount('register_entries', 0);
        $this->assertSame(240.0, $this->stock());
    }
}
