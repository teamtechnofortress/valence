<?php

namespace Tests\Feature;

use App\Models\BulkPrice;
use App\Models\Credit;
use App\Models\Customer;
use App\Models\DeliveryNote;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Services\Settings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Invoices and Delivery Notes — spec Sections 8, 21 and 23. */
class InvoicesTest extends TestCase
{
    /** Two crates at ₦8,500.00 with 7.5% VAT. */
    private const TOTAL = 1827500;

    private User $owner;

    private Product $malt;

    private BulkPrice $crate;

    private Customer $buyer;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00', 'Africa/Lagos'));
        $this->owner = $this->registerBusiness();
        $this->malt = Product::create(['business_id' => $this->owner->business_id, 'name' => 'Malt 33cl', 'sku' => 'MALT',
            'cost' => 30000, 'selling_price' => 40000, 'stock' => 240, 'allow_bulk_sale' => true]);
        $this->crate = BulkPrice::create(['business_id' => $this->owner->business_id, 'product_id' => $this->malt->id,
            'bulk_unit' => 'Crate', 'units_per_bulk' => 24, 'price' => 850000]);
        $this->buyer = Customer::create(['business_id' => $this->owner->business_id, 'name' => 'Mama Nkechi', 'status' => 'active',
            'phone' => '+2348031234567', 'address' => '4 Allen Avenue']);
    }

    private function form(array $over = []): array
    {
        return array_merge([
            'token' => (string) Str::uuid(),
            'customer_id' => $this->buyer->id,
            'items' => [['what' => "product:{$this->malt->id}::{$this->crate->id}", 'qty' => '2'], ['what' => '', 'qty' => '']],
            'order_channel' => 'WhatsApp',
            'due_date' => '2026-12-10',
            'delivery_address' => '4 Allen Avenue',
            'terms' => 'Payment on delivery',
        ], $over);
    }

    private function send(array $over = [], ?User $by = null): TestResponse
    {
        return $this->signedIn($by ?? $this->owner)->from('/invoices/create')->post('/invoices', $this->form($over));
    }

    private function invoice(array $over = []): Invoice
    {
        $this->send($over)->assertSessionHasNoErrors()->assertRedirect();

        return $this->latest();
    }

    private function paidInvoice(array $over = []): Invoice
    {
        $invoice = $this->invoice($over);
        $this->post("/invoices/{$invoice->id}/paid", ['method' => 'Cash'])->assertSessionHasNoErrors();

        return $invoice->fresh();
    }

    private function creditInvoice(array $over = [], ?User $by = null): Invoice
    {
        $this->send($over, $by)->assertSessionHasNoErrors();

        return $this->invoiceOnCredit($this->latest(), $by ?? $this->owner);
    }

    private function latest(): Invoice
    {
        return Invoice::withoutGlobalScope('business')->latest('id')->firstOrFail();
    }

    private function note(Invoice $invoice): ?DeliveryNote
    {
        return DeliveryNote::withoutGlobalScope('business')->where('invoice_id', $invoice->id)->first();
    }

    private function sale(Invoice $invoice): Sale
    {
        return Sale::withoutGlobalScope('business')->findOrFail($invoice->sale_id);
    }

    private function credit(Invoice $invoice): Credit
    {
        return Credit::withoutGlobalScope('business')->where('sale_id', $invoice->sale_id)->firstOrFail();
    }

    private function stock(): float
    {
        return (float) Product::withoutGlobalScope('business')->find($this->malt->id)->stock;
    }

    private function pay(Invoice $invoice, string $amount): void
    {
        $this->signedIn($this->owner)->post('/credits/'.$this->credit($invoice)->id.'/payments',
            ['token' => (string) Str::uuid(), 'amount' => $amount, 'method' => 'Cash'])->assertSessionHasNoErrors();
    }

    private function wording(Invoice $invoice): string
    {
        $invoice = Invoice::withoutGlobalScope('business')->with('sale.credit')->findOrFail($invoice->id);

        return $invoice->state(Carbon::now('Africa/Lagos')->toDateString())[1];
    }

    private function stats(): array
    {
        return $this->signedIn($this->owner)->get('/invoices')->assertOk()->viewData('stats');
    }

    private function assertNothingHappened(): void
    {
        $this->assertSame(0, Invoice::withoutGlobalScope('business')->count());
        $this->assertSame(0, DeliveryNote::withoutGlobalScope('business')->count());
        $this->assertSame(0, Sale::withoutGlobalScope('business')->count());
        $this->assertSame(240.0, $this->stock());
    }

    // ---- Section 23 ----------------------------------------------------------

    public function test_paying_an_invoice_raises_a_linked_delivery_note(): void
    {
        $invoice = $this->invoice();
        $response = $this->post("/invoices/{$invoice->id}/paid", ['method' => 'Cash'])->assertSessionHasNoErrors();
        $invoice = $invoice->fresh();
        $note = $this->note($invoice);

        $this->assertSame('INV-20261210-'.str_pad((string) $invoice->id, 5, '0', STR_PAD_LEFT), $invoice->number);
        $this->assertSame('DN-20261210-'.str_pad((string) $note->id, 5, '0', STR_PAD_LEFT), $note->number);
        $response->assertRedirect("/invoices/{$invoice->id}")
            ->assertSessionHas('success', "{$invoice->number} marked as paid. The drinks have left stock and delivery note {$note->number} was raised.");
        $this->assertSame(['Payment on delivery', '4 Allen Avenue', $this->owner->id], [$note->terms, $note->delivery_address, $note->user_id]);

        foreach (["/delivery-notes/{$note->id}", "/delivery-notes/{$note->id}/print"] as $page) {
            $this->signedIn($this->owner)->get($page)->assertOk()
                ->assertSee('LPO Number')->assertSee($invoice->number)->assertSee($note->number)->assertSee('10/12/2026')
                ->assertSee('Created By')->assertSee($this->owner->name)->assertSee('Payment on delivery')
                ->assertSee('4 Allen Avenue')->assertSee('Malt 33cl')->assertSee('Crate of 24');
        }
        $this->signedIn($this->owner)->get("/invoices/{$invoice->id}")->assertSee($note->number);
        $this->signedIn($this->owner)->get('/invoices')->assertSee($invoice->number)->assertSee('via WhatsApp');
    }

    public function test_no_address_means_collected_at_the_warehouse(): void
    {
        $note = $this->note($this->paidInvoice(['delivery_address' => '']));

        $this->signedIn($this->owner)->get("/delivery-notes/{$note->id}/print")->assertSee('Collected at the warehouse');
    }

    public function test_an_older_credit_invoice_still_takes_payments(): void
    {
        $invoice = $this->creditInvoice();

        $this->assertSame(192.0, $this->stock(), '2 crates of 24');
        $this->assertSame(self::TOTAL, $this->sale($invoice)->total);
        $this->assertSame([self::TOTAL, '2026-12-10'], [$this->credit($invoice)->outstanding(), $this->credit($invoice)->due_date->toDateString()]);
        $this->assertSame('Unpaid', $this->wording($invoice));
        $this->assertSame(self::TOTAL, $this->signedIn($this->owner)->get('/credits')->viewData('cards')['owed']);

        $this->pay($invoice, '10000');
        $this->assertSame('Part paid', $this->wording($invoice));
        $this->signedIn($this->owner)->get("/invoices/{$invoice->id}")->assertSee('₦8,275.00')->assertSee('Share on WhatsApp')->assertSee('wa.me/2348031234567', false);

        $this->pay($invoice, '8275');
        $this->assertSame('Paid', $this->wording($invoice));
        $this->assertSame(['count' => 1, 'value' => self::TOTAL, 'pending' => 0, 'overdue' => 0, 'paid' => 1, 'outstanding' => 0], $this->stats());
        $this->assertSame(192.0, $this->stock(), 'paying moves no stock');
    }

    public function test_a_blocked_customer_gets_no_invoice(): void
    {
        $this->buyer->update(['status' => 'blocked']);

        $this->send()->assertSessionHasErrors('customer_id');
        $this->assertNothingHappened();
    }

    // ---- Create --------------------------------------------------------------

    public function test_a_refused_invoice_leaves_nothing_behind(): void
    {
        $this->send(['items' => [['what' => '', 'qty' => '']]])->assertSessionHasErrors('items');
        $this->send(['customer_id' => ''])->assertSessionHasErrors('customer_id');
        $this->send(['due_date' => '2026-12-09'])->assertSessionHasErrors('due_date');
        $this->send(['order_channel' => 'Pigeon'])->assertSessionHasErrors('order_channel');

        $this->assertNothingHappened();
    }

    public function test_the_same_form_sent_twice_makes_one_invoice(): void
    {
        $this->invoice(['token' => 'one']);
        $this->invoice(['token' => 'one']);

        $this->assertSame(1, Invoice::withoutGlobalScope('business')->count());
        $this->assertSame(240.0, $this->stock());
    }

    public function test_nothing_moves_until_the_invoice_is_marked_paid(): void
    {
        $invoice = $this->invoice();

        $this->assertSame('Unpaid', $this->wording($invoice));
        $this->assertSame(240.0, $this->stock());
        $this->assertNull($this->note($invoice));
        $this->assertSame(0, Sale::withoutGlobalScope('business')->count());
        $this->assertSame(0, Credit::withoutGlobalScope('business')->count());
        $this->assertSame(['count' => 1, 'value' => 0, 'pending' => 1, 'overdue' => 0, 'paid' => 0, 'outstanding' => self::TOTAL], $this->stats());
        $this->signedIn($this->owner)->get("/invoices/{$invoice->id}")->assertOk()->assertSee('₦18,275.00')->assertSee('Mark as Paid');
        $this->signedIn($this->owner)->get("/invoices/{$invoice->id}/print")->assertOk()->assertSee('₦18,275.00')->assertDontSee('DRAFT');

        // It can still be changed, here down to one crate.
        $this->signedIn($this->owner)->get("/invoices/{$invoice->id}/edit")->assertOk()->assertSee('value="2"', false);
        $this->signedIn($this->owner)->put("/invoices/{$invoice->id}", $this->form(['items' => [['what' => "product:{$this->malt->id}::{$this->crate->id}", 'qty' => '1']]]))
            ->assertSessionHasNoErrors();

        // The price agreed on the invoice stands even if the price list moves before the money arrives.
        $this->crate->update(['price' => 999900]);
        $this->signedIn($this->owner)->post("/invoices/{$invoice->id}/paid", ['method' => 'Credit Sale'])->assertSessionHasErrors('method');
        $this->signedIn($this->owner)->post("/invoices/{$invoice->id}/paid", ['method' => 'Bank Transfer'])->assertSessionHasNoErrors();
        $this->signedIn($this->owner)->post("/invoices/{$invoice->id}/paid", ['method' => 'Bank Transfer'])->assertSessionHasNoErrors();

        $invoice = $this->latest();
        $sale = $this->sale($invoice);
        $this->assertSame(216.0, $this->stock(), 'taken once');
        $this->assertSame([913750, 913750], [$sale->total, $sale->moneyReceived()]);
        $this->assertSame(1, Sale::withoutGlobalScope('business')->count());
        $this->assertSame('Paid', $this->wording($invoice));
        $this->assertNotNull($this->note($invoice));
    }

    public function test_an_invoice_cannot_be_marked_paid_without_the_stock(): void
    {
        $invoice = $this->invoice(['items' => [['what' => "product:{$this->malt->id}::{$this->crate->id}", 'qty' => '11']]]);

        $this->post("/invoices/{$invoice->id}/paid", ['method' => 'Cash'])->assertSessionHasErrors('items');
        $this->assertSame(240.0, $this->stock());
        $this->assertNull($invoice->fresh()->sale_id);
    }

    public function test_a_part_payment_sends_the_drinks_and_leaves_the_balance_owing(): void
    {
        $invoice = $this->invoice();
        foreach (['', '0', '18275', 'abc'] as $amount) {
            $this->post("/invoices/{$invoice->id}/paid", ['method' => 'Cash', 'type' => 'part', 'amount' => $amount])->assertSessionHasErrors('amount');
        }
        $this->assertSame(240.0, $this->stock());

        $this->post("/invoices/{$invoice->id}/paid", ['method' => 'Cash', 'type' => 'part', 'amount' => '10,000'])->assertSessionHasNoErrors();
        $invoice = $invoice->fresh();

        $this->assertSame(192.0, $this->stock());
        $this->assertSame([1000000, 'partial'], [$this->sale($invoice)->amount_paid, $this->sale($invoice)->payment_status]);
        $this->assertSame([self::TOTAL - 1000000, '2026-12-10'], [$this->credit($invoice)->outstanding(), $this->credit($invoice)->due_date->toDateString()]);
        $this->assertSame('Part paid', $this->wording($invoice));
        $this->assertNotNull($this->note($invoice));
        $this->signedIn($this->owner)->get("/invoices/{$invoice->id}")->assertOk()->assertSee('Paid when the drinks left')->assertSee('₦8,275.00');

        $this->pay($invoice, '8275');
        $this->assertSame('Paid', $this->wording($invoice));
    }

    public function test_money_above_the_total_is_kept_as_the_customers_balance(): void
    {
        $invoice = $this->invoice();
        $this->post("/invoices/{$invoice->id}/paid", ['method' => 'Bank Transfer', 'type' => 'full', 'amount' => '100'])->assertSessionHasErrors('amount');
        $this->post("/invoices/{$invoice->id}/paid", ['method' => 'Bank Transfer', 'type' => 'full', 'amount' => '20000'])->assertSessionHasNoErrors();
        $invoice = $invoice->fresh();

        $this->assertSame(2000000 - self::TOTAL, $this->buyer->fresh()->store_credit);
        $sale = $this->sale($invoice);
        $this->assertSame([self::TOTAL, self::TOTAL, 2000000], [$sale->total, $sale->amount_paid, (int) $sale->payments()->withoutGlobalScopes()->sum('amount')]);
        $this->assertSame('Paid', $this->wording($invoice));
        $this->signedIn($this->owner)->get("/sales/{$sale->id}")->assertOk()->assertSee('Extra kept as balance');
    }

    public function test_a_one_time_customer_who_pays_part_joins_the_customer_list_once(): void
    {
        $buyer = ['customer_id' => 'new', 'buyer_name' => 'Chief Okoro', 'buyer_phone' => '0803 000 1111'];
        foreach ([1, 2] as $round) {
            $invoice = $this->invoice($buyer);
            $this->assertSame($round, Customer::withoutGlobalScope('business')->count(), 'not added before paying');
            $this->post("/invoices/{$invoice->id}/paid", ['method' => 'Cash', 'type' => 'part', 'amount' => '1000'])->assertSessionHasNoErrors();
        }

        $this->assertSame(2, Customer::withoutGlobalScope('business')->count());
        $added = Customer::withoutGlobalScope('business')->where('name', 'Chief Okoro')->firstOrFail();
        $this->assertSame($added->id, $invoice->fresh()->customer_id);
        $this->assertSame(2, Credit::withoutGlobalScope('business')->where('customer_id', $added->id)->count());
    }

    // ---- Tabs and filters ----------------------------------------------------

    public function test_tabs_stats_and_filters(): void
    {
        $late = $this->invoice(['items' => [['what' => "product:{$this->malt->id}::", 'qty' => '1']]]); // ₦430
        $paid = $this->paidInvoice(['items' => [['what' => "product:{$this->malt->id}::", 'qty' => '2']]]);
        Carbon::setTestNow(Carbon::parse('2026-12-12 09:00', 'Africa/Lagos'));
        $open = $this->invoice(['due_date' => '2026-12-20']);

        $list = fn (string $query) => $this->signedIn($this->owner)->get('/invoices?'.$query)->assertOk()->viewData('invoices')->pluck('id')->sort()->values()->all();
        $this->assertSame([$late->id, $paid->id, $open->id], $list('tab=all'));
        $this->assertSame([$open->id], $list('tab=pending'));
        $this->assertSame([$late->id], $list('tab=overdue'));
        $this->assertSame([$paid->id], $list('tab=paid'));
        $this->assertSame([$open->id], $list('from=2026-12-12'));
        $this->assertSame([$paid->id], $list('min=500&max=1000'));
        $this->assertSame([$late->id], $list('max=500'));
        $this->assertSame(['count' => 3, 'value' => 86000, 'pending' => 1, 'overdue' => 1, 'paid' => 1, 'outstanding' => 43000 + self::TOTAL], $this->stats());
        $this->assertSame([$late->id], $list('q='.$late->number));
        $this->assertSame([$late->id, $paid->id, $open->id], $list('q=nkechi'));
        $this->assertSame([], $list('q=nobody'));
        $this->signedIn($this->owner)->get('/invoices?min=abc')->assertRedirect('/invoices');
    }

    public function test_the_print_does_not_repeat_the_business_name_as_the_store_name(): void
    {
        $invoice = $this->invoice();
        $store = $this->owner->store();
        $name = $this->owner->business->name;
        $store->update(['name' => strtoupper($name)]); // the same name in capitals is not a second name

        $page = $this->signedIn($this->owner)->get("/invoices/{$invoice->id}/print")->assertOk()->getContent();
        $this->assertSame(1, substr_count(mb_strtolower($page), mb_strtolower('<h1>'.$name.'</h1>')));
        $this->assertSame(0, substr_count($page, '<div>'.strtoupper($name).'</div>'));

        $store->update(['name' => 'Rumuokoro Branch']);
        $this->get("/invoices/{$invoice->id}/print")->assertSee('<div>Rumuokoro Branch</div>', false);
    }

    public function test_invoices_and_delivery_notes_can_be_downloaded_as_pdf_for_sharing(): void
    {
        $invoice = $this->paidInvoice();
        $note = $this->note($invoice);

        foreach (["/invoices/{$invoice->id}/print?pdf=1", "/delivery-notes/{$note->id}/print?pdf=1"] as $url) {
            $res = $this->signedIn($this->owner)->get($url)->assertOk();
            $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
            $this->assertStringStartsWith('%PDF', $res->getContent());
        }

        // The share button asks for that PDF, and another business cannot get it.
        $this->get("/invoices/{$invoice->id}")->assertSee('?pdf=1', false)->assertSee('Share on WhatsApp');
        $this->signedIn($this->registerBusiness())->get("/invoices/{$invoice->id}/print?pdf=1")->assertNotFound();
    }

    public function test_print_shows_the_payment_instructions_and_totals(): void
    {
        app(Settings::class)->set($this->owner->business_id, 'payment_instructions', 'GTBank 0123456789');
        $invoice = $this->creditInvoice();

        $this->signedIn($this->owner)->get("/invoices/{$invoice->id}/print")->assertOk()
            ->assertSee('GTBank 0123456789')->assertSee('₦18,275.00')->assertSee('Balance due')->assertSee('Print / Save as PDF');
        $this->signedIn($this->owner)->get("/invoices/{$invoice->id}")->assertSee('wa.me/2348031234567', false);
        $this->signedIn($this->owner)->get("/sales/{$invoice->sale_id}")->assertSee($invoice->number);
    }

    // ---- Edit, cancel, delete ------------------------------------------------

    public function test_an_issued_invoice_only_changes_what_moves_nothing(): void
    {
        $invoice = $this->creditInvoice();
        $this->signedIn($this->owner)->put("/invoices/{$invoice->id}", ['order_channel' => 'Phone', 'due_date' => '2026-12-25',
            'notes' => 'Call first', 'items' => [['what' => "product:{$this->malt->id}::", 'qty' => '99']]])->assertSessionHasNoErrors();

        $this->assertSame(['Phone', 'Call first'], [$invoice->fresh()->order_channel, $invoice->fresh()->notes]);
        $this->assertSame('2026-12-25', $this->credit($invoice)->due_date->toDateString());
        $this->assertSame(192.0, $this->stock());
        $this->assertSame(self::TOTAL, $this->sale($invoice)->total);
    }

    public function test_cancelling_an_unpaid_invoice_restores_stock_and_clears_the_debt(): void
    {
        $invoice = $this->creditInvoice();
        $this->signedIn($this->owner)->delete("/invoices/{$invoice->id}")->assertSessionHasErrors('invoice');
        $this->signedIn($this->owner)->post("/invoices/{$invoice->id}/cancel")->assertSessionHasErrors('confirm');

        $this->signedIn($this->owner)->post("/invoices/{$invoice->id}/cancel", ['confirm' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(240.0, $this->stock());
        $this->assertSame(0, $this->credit($invoice)->outstanding());
        $this->assertSame('Cancelled', $this->wording($invoice));
        $this->assertSame(0, $this->stats()['value']);
        $this->signedIn($this->owner)->get('/delivery-notes/'.$this->note($invoice)->id.'/print')->assertSee('DO NOT DELIVER');

        $this->signedIn($this->owner)->delete("/invoices/{$invoice->id}")->assertSessionHasNoErrors();
        $this->assertSoftDeleted($invoice);
        $this->assertNull($this->note($invoice));
        $this->assertSame(1, Sale::withoutGlobalScope('business')->count(), 'the record of the sale stays');
    }

    public function test_an_invoice_with_money_on_it_cannot_be_cancelled(): void
    {
        $invoice = $this->creditInvoice();
        $this->pay($invoice, '100');

        $this->signedIn($this->owner)->post("/invoices/{$invoice->id}/cancel", ['confirm' => '1'])->assertSessionHasErrors('invoice');
        $this->signedIn($this->owner)->delete("/invoices/{$invoice->id}")->assertSessionHasErrors('invoice');
        $this->assertSame(192.0, $this->stock());
        $this->assertSame('Part paid', $this->wording($invoice));
    }

    public function test_there_is_only_ever_one_live_delivery_note(): void
    {
        $invoice = $this->paidInvoice();
        $first = $this->note($invoice);
        $this->signedIn($this->owner)->post("/invoices/{$invoice->id}/delivery-note");
        $this->assertSame(1, DeliveryNote::withoutGlobalScope('business')->count());

        $this->signedIn($this->owner)->put("/delivery-notes/{$first->id}", ['delivery_address' => '9 New Road', 'terms' => 'Paid'])->assertSessionHasNoErrors();
        $this->assertSame('9 New Road', $first->fresh()->delivery_address);

        $this->signedIn($this->owner)->delete("/delivery-notes/{$first->id}");
        $this->assertNull($this->note($invoice));
        $this->signedIn($this->owner)->post("/invoices/{$invoice->id}/delivery-note")->assertSessionHasNoErrors();
        $this->assertNotSame($first->number, $this->note($invoice)->number);
    }

    public function test_delivery_notes_can_be_switched_off(): void
    {
        app(Settings::class)->set($this->owner->business_id, 'delivery_note', false);
        $invoice = $this->invoice();

        $this->assertNull($this->note($invoice));
    }

    // ---- Guards --------------------------------------------------------------

    public function test_roles_and_tenancy_are_enforced_on_the_server(): void
    {
        $invoice = $this->creditInvoice();
        $note = $this->note($invoice);

        foreach (['Accountant', 'Store Keeper'] as $role) {
            $user = $this->addMember($this->owner, $role);
            $this->signedIn($user)->get('/invoices')->assertForbidden();
            $this->send([], $user)->assertForbidden();
        }
        $staff = $this->addMember($this->owner, 'Staff');
        $this->signedIn($staff)->get("/invoices/{$invoice->id}")->assertOk()->assertDontSee('Cancel Invoice')->assertDontSee('Record Payment');
        $this->signedIn($staff)->delete("/delivery-notes/{$note->id}")->assertForbidden();

        // The manager raises and cancels, as the owner does.
        $manager = $this->addMember($this->owner, 'Manager');
        $this->creditInvoice([], $manager);
        $this->assertSame(144.0, $this->stock());
        $this->signedIn($this->addMember($this->owner, 'Staff'))->post("/invoices/{$this->latest()->id}/cancel", ['confirm' => '1'])->assertForbidden();
        $this->signedIn($manager)->post("/invoices/{$this->latest()->id}/cancel", ['confirm' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(192.0, $this->stock());

        $other = $this->registerBusiness();
        foreach (["/invoices/{$invoice->id}", "/invoices/{$invoice->id}/print", "/delivery-notes/{$note->id}", "/delivery-notes/{$note->id}/print"] as $page) {
            $this->signedIn($other)->get($page)->assertNotFound();
        }
        $this->signedIn($other)->delete("/invoices/{$invoice->id}")->assertNotFound();
        $this->send([], $other)->assertSessionHasErrors(); // neither the customer nor the product is theirs
        $this->assertSame(192.0, $this->stock());
        $this->assertSame(0, $this->signedIn($other)->get('/invoices')->viewData('stats')['count']);
    }

    public function test_payment_accounts_are_saved_and_shown_on_invoices(): void
    {
        $invoice = $this->creditInvoice();
        $rows = [
            ['name' => 'Valence Drinks', 'number' => '81 2345 6789', 'bank' => 'Moniepoint MFB'],
            ['name' => 'Valence Two', 'number' => '9012345678', 'bank' => 'Moniepoint MFB'],
            ['name' => '', 'number' => '', 'bank' => ''],
        ];

        $this->signedIn($this->owner)->get('/invoices')->assertSee('Payment Accounts');
        $this->signedIn($this->owner)->get('/invoices/create')->assertSee('Add Payment Accounts');
        $this->signedIn($this->owner)->get('/invoices/payment-accounts')->assertOk()->assertSee('Moniepoint - Valence 5')->assertSee('Moniepoint - Valence 6')->assertSee('UBA POS')->assertDontSee('Moniepoint - Valence 3');
        $this->signedIn($this->owner)->put('/invoices/payment-accounts', ['accounts' => $rows])->assertSessionHasNoErrors();

        $this->signedIn($this->owner)->get('/invoices/create')->assertSee('Moniepoint - Valence 2 · 9012345678');

        foreach (["/invoices/{$invoice->id}", "/invoices/{$invoice->id}/print"] as $page) {
            $this->signedIn($this->owner)->get($page)->assertSee('8123456789')->assertSee('9012345678')->assertSee('Valence Drinks');
        }

        // One account chosen for an invoice that is already issued.
        $this->signedIn($this->owner)->put("/invoices/{$invoice->id}", ['order_channel' => 'Phone', 'due_date' => '2026-12-10', 'pay_to' => 'Moniepoint - Valence 2'])
            ->assertSessionHasNoErrors();
        $this->signedIn($this->owner)->get("/invoices/{$invoice->id}/print")->assertSee('9012345678')->assertDontSee('8123456789');

        $chosen = $this->invoice(['pay_to' => 'Moniepoint - Valence 1']);
        $this->assertSame('Moniepoint - Valence 1', $chosen->pay_to);
    }

    public function test_the_company_logo_is_uploaded_and_shown_on_the_invoice(): void
    {
        $invoice = $this->invoice();
        $details = ['name' => 'Valence Drinks', 'type' => 'Wholesale', 'store_name' => 'Valence'];
        $this->signedIn($this->owner)->get("/invoices/{$invoice->id}/print")->assertDontSee('class="logo"', false);

        $png = UploadedFile::fake()->image('logo.png', 200, 200);
        $this->signedIn($this->owner)->put('/settings/business', $details + ['logo' => $png])->assertSessionHasNoErrors();
        $url = $this->owner->business->fresh()->logoUrl();
        $this->assertNotNull($url);
        $this->get("/invoices/{$invoice->id}/print")->assertSee('class="logo" src="'.$url.'"', false);
        $this->get('/settings/business')->assertSee($url);

        // Only a picture, and saving the page without a file keeps the logo.
        $this->put('/settings/business', $details + ['logo' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])->assertSessionHasErrors('logo');
        $this->put('/settings/business', $details)->assertSessionHasNoErrors();
        $this->assertSame($url, $this->owner->business->fresh()->logoUrl());

        $this->put('/settings/business', $details + ['remove_logo' => 1])->assertSessionHasNoErrors();
        $this->assertNull($this->owner->business->fresh()->logoUrl());
        $this->assertFileDoesNotExist(public_path(ltrim($url, '/')));
        $this->get("/invoices/{$invoice->id}/print")->assertDontSee('class="logo"', false);
    }

    public function test_payment_account_details_must_be_complete(): void
    {
        $this->signedIn($this->owner)->put('/invoices/payment-accounts', ['accounts' => [['name' => 'Valence', 'number' => '', 'bank' => '']]])
            ->assertSessionHasErrors('accounts.0.number');
        $this->signedIn($this->owner)->put('/invoices/payment-accounts', ['accounts' => [['name' => 'Valence', 'number' => '12345', 'bank' => 'Moniepoint']]])
            ->assertSessionHasErrors('accounts.0.number');
    }

    public function test_a_one_time_customer_is_kept_on_the_invoice_only_and_the_sale_is_paid_in_full(): void
    {
        $invoice = $this->invoice(['customer_id' => 'new', 'buyer_name' => 'Chief Okoro', 'buyer_phone' => '0803 000 1111', 'buyer_address' => '12 Pipeline Road']);

        $this->assertSame(240.0, $this->stock(), 'not paid yet');
        $this->post("/invoices/{$invoice->id}/paid", ['method' => 'Cash'])->assertSessionHasNoErrors();
        $invoice = $invoice->fresh();

        $this->assertNull($invoice->customer_id);
        $this->assertSame(['Chief Okoro', '0803 000 1111', '12 Pipeline Road'], [$invoice->buyer_name, $invoice->buyer_phone, $invoice->buyer_address]);
        $this->assertSame(1, Customer::withoutGlobalScope('business')->count(), 'no customer was created');
        $this->assertSame(0, Credit::withoutGlobalScope('business')->count(), 'nothing is owed');
        $this->assertSame(240 - 48.0, $this->stock());
        $sale = $this->sale($invoice);
        $this->assertNull($sale->customer_id);
        $this->assertSame($sale->total, $sale->moneyReceived());

        $this->get("/invoices/{$invoice->id}")->assertOk()->assertSee('Chief Okoro')->assertSee('One-time customer');
        $this->get("/invoices/{$invoice->id}/print")->assertOk()->assertSee('Chief Okoro')->assertSee('12 Pipeline Road');
        $this->get('/invoices')->assertSee('Chief Okoro')->assertSee('Paid');
        $this->get('/delivery-notes/'.$this->note($invoice)->id)->assertOk()->assertSee('Chief Okoro');
    }

    public function test_a_one_time_customer_needs_a_name_and_the_form_has_no_default_terms(): void
    {
        $this->signedIn($this->owner)->get('/invoices/create')->assertSee('Add a new customer')->assertDontSee('Payment on delivery');

        $this->send(['customer_id' => 'new', 'buyer_name' => ''])->assertSessionHasErrors('buyer_name');
        $this->assertSame(0, Invoice::withoutGlobalScope('business')->count());
    }
}
