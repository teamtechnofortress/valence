<?php

namespace Tests\Feature;

use App\Mail\AuthorizationCodeMail;
use App\Models\Batch;
use App\Models\BulkPrice;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Purchase orders and receiving — spec Section 10. */
class PurchaseOrdersTest extends TestCase
{
    private User $owner;

    private Supplier $supplier;

    private Product $malt;

    private Product $water;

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
        $this->water = Product::create(['business_id' => $bid, 'name' => 'Water 75cl', 'sku' => 'WATER', 'unit' => 'Bottle',
            'cost' => 10000, 'selling_price' => 15000, 'stock' => 5]);
    }

    private function form(array $over = []): array
    {
        return array_merge([
            'token' => (string) Str::uuid(),
            'order_to' => 'supplier',
            'supplier_id' => $this->supplier->id,
            'tax_rate' => '7.5',
            'items' => [
                ['what' => "{$this->malt->id}::{$this->crate->id}", 'qty' => '10', 'cost' => '6,000'],
                ['what' => "{$this->water->id}::", 'qty' => '20', 'cost' => '100'],
            ],
        ], $over);
    }

    private function send(array $over = [], ?User $by = null): TestResponse
    {
        return $this->signedIn($by ?? $this->owner)->from('/purchase-orders/create')->post('/purchase-orders', $this->form($over));
    }

    private function order(array $over = []): PurchaseOrder
    {
        $this->send($over)->assertSessionHasNoErrors()->assertRedirect();

        return PurchaseOrder::withoutGlobalScope('business')->latest('id')->firstOrFail();
    }

    /** @return array{0: int, 1: int} the malt line and the water line */
    private function ids(PurchaseOrder $order): array
    {
        return PurchaseOrderItem::withoutGlobalScope('business')->where('purchase_order_id', $order->id)->orderBy('id')->pluck('id')->all();
    }

    private function receive(PurchaseOrder $order, array $qty, array $over = [], ?User $by = null): TestResponse
    {
        $ids = $this->ids($order);

        return $this->signedIn($by ?? $this->owner)->from("/purchase-orders/{$order->id}/receive")->post("/purchase-orders/{$order->id}/receive", $over + [
            'qty' => array_combine($ids, $qty), 'cost' => array_combine($ids, ['6000', '100']), 'purchase_date' => '2026-12-10',
            'token' => (string) Str::uuid(),
        ]);
    }

    private function mark(PurchaseOrder $order, string $status, ?User $by = null): TestResponse
    {
        return $this->signedIn($by ?? $this->owner)->from("/purchase-orders/{$order->id}")->post("/purchase-orders/{$order->id}/status", ['status' => $status]);
    }

    /** @return array{0: float, 1: float} malt and water bottles on the shelf */
    private function stock(): array
    {
        return array_map(fn ($p) => (float) Product::withoutGlobalScope('business')->find($p->id)->stock, [$this->malt, $this->water]);
    }

    private function purchases(): int
    {
        return Purchase::withoutGlobalScope('business')->count();
    }

    public function test_an_order_adds_no_stock_and_owes_nothing(): void
    {
        app(Settings::class)->set($this->owner->business_id, 'track_batches', true);
        $order = $this->order(['expected_date' => '2026-12-15']);

        $this->assertSame([12.0, 5.0], $this->stock());
        $this->assertSame(0, $this->purchases());
        $this->assertSame(0, Batch::withoutGlobalScope('business')->count());
        $this->assertSame('ORD-20261210-'.str_pad((string) $order->id, 5, '0', STR_PAD_LEFT), $order->number);
        $this->assertSame(['ordered', 6200000, 465000, 6665000], [$order->status, $order->subtotal, $order->tax, $order->total]);

        // Marking it along the way still moves nothing.
        $this->mark($order, 'sent')->assertSessionHasNoErrors();
        $this->mark($order, 'fulfilled')->assertSessionHasNoErrors();
        $this->assertSame([12.0, 5.0], $this->stock());
        $this->assertSame(0, $this->purchases());

        $this->get("/purchase-orders/{$order->id}")->assertOk()->assertSee('No stock has been added')->assertSee('₦66,650.00')->assertSee('Share on WhatsApp');
        $this->get("/purchase-orders/{$order->id}/print")->assertOk()->assertSee('Purchase Order')->assertSee('Bottling Co')->assertSee('15/12/2026');
        $this->get('/purchases')->assertOk()->assertSee('No purchases yet.');

        $pdf = $this->get("/purchase-orders/{$order->id}/print?pdf=1")->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_receiving_adds_what_arrived_at_the_edited_cost(): void
    {
        $order = $this->order();
        $ids = $this->ids($order);

        // Eight of the ten crates, at a new price; the water never came.
        $first = (string) Str::uuid();
        $this->receive($order, ['8', '0'], ['token' => $first, 'cost' => [$ids[0] => '6,200', $ids[1] => '100'], 'invoice_no' => 'NBC-9', 'due_date' => '2026-12-24'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame([12.0 + 192, 5.0], $this->stock());
        $purchase = Purchase::withoutGlobalScope('business')->with(['items' => fn ($q) => $q->withoutGlobalScope('business')])->sole();
        $this->assertSame($order->id, $purchase->purchase_order_id);
        $this->assertSame([4960000, 372000, 5332000, 0], [$purchase->subtotal, $purchase->tax, $purchase->total, $purchase->amount_paid]);
        $this->assertSame('unpaid', $purchase->paymentStatus());
        $this->assertSame(['NBC-9', '2026-12-24'], [$purchase->invoice_no, $purchase->due_date->toDateString()]);
        $this->assertSame([[$this->malt->id, '8.000', '192.000', 620000]],
            $purchase->items->map(fn ($i) => [$i->product_id, $i->quantity, $i->base_units, $i->unit_cost])->all());
        $this->assertSame(['partial', '10.000', '8.000', '0.000'], [
            PurchaseOrder::withoutGlobalScope('business')->find($order->id)->status,
            PurchaseOrderItem::withoutGlobalScope('business')->find($ids[0])->quantity,
            PurchaseOrderItem::withoutGlobalScope('business')->find($ids[0])->received_quantity,
            PurchaseOrderItem::withoutGlobalScope('business')->find($ids[1])->received_quantity,
        ]);

        $this->get("/purchases/{$purchase->id}")->assertOk()->assertSee($order->number)->assertDontSee('₦53,320.00');
        $this->get("/purchase-orders/{$order->id}")->assertOk()->assertSee($purchase->number);

        // Once only: the same receipt again changes nothing.
        $this->receive($order, ['8', '0'], ['token' => $first])->assertSessionHasNoErrors();
        $this->mark($order, 'cancelled')->assertSessionHasErrors('status');
        $this->assertSame([204.0, 5.0], $this->stock());
        $this->assertSame(1, $this->purchases());
    }

    public function test_a_new_delivery_price_becomes_the_cost_price(): void
    {
        $order = $this->order();
        $ids = $this->ids($order);

        $this->receive($order, ['8', '0'], ['cost' => [$ids[0] => '6,240', $ids[1] => '900']])->assertSessionHasNoErrors();

        $malt = Product::withoutGlobalScope('business')->find($this->malt->id);
        $this->assertSame([26000, 26000], [(int) $malt->cost, (int) $malt->selling_price]); // per bottle, from a crate of 24
        $this->assertSame(10000, (int) Product::withoutGlobalScope('business')->find($this->water->id)->cost); // did not arrive
    }

    public function test_an_order_stays_open_until_everything_has_arrived(): void
    {
        $order = $this->order();
        $status = fn () => PurchaseOrder::withoutGlobalScope('business')->find($order->id)->status;

        $this->receive($order, ['6', '20'])->assertSessionHasNoErrors();
        $this->assertSame('partial', $status());
        $this->get("/purchase-orders/{$order->id}")->assertOk()->assertSee('Still to come')->assertSee('Receive the rest');
        $this->get("/purchase-orders/{$order->id}/receive")->assertOk()->assertSee('Came before');

        $this->receive($order, ['4', '0'])->assertSessionHasNoErrors();
        $this->assertSame('received', $status());
        $this->assertSame(2, $this->purchases());
        $this->assertSame([12.0 + 240, 25.0], $this->stock());
        $this->receive($order, ['1', '0'])->assertSessionHasErrors('items'); // nothing left open
    }

    public function test_the_rest_of_an_order_can_be_given_up(): void
    {
        $order = $this->order();
        $this->receive($order, ['6', '0']);

        $this->mark($order, 'closed')->assertSessionHasNoErrors();

        $this->assertSame('closed', PurchaseOrder::withoutGlobalScope('business')->find($order->id)->status);
        $this->receive($order, ['4', '20'])->assertSessionHasErrors('items');
    }

    public function test_a_saved_order_can_be_edited_but_not_below_what_arrived(): void
    {
        $order = $this->order();
        $malt = ['what' => "{$this->malt->id}::{$this->crate->id}", 'qty' => '12', 'cost' => '6,500'];
        $water = ['what' => "{$this->water->id}::", 'qty' => '20', 'cost' => '100'];
        $save = fn (array $items, array $over = []) => $this->signedIn($this->owner)->from("/purchase-orders/{$order->id}/edit")
            ->put("/purchase-orders/{$order->id}", $over + ['supplier_id' => $this->supplier->id, 'tax_rate' => '0', 'items' => $items]);
        $ids = $this->ids($order);

        $this->get("/purchase-orders/{$order->id}/edit")->assertOk()->assertSee('Save Changes')->assertDontSee('My Warehouse');
        $save([$malt])->assertSessionHasNoErrors(); // the water is taken off, the malt changes
        $fresh = PurchaseOrder::withoutGlobalScope('business')->find($order->id);
        $this->assertSame(7800000, $fresh->total);
        $this->assertSame([$ids[0]], $this->ids($order));
        $save([$malt, $water])->assertSessionHasNoErrors();

        $this->receive($order, ['8', '0']);
        $save([$water])->assertSessionHasErrors('items');
        $save([['qty' => '7'] + $malt, $water])->assertSessionHasErrors('items');
        $other = Supplier::create(['business_id' => $this->owner->business_id, 'name' => 'Someone Else']);
        $save([$malt, $water], ['supplier_id' => $other->id])->assertSessionHasErrors('supplier_id');
        $save([['qty' => '8'] + $malt])->assertSessionHasNoErrors(); // cut to what came: nothing is left to wait for
        $this->assertSame('received', PurchaseOrder::withoutGlobalScope('business')->find($order->id)->status);
        $save([$malt])->assertSessionHasErrors('items');

        $keeper = $this->addMember($this->owner, 'Store Keeper');
        $this->signedIn($keeper)->get("/purchase-orders/{$order->id}/edit")->assertForbidden();
    }

    public function test_more_than_ordered_may_arrive_with_batch_and_expiry(): void
    {
        app(Settings::class)->set($this->owner->business_id, 'track_batches', true);
        $order = $this->order();
        $ids = $this->ids($order);

        $this->receive($order, ['11', '20'], ['expiry_date' => [$ids[0] => '2027-04-01'], 'batch_no' => [$ids[1] => 'LOT-3']])->assertSessionHasNoErrors();

        $this->assertSame([12.0 + 264, 25.0], $this->stock());
        $batches = Batch::withoutGlobalScope('business')->orderBy('id')->get();
        $this->assertStringStartsWith('B-261210-', $batches[0]->batch_no);
        $this->assertSame('2027-04-01', $batches[0]->expiry_date->toDateString());
        $this->assertSame('LOT-3', $batches[1]->batch_no);
    }

    public function test_nothing_is_received_when_the_entry_is_wrong(): void
    {
        $order = $this->order();
        $ids = $this->ids($order);

        $this->receive($order, ['0', '0'])->assertSessionHasErrors('items');
        $this->receive($order, ['8', ''])->assertSessionHasErrors('items');
        $this->receive($order, ['-1', '2'])->assertSessionHasErrors('items');
        $this->receive($order, ['8.5', '2'])->assertSessionHasErrors('items');
        $this->receive($order, ['8', '2'], ['cost' => [$ids[0] => '', $ids[1] => '100']])->assertSessionHasErrors('items');
        $this->receive($order, ['8', '2'], ['purchase_date' => '2026-12-09'])->assertSessionHasErrors('purchase_date');
        $this->receive($order, ['8', '2'], ['purchase_date' => '2026-12-11'])->assertSessionHasErrors('purchase_date');
        $this->receive($order, ['8', '2'], ['due_date' => '2026-12-01'])->assertSessionHasErrors('due_date');

        $this->assertSame([12.0, 5.0], $this->stock());
        $this->assertSame(0, $this->purchases());
        $this->assertSame('ordered', PurchaseOrder::withoutGlobalScope('business')->find($order->id)->status);
    }

    public function test_the_ordered_crate_size_survives_a_product_edit(): void
    {
        $order = $this->order();
        BulkPrice::withoutGlobalScope('business')->whereKey($this->crate->id)->delete(); // editing a product replaces its pack sizes

        $this->receive($order, ['2', '0'])->assertSessionHasNoErrors();
        $this->assertSame([60.0, 5.0], $this->stock());
    }

    public function test_declined_and_cancelled_orders_cannot_be_received(): void
    {
        foreach (['declined', 'cancelled'] as $status) {
            $order = $this->order();
            $this->mark($order, $status)->assertSessionHasNoErrors();
            $this->receive($order, ['1', '1'])->assertSessionHasErrors('items');
            $this->mark($order, 'sent')->assertSessionHasErrors('status');
        }
        $this->mark($this->order(), 'received')->assertSessionHasErrors('status'); // only receiving does that
        $this->assertSame([12.0, 5.0], $this->stock());
        $this->assertSame(0, $this->purchases());
    }

    public function test_orders_to_another_business_or_the_warehouse(): void
    {
        $this->send(['supplier_id' => ''])->assertSessionHasErrors('supplier_id');
        $this->send(['order_to' => 'business', 'supplier_id' => ''])->assertSessionHasErrors('supplier_id');
        $this->send(['order_to' => 'shop'])->assertSessionHasErrors('order_to');
        $this->send(['expected_date' => '2026-12-01'])->assertSessionHasErrors('expected_date');
        $this->send(['items' => [['what' => '', 'qty' => '', 'cost' => '']]])->assertSessionHasErrors('items');

        $other = $this->order(['order_to' => 'business']);
        $this->receive($other, ['1', '0'])->assertSessionHasNoErrors();

        $warehouse = $this->order(['order_to' => 'warehouse', 'supplier_id' => $this->supplier->id]);
        $this->assertNull($warehouse->supplier_id);
        $this->mark($warehouse, 'fulfilled')->assertSessionHasErrors('status');
        $this->receive($warehouse, ['1', '0'])->assertSessionHasErrors('items');
        $this->get("/purchase-orders/{$warehouse->id}/receive")->assertRedirect("/purchase-orders/{$warehouse->id}");
        $this->get("/purchase-orders/{$warehouse->id}")->assertOk()->assertSee('My Warehouse')->assertSee('Incoming Supply');
        $this->assertSame(1, $this->purchases());
        $this->assertSame([36.0, 5.0], $this->stock());
    }

    public function test_the_status_tabs_show_their_own_orders(): void
    {
        $token = (string) Str::uuid();
        $first = $this->order(['token' => $token]);
        $this->send(['token' => $token])->assertSessionHasNoErrors(); // pressed twice
        $sent = $this->order();
        $this->mark($sent, 'sent');
        $received = $this->order();
        $this->receive($received, ['10', '20']);
        $this->assertSame(3, PurchaseOrder::withoutGlobalScope('business')->count());
        $this->flushSession();
        $this->signedIn($this->owner);

        $all = [$first, $sent, $received];
        foreach (['' => $all, 'ordered' => [$first], 'sent' => [$sent], 'received' => [$received], 'fulfilled' => [], 'partial' => [], 'closed' => [], 'declined' => [], 'cancelled' => []] as $tab => $shown) {
            $page = $this->get('/purchase-orders'.($tab ? "?status={$tab}" : ''))->assertOk()->assertSee('All (3)');
            foreach ($all as $order) {
                in_array($order, $shown, true) ? $page->assertSee($order->number) : $page->assertDontSee($order->number);
            }
        }
    }

    public function test_a_receipt_needs_the_purchase_code_when_switched_on(): void
    {
        Mail::fake();
        app(Settings::class)->set($this->owner->business_id, 'auth_enabled', true);
        app(Settings::class)->set($this->owner->business_id, 'auth_purchase', true);
        $order = $this->order();

        $this->receive($order, ['1', '0'])->assertSessionHasErrors('auth_code');
        $this->assertSame(0, $this->purchases());

        $this->post('/purchase-orders/authorization-code');
        $code = null;
        Mail::assertSent(AuthorizationCodeMail::class, function ($mail) use (&$code) {
            $code = $mail->code;

            return true;
        });
        $this->receive($order, ['1', '0'], ['auth_code' => $code])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->purchases());
    }

    public function test_the_store_keeper_receives_but_does_not_order(): void
    {
        $order = $this->order();
        $keeper = $this->addMember($this->owner, 'Store Keeper');

        $this->send([], $keeper)->assertForbidden();
        $this->mark($order, 'cancelled', $keeper)->assertForbidden();
        $this->signedIn($keeper)->get("/purchase-orders/{$order->id}")->assertOk()->assertSee('Process into Purchase')->assertDontSee('Update status');
        $this->get("/purchase-orders/{$order->id}/receive")->assertOk();
        $this->receive($order, ['3', '0'], [], $keeper)->assertSessionHasNoErrors();
        $this->assertSame([84.0, 5.0], $this->stock());
    }

    public function test_other_roles_and_businesses_are_kept_out(): void
    {
        $order = $this->order();

        $cashier = $this->addMember($this->owner, 'Accountant');
        $this->signedIn($cashier)->get('/purchase-orders')->assertForbidden();
        $this->receive($order, ['1', '0'], [], $cashier)->assertForbidden();

        $this->flushSession();
        $stranger = $this->registerBusiness();
        $this->signedIn($stranger)->get("/purchase-orders/{$order->id}")->assertNotFound();
        $this->mark($order, 'cancelled', $stranger)->assertNotFound();
        $this->receive($order, ['1', '0'], [], $stranger)->assertNotFound();
        $this->send([], $stranger)->assertSessionHasErrors('supplier_id');
        $this->assertSame([12.0, 5.0], $this->stock());
    }
}
