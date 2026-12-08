<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Batch;
use App\Models\BulkPrice;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\Supply;
use App\Models\User;
use App\Services\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Incoming Supply / internal transfer — spec Section 10. Stock moves on Accept only. */
class SuppliesTest extends TestCase
{
    private User $owner;

    private Product $malt;

    private Product $water;

    private BulkPrice $crate;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00', 'Africa/Lagos'));
        $this->owner = $this->registerBusiness();
        $bid = $this->owner->business_id;
        $this->malt = Product::create(['business_id' => $bid, 'name' => 'Malt 33cl', 'sku' => 'MALT', 'unit' => 'Bottle',
            'cost' => 25000, 'selling_price' => 40000, 'stock' => 12, 'allow_bulk_sale' => true]);
        $this->crate = BulkPrice::create(['business_id' => $bid, 'product_id' => $this->malt->id,
            'bulk_unit' => 'Crate', 'units_per_bulk' => 24, 'price' => 850000]);
        $this->water = Product::create(['business_id' => $bid, 'name' => 'Water 75cl', 'sku' => 'WATER', 'unit' => 'Bottle',
            'cost' => 10000, 'selling_price' => 15000, 'stock' => 5]);
        $this->signedIn($this->owner);
    }

    /** 10 crates of malt and 20 bottles of water, ordered from the warehouse. */
    private function order(string $to = 'warehouse'): PurchaseOrder
    {
        $this->post('/purchase-orders', ['token' => (string) Str::uuid(), 'order_to' => $to, 'items' => [
            ['what' => "{$this->malt->id}::{$this->crate->id}", 'qty' => '10', 'cost' => '6,000'],
            ['what' => "{$this->water->id}::", 'qty' => '20', 'cost' => '100'],
        ]])->assertSessionHasNoErrors();

        return PurchaseOrder::withoutGlobalScope('business')->latest('id')->first();
    }

    private function send(PurchaseOrder $order, array $quantities = ['10', '20'], array $over = []): TestResponse
    {
        $ids = PurchaseOrderItem::withoutGlobalScope('business')->where('purchase_order_id', $order->id)->orderBy('id')->pluck('id')->all();

        return $this->post("/purchase-orders/{$order->id}/supply", $over + [
            'token' => (string) Str::uuid(), 'sent_date' => '2026-12-10', 'qty' => array_combine($ids, $quantities)]);
    }

    private function supply(): Supply
    {
        return Supply::withoutGlobalScope('business')->latest('id')->first();
    }

    private function accept(Supply $supply): TestResponse
    {
        return $this->post("/supplies/incoming/{$supply->id}/accept");
    }

    private function stock(): array
    {
        return [(float) Product::withoutGlobalScope('business')->find($this->malt->id)->stock,
            (float) Product::withoutGlobalScope('business')->find($this->water->id)->stock];
    }

    private function orderStatus(PurchaseOrder $order): string
    {
        return PurchaseOrder::withoutGlobalScope('business')->find($order->id)->status;
    }

    private function mark(PurchaseOrder $order, string $to): TestResponse
    {
        return $this->post("/purchase-orders/{$order->id}/status", ['status' => $to]);
    }

    public function test_stock_is_added_only_on_accept_and_only_once(): void
    {
        $order = $this->order();
        $this->assertSame([12.0, 5.0], $this->stock());

        $token = (string) Str::uuid();
        $this->send($order, ['10', '20'], ['token' => $token])->assertSessionHasNoErrors();
        $this->send($order, ['10', '20'], ['token' => $token])->assertSessionHasNoErrors(); // pressed twice
        $this->assertSame(1, Supply::withoutGlobalScope('business')->count());

        $supply = $this->supply();
        $this->assertMatchesRegularExpression('/^SUP-\d{8}$/', $supply->number);
        $this->assertSame(6200000, $supply->total); // 10 × ₦6,000 + 20 × ₦100
        $this->assertSame("Fulfills purchase order {$order->number}", $supply->note);
        $this->assertSame('sent', $supply->status);
        $this->assertSame('fulfilled', $this->orderStatus($order));
        $this->assertSame([12.0, 5.0], $this->stock(), 'sending adds nothing');

        $this->get('/supplies/incoming')->assertOk()->assertSee($supply->number)->assertSee('My Warehouse');
        $this->get("/supplies/incoming/{$supply->id}")->assertOk()->assertSee('Internal store supply')->assertSee('Accept and Add Stock');

        $this->accept($supply)->assertSessionHasNoErrors();
        $this->accept($supply)->assertSessionHasNoErrors(); // pressed twice
        $this->assertSame([252.0, 25.0], $this->stock()); // 10 crates of 24, and 20 bottles
        $this->assertSame('accepted', $this->supply()->status);
        $this->assertSame('received', $this->orderStatus($order));
        $this->assertSame(0, Purchase::withoutGlobalScope('business')->count(), 'an internal supply is not a purchase');
        $this->get("/purchase-orders/{$order->id}")->assertOk()->assertSee($supply->number);

        $log = ActivityLog::withoutGlobalScope('business')->where('module', 'Incoming Supply')->orderBy('id')->get();
        $this->assertSame(['create', 'receive'], $log->pluck('action')->all());
        $this->assertStringContainsString('10 Crate Malt 33cl, 20 Bottle Water 75cl', $log[1]->description);
    }

    public function test_less_than_ordered_can_be_sent(): void
    {
        $order = $this->order();
        $this->send($order, ['0', '0'])->assertSessionHasErrors('items');
        $this->send($order, ['4', '0'])->assertSessionHasNoErrors();
        $this->accept($this->supply());

        $this->assertSame([108.0, 5.0], $this->stock());
        $this->assertSame(['4.000', '0.000'], PurchaseOrderItem::withoutGlobalScope('business')->where('purchase_order_id', $order->id)
            ->orderBy('id')->get()->map(fn ($i) => number_format((float) $i->received_quantity, 3))->all());
        $this->send($order)->assertSessionHasErrors('items'); // already received
    }

    public function test_a_waiting_supply_holds_the_order_and_a_rejected_one_adds_nothing(): void
    {
        $order = $this->order();
        $this->mark($order, 'fulfilled')->assertSessionHasErrors('status'); // only a supply does that
        $this->send($order)->assertSessionHasNoErrors();
        $this->send($order)->assertSessionHasErrors('items');
        $this->mark($order, 'cancelled')->assertSessionHasErrors('status');

        $first = $this->supply();
        $this->post("/supplies/incoming/{$first->id}/reject", ['reason' => ''])->assertSessionHasErrors('reason');
        $this->post("/supplies/incoming/{$first->id}/reject", ['reason' => 'Wrong drinks'])->assertSessionHasNoErrors();
        $this->accept($first)->assertSessionHasErrors('supply');
        $this->assertSame([12.0, 5.0], $this->stock());
        $this->assertSame('sent', $this->orderStatus($order));
        $this->get("/purchase-orders/{$order->id}")->assertOk()->assertSee('was rejected')->assertSee('Send from Warehouse');

        $this->send($order)->assertSessionHasNoErrors();
        $second = $this->supply();
        $this->accept($second)->assertSessionHasNoErrors();
        $this->post("/supplies/incoming/{$second->id}/reject", ['reason' => 'Too late'])->assertSessionHasErrors('supply');
        $this->assertSame([252.0, 25.0], $this->stock());
    }

    public function test_only_warehouse_orders_with_sensible_dates_can_be_sent(): void
    {
        $order = $this->order();
        $this->send($order, ['1', '1'], ['sent_date' => '2026-12-11'])->assertSessionHasErrors('sent_date');
        $this->send($order, ['1', '1'], ['sent_date' => '2026-12-09'])->assertSessionHasErrors('sent_date');

        $this->post('/suppliers', ['name' => 'Bottling Co'])->assertSessionHasNoErrors();
        $this->post('/purchase-orders', ['token' => (string) Str::uuid(), 'order_to' => 'supplier',
            'supplier_id' => Supplier::withoutGlobalScope('business')->value('id'),
            'items' => [['what' => "{$this->water->id}::", 'qty' => '1', 'cost' => '100']]]);
        $other = PurchaseOrder::withoutGlobalScope('business')->latest('id')->first();
        $this->post("/purchase-orders/{$other->id}/supply", ['token' => (string) Str::uuid(), 'sent_date' => '2026-12-10',
            'qty' => [1 => '1']])->assertSessionHasErrors('items');
        $this->assertSame(0, Supply::withoutGlobalScope('business')->count());
    }

    public function test_batches_follow_the_supply_when_tracked(): void
    {
        app(Settings::class)->set($this->owner->business_id, 'track_batches', true);
        app(Settings::class)->set($this->owner->business_id, 'track_expiry', true);
        $order = $this->order();
        $ids = PurchaseOrderItem::withoutGlobalScope('business')->orderBy('id')->pluck('id')->all();
        $this->send($order, ['1', '0'], ['expiry_date' => [$ids[0] => '2027-03-01']])->assertSessionHasNoErrors();
        $this->assertSame(0, Batch::withoutGlobalScope('business')->count());

        $this->accept($this->supply());
        $batch = Batch::withoutGlobalScope('business')->sole();
        $this->assertSame($this->supply()->id, $batch->supply_id);
        $this->assertNull($batch->purchase_id);
        $this->assertSame(24.0, (float) $batch->quantity);
        $this->assertStringStartsWith('B-261210-', $batch->batch_no);
        $this->get('/batches')->assertOk()->assertSee($this->supply()->number)->assertSee($batch->batch_no);
    }

    public function test_roles_and_businesses(): void
    {
        $order = $this->order();
        $keeper = $this->addMember($this->owner, 'Store Keeper');
        $cashier = $this->addMember($this->owner, 'Accountant');

        $this->flushSession();
        $this->signedIn($keeper);
        $this->send($order)->assertForbidden(); // the store keeper accepts; sending is for the owner or manager

        $this->flushSession();
        $this->signedIn($this->addMember($this->owner, 'Manager'));
        $this->send($order)->assertSessionHasNoErrors();
        $supply = $this->supply();

        $this->flushSession();
        $this->signedIn($cashier);
        $this->get('/supplies/incoming')->assertForbidden();
        $this->accept($supply)->assertForbidden();

        $this->flushSession();
        $this->signedIn($this->registerBusiness());
        $this->get("/supplies/incoming/{$supply->id}")->assertNotFound();
        $this->accept($supply)->assertNotFound();

        $this->flushSession();
        $this->signedIn($keeper);
        $this->accept($supply)->assertSessionHasNoErrors();
        $this->assertSame([252.0, 25.0], $this->stock());
        $this->assertSame($keeper->id, $this->supply()->decided_by);
    }
}
