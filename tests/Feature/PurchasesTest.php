<?php

namespace Tests\Feature;

use App\Mail\AuthorizationCodeMail;
use App\Models\Batch;
use App\Models\BulkPrice;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchasePayment;
use App\Models\PurchaseReturn;
use App\Models\RegisterEntry;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Purchases — spec Section 10. */
class PurchasesTest extends TestCase
{
    /** Ten crates at ₦6,000.00 with 7.5% tax. */
    private const TOTAL = 6450000;

    private User $owner;

    private Supplier $supplier;

    private Product $malt;

    private BulkPrice $crate;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00', 'Africa/Lagos'));
        $this->owner = $this->registerBusiness();
        $bid = $this->owner->business_id;
        $this->supplier = Supplier::create(['business_id' => $bid, 'name' => 'Bottling Co']);
        $this->malt = Product::create(['business_id' => $bid, 'name' => 'Malt 33cl', 'sku' => 'MALT', 'unit' => 'Bottle',
            'cost' => 25000, 'selling_price' => 40000, 'stock' => 12, 'allow_bulk_sale' => true]);
        $this->crate = BulkPrice::create(['business_id' => $bid, 'product_id' => $this->malt->id,
            'bulk_unit' => 'Crate', 'units_per_bulk' => 24, 'price' => 850000]);
    }

    private function form(array $over = []): array
    {
        return array_merge([
            'token' => (string) Str::uuid(),
            'supplier_id' => $this->supplier->id,
            'purchase_date' => '2026-12-10',
            'tax_rate' => '7.5',
            'payment' => 'none',
            'items' => [['what' => "{$this->malt->id}::{$this->crate->id}", 'qty' => '10', 'cost' => '6,000'], ['what' => '', 'qty' => '', 'cost' => '']],
        ], $over);
    }

    private function send(array $over = [], ?User $by = null): TestResponse
    {
        return $this->signedIn($by ?? $this->owner)->from('/purchases/create')->post('/purchases', $this->form($over));
    }

    private function purchase(array $over = []): Purchase
    {
        $this->send($over)->assertSessionHasNoErrors()->assertRedirect();

        return Purchase::withoutGlobalScope('business')->latest('id')->firstOrFail();
    }

    private function pay(Purchase $purchase, string $amount, array $over = [], ?User $by = null): TestResponse
    {
        return $this->signedIn($by ?? $this->owner)->from("/purchases/{$purchase->id}")
            ->post("/purchases/{$purchase->id}/payments", $over + ['token' => (string) Str::uuid(), 'amount' => $amount, 'method' => 'Bank Transfer']);
    }

    private function sendBack(Purchase $purchase, string $qty, array $over = [], ?User $by = null): TestResponse
    {
        $item = PurchaseItem::withoutGlobalScope('business')->where('purchase_id', $purchase->id)->firstOrFail();

        return $this->signedIn($by ?? $this->owner)->from("/purchases/{$purchase->id}/return")->post("/purchases/{$purchase->id}/return",
            $over + ['token' => (string) Str::uuid(), 'reason' => 'damaged', 'qty' => [$item->id => $qty], 'confirm' => '1']);
    }

    private function stock(): float
    {
        return (float) Product::withoutGlobalScope('business')->find($this->malt->id)->stock;
    }

    private function payments(Purchase $purchase): array
    {
        return PurchasePayment::withoutGlobalScope('business')->where('purchase_id', $purchase->id)->orderBy('id')->pluck('amount')->all();
    }

    public function test_a_purchase_adds_stock_and_creates_what_is_owed(): void
    {
        $purchase = $this->purchase(['due_date' => '2026-12-24', 'invoice_no' => 'NBC-881']);

        $this->assertSame(12.0 + 240, $this->stock());
        $this->assertSame('PUR-20261210-'.str_pad((string) $purchase->id, 4, '0', STR_PAD_LEFT), $purchase->number);
        $this->assertSame(6000000, $purchase->subtotal);
        $this->assertSame(450000, $purchase->tax);
        $this->assertSame(self::TOTAL, $purchase->total);
        $this->assertSame(self::TOTAL, $purchase->balance());
        $this->assertSame('unpaid', $purchase->paymentStatus());
        $this->assertSame([], $this->payments($purchase));

        // ₦6,000 a crate of 24 is ₦250 a bottle, the same cost as before; the selling price is left alone.
        $this->assertSame(25000, (int) $this->malt->fresh()->cost);
        $this->assertSame(40000, $this->malt->fresh()->selling_price);

        $this->get("/purchases/{$purchase->id}")->assertOk()->assertSee('Share on WhatsApp')->assertSee('NBC-881')->assertDontSee('₦6,000.00')->assertDontSee('₦64,500.00');
        $this->get("/purchases/{$purchase->id}/print")->assertOk()->assertSee('Bottling Co')->assertSee($purchase->number);
        $this->get('/purchases')->assertOk()->assertSee($purchase->number)->assertSee('Unpaid');
    }

    public function test_quantity_received_sets_the_stock_and_a_promo_comes_off_each_unit(): void
    {
        // The invoice says 10 crates at ₦6,000 less ₦100 a crate promo; 9 arrived. Excise ₦50 a crate, VAT 7.5%.
        $purchase = $this->purchase(['items' => [['what' => "{$this->malt->id}::{$this->crate->id}", 'qty' => '10', 'received' => '9',
            'cost' => '6,000', 'promo' => '100', 'excise' => '50']]]);

        $this->assertSame(12.0 + 216, $this->stock(), 'stock follows what arrived: 9 crates of 24');
        $item = PurchaseItem::withoutGlobalScope('business')->where('purchase_id', $purchase->id)->firstOrFail();
        $this->assertSame([9.0, 10.0, 10000, 5900000], [$item->received(), (float) $item->quantity, $item->promo, $item->line_total]);
        $this->assertSame(5900000, $purchase->subtotal);

        // Ours: 9 × ₦5,900 = ₦53,100 + excise ₦450 = ₦53,550, VAT ₦4,016.25. The supplier's: ₦59,000 + ₦500 = ₦59,500 + ₦4,462.50 = ₦63,962.50.
        $ours = $purchase->load('items')->ourRecords();
        $this->assertSame([9.0, 5355000, 401625, 5756625], [$ours['quantity'], $ours['subtotal'] + $ours['excise'], $ours['tax'], $ours['total']]);
        $this->assertSame(6396250 - 5756625, $ours['refund']);

        $this->get("/purchases/{$purchase->id}")->assertOk()->assertSee('Short by 1')->assertDontSee('Excise Tax Nig.')->assertDontSee('Selling price')->assertDontSee('Cost each')->assertDontSee('Promo each')->assertSee('Our Records')->assertSee('Total Qty Rcvd')->assertDontSee('Refund expected from Supplier');

        // Only what arrived can go back.
        $this->sendBack($purchase, '10')->assertSessionHasErrors('qty');
        $this->sendBack($purchase, '9')->assertSessionHasNoErrors();
        $this->assertSame(12.0, $this->stock());
    }

    public function test_a_promo_cannot_be_more_than_the_price(): void
    {
        $this->send(['items' => [['what' => "{$this->malt->id}::{$this->crate->id}", 'qty' => '1', 'cost' => '6,000', 'promo' => '7,000']]])
            ->assertSessionHasErrors('items');
        $this->assertSame(0, Purchase::withoutGlobalScope('business')->count());
    }

    public function test_recording_stock_only_adds_the_drinks_and_leaves_cost_and_price_alone(): void
    {
        $this->signedIn($this->owner)->get('/purchases/create')->assertOk()->assertSee('data-cost="600000"', false);

        // What the form sends: the product's own cost (kept in a hidden field), quantities and nothing else.
        $this->post('/purchases', $this->form(['items' => [['what' => "{$this->malt->id}::{$this->crate->id}", 'qty' => '10', 'received' => '9', 'cost' => '6000.00']]]))
            ->assertSessionHasNoErrors();

        $malt = $this->malt->fresh();
        $this->assertSame(12 + 9 * 24.0, (float) $malt->stock, 'what arrived goes into stock');
        $this->assertSame([25000, 40000], [$malt->cost, $malt->selling_price], 'cost and price are unchanged');
    }

    public function test_a_purchase_from_the_form_is_saved_as_paid_with_no_payment_records(): void
    {
        $this->signedIn($this->owner)->post('/purchases', $this->form(['payment' => 'paid', 'items' => [['what' => "{$this->malt->id}::{$this->crate->id}", 'qty' => '10', 'cost' => '6000.00']]]))
            ->assertSessionHasNoErrors();

        $purchase = Purchase::firstOrFail();
        $this->assertSame('paid', $purchase->paymentStatus());
        $this->assertSame(0, $purchase->payments()->count(), 'no money is recorded, only the status');
        $this->assertSame(0, $purchase->balance());
        $this->get('/purchases')->assertOk()->assertSee($purchase->number)->assertSee('Paid')->assertDontSee('Balance');
    }

    public function test_cartons_bought_become_the_packs_they_are_sold_in(): void
    {
        $bid = $this->owner->business_id;
        $fanta = Product::create(['business_id' => $bid, 'name' => 'Can Fanta', 'sku' => 'FANTA-CAN', 'unit' => 'Pack', 'cost' => 100000, 'selling_price' => 120000, 'stock' => 0]);
        $this->signedIn($this->owner)->get('/purchases/create')->assertOk();
        $this->artisan('valence:set-purchase-pack', ['--sku-ends' => 'CAN', '--size' => 4, '--unit' => 'Carton'])->expectsConfirmation('Set these 1 products to be bought in Cartons of 4?', 'yes')->assertSuccessful();
        $this->assertSame(4, $fanta->fresh()->purchase_pack_size);

        $this->get('/purchases/create')->assertSee('Can Fanta — Carton of 4 Pack')->assertSee('data-cost="400000"', false);
        $this->post('/purchases', $this->form(['payment' => 'paid', 'items' => [['what' => "{$fanta->id}::", 'qty' => '99', 'received' => '99', 'cost' => '4000.00']]]))->assertSessionHasNoErrors();

        $fanta->refresh();
        $this->assertSame(396.0, (float) $fanta->stock, '99 cartons put 396 packs on the shelf');
        $this->assertSame([100000, 120000], [$fanta->cost, $fanta->selling_price], 'cost and price per pack are unchanged');
        $this->assertSame('Carton of 4', PurchaseItem::firstOrFail()->unitLabel());
    }

    public function test_a_product_form_sets_how_it_is_bought(): void
    {
        $this->signedIn($this->owner)->post('/products', ['name' => 'Can Sprite', 'sku' => 'SPRITE-CAN', 'unit' => 'Pack', 'cost' => '1,000', 'selling_price' => '1,200',
            'stock' => '0', 'status' => 'active', 'purchase_pack_size' => '4', 'purchase_pack_unit' => 'Carton'])->assertSessionHasNoErrors();
        $this->assertSame([4, 'Carton'], [Product::where('sku', 'SPRITE-CAN')->value('purchase_pack_size'), Product::where('sku', 'SPRITE-CAN')->value('purchase_pack_unit')]);
    }

    public function test_the_form_is_stock_only_with_no_prices_or_totals(): void
    {
        $this->signedIn($this->owner)->get('/purchases/create')->assertSee('Qty Inv.')->assertSee('Qty Rcvd')->assertSee('Our Records')->assertSee('Total Qty Rcvd')
            ->assertDontSee('Batch number')->assertDontSee('Cost each')->assertDontSee('Promo')->assertDontSee('Excise Tax Nig.')
            ->assertDontSee('Line total')->assertDontSee('Total Value of Qty Rcvd')->assertDontSee('Refund expected from Supplier')
            ->assertDontSee('Total Rebate Value Base')->assertDontSee('VAT Amount');
    }

    public function test_a_purchase_can_be_downloaded_as_pdf_for_sharing(): void
    {
        $purchase = $this->purchase();
        $res = $this->get("/purchases/{$purchase->id}/print?pdf=1")->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $res->getContent());
    }

    public function test_only_the_owner_can_delete_a_purchase_and_the_stock_comes_back_out(): void
    {
        $purchase = $this->purchase(['payment' => 'full', 'method' => 'Bank Transfer']);
        $this->assertSame(252.0, $this->stock());

        $keeper = $this->addMember($this->owner, 'Store Keeper');
        $this->signedIn($keeper)->delete("/purchases/{$purchase->id}")->assertForbidden();
        $this->assertSame(1, Purchase::withoutGlobalScope('business')->count());

        $this->signedIn($this->owner)->get("/purchases/{$purchase->id}")->assertSee('Delete Purchase');
        $this->delete("/purchases/{$purchase->id}")->assertRedirect('/purchases');

        $this->assertSame(0, Purchase::withoutGlobalScope('business')->count());
        $this->assertSame(0, PurchaseItem::withoutGlobalScope('business')->count());
        $this->assertSame([], $this->payments($purchase));
        $this->assertSame(12.0, $this->stock());
    }

    public function test_a_purchase_whose_drinks_were_sold_or_sent_back_cannot_be_deleted(): void
    {
        $purchase = $this->purchase();
        $this->signedIn($this->owner);
        Product::withoutGlobalScope('business')->whereKey($this->malt->id)->update(['stock' => 100]);
        $this->delete("/purchases/{$purchase->id}")->assertSessionHasErrors('purchase');
        $this->assertSame(1, Purchase::withoutGlobalScope('business')->count());

        Product::withoutGlobalScope('business')->whereKey($this->malt->id)->update(['stock' => 252]);
        $this->sendBack($purchase, '1')->assertSessionHasNoErrors();
        $this->delete("/purchases/{$purchase->id}")->assertSessionHasErrors('purchase');
        $this->assertSame(1, Purchase::withoutGlobalScope('business')->count());
    }

    public function test_an_older_invoice_does_not_undo_a_newer_price(): void
    {
        $bottles = fn (string $cost) => [['what' => "{$this->malt->id}::", 'qty' => '5', 'cost' => $cost]];
        $this->purchase(['items' => $bottles('280')]);
        $this->assertSame(28000, (int) $this->malt->fresh()->cost);

        $this->purchase(['items' => $bottles('200'), 'purchase_date' => '2026-12-01']);
        $this->assertSame(28000, (int) $this->malt->fresh()->cost);
    }

    public function test_cash_taken_from_the_till_is_taken_off_the_register(): void
    {
        $entries = fn () => RegisterEntry::withoutGlobalScope('business')->orderBy('id')->pluck('amount')->map(fn ($a) => (int) $a)->all();

        $this->purchase(['payment' => 'partial', 'amount' => '1,000', 'method' => 'Cash', 'from_till' => '0']);
        $part = $this->purchase(['payment' => 'partial', 'amount' => '2,000', 'method' => 'Bank Transfer', 'from_till' => '1']);
        $this->assertSame([], $entries());

        $this->pay($part, '3000', ['method' => 'Cash', 'from_till' => '1'])->assertSessionHasNoErrors();
        $this->assertSame([-300000], $entries());
        $this->get("/purchases/{$part->id}")->assertOk()->assertDontSee('This cash came out of the till');
    }

    public function test_every_delivery_needs_an_expiry_date(): void
    {
        app(Settings::class)->set($this->owner->business_id, 'require_expiry', true);
        $line = ['what' => "{$this->malt->id}::", 'qty' => '6', 'cost' => '250'];

        $this->send(['items' => [$line]])->assertSessionHasErrors('items');
        $this->assertSame(12.0, $this->stock());
        $this->purchase(['items' => [$line + ['expiry_date' => '2027-03-01']]]);
        $this->assertSame(18.0, $this->stock());
    }

    public function test_full_part_and_later_payments_make_the_history(): void
    {
        $full = $this->purchase(['payment' => 'full', 'method' => 'Cash', 'reference' => 'RC-1']);
        $this->assertSame('paid', $full->paymentStatus());
        $this->assertSame([self::TOTAL], $this->payments($full));

        $part = $this->purchase(['payment' => 'partial', 'amount' => '20,000', 'method' => 'Bank Transfer']);
        $this->assertSame('partial', $part->paymentStatus());
        $this->assertSame(self::TOTAL - 2000000, $part->balance());

        $this->pay($part, '90000')->assertSessionHasErrors('amount');
        $token = (string) Str::uuid();
        $this->pay($part, '44500', ['token' => $token, 'reference' => 'TRF-9'])->assertSessionHasNoErrors();
        $this->pay($part, '44500', ['token' => $token])->assertSessionHasNoErrors(); // pressed twice

        $this->assertSame([2000000, 4450000], $this->payments($part));
        $this->assertSame('paid', $part->fresh()->paymentStatus());
        $this->get("/purchases/{$part->id}")->assertOk()->assertDontSee('Payment history')->assertDontSee('Record a payment');
        $this->pay($part, '1')->assertSessionHasErrors('amount');
    }

    public function test_the_payment_choice_is_checked(): void
    {
        $this->send(['payment' => 'partial', 'method' => 'Cash'])->assertSessionHasErrors('amount');
        $this->send(['payment' => 'partial', 'amount' => '64500', 'method' => 'Cash'])->assertSessionHasErrors('amount');
        $this->send(['payment' => 'full'])->assertSessionHasErrors('method');
        $this->send(['payment' => ''])->assertSessionHasErrors('payment');
        $this->assertSame(0, Purchase::withoutGlobalScope('business')->count());
        $this->assertSame(12.0, $this->stock());
    }

    public function test_bad_lines_and_dates_add_nothing(): void
    {
        $line = fn (array $over) => ['items' => [$over + ['what' => "{$this->malt->id}::", 'qty' => '5', 'cost' => '250']]];

        $this->send($line(['qty' => '0']))->assertSessionHasErrors('items');
        $this->send($line(['cost' => '']))->assertSessionHasErrors('items');
        $this->send($line(['qty' => '1.5']))->assertSessionHasErrors('items');
        $this->send(['items' => [['what' => '', 'qty' => '', 'cost' => '']]])->assertSessionHasErrors('items');
        $this->send(['purchase_date' => '2026-12-11'])->assertSessionHasErrors('purchase_date');
        $this->send(['due_date' => '2026-12-01'])->assertSessionHasErrors('due_date');
        $this->send(['supplier_id' => 999])->assertSessionHasErrors('supplier_id');
        $this->assertSame(12.0, $this->stock());
    }

    public function test_the_same_purchase_is_not_taken_into_stock_twice(): void
    {
        $token = (string) Str::uuid();
        $this->purchase(['token' => $token, 'invoice_no' => 'A-1']);
        $this->send(['token' => $token, 'invoice_no' => 'A-1'])->assertSessionHasNoErrors();
        $this->send(['invoice_no' => 'A-1'])->assertSessionHasErrors('invoice_no');

        $this->assertSame(252.0, $this->stock());
        $this->assertSame(1, Purchase::withoutGlobalScope('business')->count());
    }

    public function test_batches_are_numbered_when_batch_tracking_is_on(): void
    {
        app(Settings::class)->set($this->owner->business_id, 'track_batches', false);
        $this->purchase();
        $this->assertSame(0, Batch::withoutGlobalScope('business')->count());

        // A typed batch number or expiry date is always kept.
        $this->purchase(['items' => [['what' => "{$this->malt->id}::", 'qty' => '6', 'cost' => '250', 'batch_no' => 'LOT-7', 'expiry_date' => '2027-03-01']]]);
        $typed = Batch::withoutGlobalScope('business')->firstOrFail();
        $this->assertSame(['LOT-7', '6.000', '2027-03-01'], [$typed->batch_no, $typed->quantity, $typed->expiry_date->toDateString()]);

        app(Settings::class)->set($this->owner->business_id, 'track_batches', true);
        $purchase = $this->purchase();
        $auto = Batch::withoutGlobalScope('business')->latest('id')->firstOrFail();
        $this->assertSame('B-261210-'.str_pad((string) $auto->id, 3, '0', STR_PAD_LEFT), $auto->batch_no);
        $this->assertSame('240.000', $auto->quantity);
        $this->assertSame($purchase->id, $auto->purchase_id);

        $this->sendBack($purchase, '4')->assertSessionHasNoErrors();
        $this->assertSame('144.000', $auto->fresh()->quantity);
    }

    public function test_returning_goods_takes_them_out_of_stock_and_off_the_debt(): void
    {
        $purchase = $this->purchase();

        $this->sendBack($purchase, '11')->assertSessionHasErrors('qty');
        $this->sendBack($purchase, '4', ['confirm' => ''])->assertSessionHasErrors('confirm');
        $this->sendBack($purchase, '4')->assertSessionHasNoErrors();

        $purchase->refresh();
        $this->assertSame(12.0 + 144, $this->stock());
        $this->assertSame(2580000, $purchase->returned_total);
        $this->assertSame(self::TOTAL - 2580000, $purchase->balance());
        $this->get("/purchases/{$purchase->id}")->assertOk()->assertSee('RTS-')->assertSee('Damaged')->assertSee('4 sent back');

        // The rest: the amounts add up to the purchase exactly.
        $this->sendBack($purchase, '6')->assertSessionHasNoErrors();
        $this->assertSame(0, $purchase->fresh()->balance());
        $this->assertSame(12.0, $this->stock());
        $this->assertSame(2, PurchaseReturn::withoutGlobalScope('business')->count());
        $this->sendBack($purchase, '1')->assertSessionHasErrors('qty');
    }

    public function test_returning_paid_goods_means_the_supplier_owes_the_shop(): void
    {
        $purchase = $this->purchase(['payment' => 'full', 'method' => 'Cash']);
        $this->sendBack($purchase, '4')->assertSessionHasNoErrors();

        $this->assertSame(-2580000, $purchase->fresh()->balance());
        $this->get('/purchases')->assertOk()->assertSee('Supplier owes you');

        $this->pay($purchase, '30000')->assertSessionHasErrors('amount');
        $this->pay($purchase, '25800', ['method' => 'Cash'])->assertSessionHasNoErrors();
        $this->assertSame([self::TOTAL, -2580000], $this->payments($purchase));
        $this->assertSame(0, $purchase->fresh()->balance());
    }

    public function test_goods_already_sold_cannot_be_sent_back(): void
    {
        $purchase = $this->purchase();
        $this->malt->update(['stock' => 48]); // two crates left

        $this->sendBack($purchase, '3')->assertSessionHasErrors('qty');
        $this->assertSame(48.0, $this->stock());
        $this->assertSame(0, PurchaseReturn::withoutGlobalScope('business')->count());
        $this->assertSame(0, $purchase->fresh()->returned_total);
        $this->sendBack($purchase, '2')->assertSessionHasNoErrors();
    }

    public function test_editing_changes_only_the_paperwork(): void
    {
        $purchase = $this->purchase();
        $this->put("/purchases/{$purchase->id}", ['invoice_no' => 'NEW-2', 'due_date' => '2027-01-05', 'notes' => 'Paid next week', 'total' => '1'])
            ->assertSessionHasNoErrors();

        $purchase->refresh();
        $this->assertSame(['NEW-2', '2027-01-05', self::TOTAL], [$purchase->invoice_no, $purchase->due_date->toDateString(), $purchase->total]);
        $this->assertSame(252.0, $this->stock());
    }

    public function test_the_list_filters_and_adds_up(): void
    {
        $other = Supplier::create(['business_id' => $this->owner->business_id, 'name' => 'Water Depot']);
        $paid = $this->purchase(['payment' => 'full', 'method' => 'Cash', 'purchase_date' => '2026-12-01']);
        $part = $this->purchase(['payment' => 'partial', 'amount' => '4500', 'method' => 'Cash']);
        $unpaid = $this->purchase(['supplier_id' => $other->id]);
        $this->flushSession(); // the "recorded" banner would otherwise name the last purchase
        $this->signedIn($this->owner);

        foreach (['status=paid' => [$paid], 'status=partial' => [$part], 'status=unpaid' => [$unpaid], "supplier={$other->id}" => [$unpaid],
            'to=2026-12-05' => [$paid], 'from=2026-12-05' => [$part, $unpaid]] as $query => $shown) {
            $page = $this->get("/purchases?{$query}")->assertOk();
            foreach ([$paid, $part, $unpaid] as $purchase) {
                in_array($purchase, $shown, true) ? $page->assertSee($purchase->number) : $page->assertDontSee($purchase->number);
            }
        }
        $stats = $this->get('/purchases')->viewData('stats');
        $this->assertSame([3, self::TOTAL * 3, self::TOTAL + 450000, self::TOTAL * 2 - 450000, 0], array_values($stats));
    }

    public function test_an_authorization_code_is_required_when_switched_on(): void
    {
        Mail::fake();
        app(Settings::class)->set($this->owner->business_id, 'auth_enabled', true);
        app(Settings::class)->set($this->owner->business_id, 'auth_purchase', true);

        $this->send()->assertSessionHasErrors('auth_code');
        $this->assertSame(12.0, $this->stock());

        $this->post('/purchases/authorization-code');
        $code = null;
        Mail::assertSent(AuthorizationCodeMail::class, function ($mail) use (&$code) {
            $code = $mail->code;

            return true;
        });
        $this->send(['auth_code' => $code])->assertSessionHasNoErrors();
        $this->assertSame(252.0, $this->stock());
    }

    public function test_roles_and_businesses_are_kept_apart(): void
    {
        $purchase = $this->purchase();

        $keeper = $this->addMember($this->owner, 'Store Keeper');
        $this->signedIn($keeper)->get("/purchases/{$purchase->id}")->assertOk()->assertDontSee('Record a payment')->assertDontSee('Return to Supplier');
        $this->send([], $keeper)->assertForbidden();
        $this->pay($purchase, '1', [], $keeper)->assertForbidden();
        $this->sendBack($purchase, '1', [], $keeper)->assertForbidden();
        $this->signedIn($this->addMember($this->owner, 'Accountant'))->get('/purchases')->assertForbidden();
        $this->send([], $this->addMember($this->owner, 'Manager'))->assertSessionHasNoErrors();

        $this->flushSession();
        $stranger = $this->registerBusiness();
        $this->signedIn($stranger)->get("/purchases/{$purchase->id}")->assertNotFound();
        $this->pay($purchase, '1', [], $stranger)->assertNotFound();
        $this->send([], $stranger)->assertSessionHasErrors('supplier_id'); // not their supplier
    }
}
