<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Drivers and Deliveries — spec Sections 14 and 23. */
class DeliveriesTest extends TestCase
{
    private User $owner;

    private Product $malt;

    private Customer $buyer;

    private Driver $musa;

    private Driver $tunde;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00', 'Africa/Lagos'));
        $this->owner = $this->registerBusiness();
        $bid = $this->owner->business_id;
        $this->malt = Product::create(['business_id' => $bid, 'name' => 'Malt 33cl', 'sku' => 'MALT',
            'cost' => 30000, 'selling_price' => 40000, 'stock' => 240]);
        $this->buyer = Customer::create(['business_id' => $bid, 'name' => 'Mama Nkechi', 'status' => 'active']);
        $this->musa = Driver::create(['business_id' => $bid, 'name' => 'Musa Bello', 'vehicle' => 'Truck LAG-101']);
        $this->tunde = Driver::create(['business_id' => $bid, 'name' => 'Tunde Ade', 'vehicle' => 'Van LAG-202']);
    }

    private function send(array $over = [], ?User $by = null): TestResponse
    {
        return $this->signedIn($by ?? $this->owner)->from('/invoices/create')->post('/invoices', array_merge([
            'token' => (string) Str::uuid(),
            'customer_id' => $this->buyer->id,
            'items' => [['what' => "product:{$this->malt->id}::", 'qty' => '10']],
            'order_channel' => 'Phone',
            'due_date' => '2026-12-10',
            'delivery_address' => '4 Allen Avenue',
        ], $over));
    }

    private function invoice(array $over = [], bool $pay = true): Invoice
    {
        $this->send($over)->assertSessionHasNoErrors()->assertRedirect();

        $invoice = Invoice::withoutGlobalScope('business')->latest('id')->firstOrFail();
        if ($pay) {
            $this->post("/invoices/{$invoice->id}/paid", ['method' => 'Cash'])->assertSessionHasNoErrors();
        }

        return $invoice->fresh();
    }

    private function delivery(Invoice $invoice): ?Delivery
    {
        return Delivery::withoutGlobalScope('business')->where('sale_id', $invoice->sale_id)->first();
    }

    private function assign(Delivery $delivery, ?Driver $driver, ?User $by = null): TestResponse
    {
        return $this->signedIn($by ?? $this->owner)->from("/deliveries/{$delivery->id}")
            ->put("/deliveries/{$delivery->id}/driver", ['driver_id' => $driver?->id ?? '']);
    }

    private function mark(Delivery $delivery, string $to, ?User $by = null): TestResponse
    {
        return $this->signedIn($by ?? $this->owner)->from("/deliveries/{$delivery->id}")
            ->post("/deliveries/{$delivery->id}/status", ['to' => $to]);
    }

    private function noteText(Invoice $invoice): string
    {
        $note = $invoice->deliveryNote()->withoutGlobalScopes()->first();
        $page = $this->signedIn($this->owner)->get("/delivery-notes/{$note->id}/print")->assertOk()->getContent();

        return preg_replace('/\s+/', ' ', strip_tags($page));
    }

    private function logged(): array
    {
        return ActivityLog::withoutGlobalScope('business')->where('module', 'Deliveries')->orderBy('id')->pluck('description')->all();
    }

    public function test_a_business_with_no_drivers_still_sends_and_delivers_orders(): void
    {
        Driver::withoutGlobalScope('business')->delete();
        $delivery = $this->delivery($this->invoice());

        $this->signedIn($this->owner)->get("/deliveries/{$delivery->id}")->assertOk()->assertSee('Mark Out for Delivery')->assertDontSee('Assigned driver');
        $this->get('/deliveries')->assertOk()->assertDontSee('All drivers');
        $this->mark($delivery, 'out')->assertSessionHasNoErrors();
        $this->mark($delivery, 'delivered')->assertSessionHasNoErrors();
        $this->assertSame('delivered', $delivery->fresh()->status);
    }

    public function test_an_order_is_assigned_a_driver_and_tracked_to_delivered(): void
    {
        $invoice = $this->invoice(['driver_id' => $this->musa->id]);
        $delivery = $this->delivery($invoice);

        $this->assertSame('assigned', $delivery->status);
        $this->assertSame('4 Allen Avenue', $delivery->address);
        $this->assertStringContainsString('Assigned DriverMusa Bello VehicleTruck LAG-101', $this->noteText($invoice));

        $stock = $this->malt->fresh()->stock;
        $this->mark($delivery, 'out')->assertSessionHasNoErrors();
        $this->assertSame('out', $delivery->fresh()->status);
        $this->mark($delivery, 'delivered')->assertSessionHasNoErrors();

        $delivery = $delivery->fresh();
        $this->assertSame('delivered', $delivery->status);
        $this->assertNotNull($delivery->out_at);
        $this->assertNotNull($delivery->delivered_at);
        $this->assertSame($stock, $this->malt->fresh()->stock);
        $this->get('/deliveries')->assertOk()->assertSee('Musa Bello')->assertSee($invoice->number)->assertSee('Delivered');
    }

    public function test_changing_the_driver_updates_the_note_and_is_logged(): void
    {
        $invoice = $this->invoice(['driver_id' => $this->musa->id]);
        $delivery = $this->delivery($invoice);

        $this->assign($delivery, $this->tunde)->assertSessionHasNoErrors();

        $this->assertStringContainsString('Assigned DriverTunde Ade VehicleVan LAG-202', $this->noteText($invoice));
        $this->assertStringContainsString('Driver changed from Musa Bello to Tunde Ade — Van LAG-202', implode('|', $this->logged()));
        $this->get("/deliveries/{$delivery->id}")->assertOk()->assertSee('Driver changed from Musa Bello');

        // Also while it is on the road.
        $this->mark($delivery, 'out');
        $this->assign($delivery, $this->musa)->assertSessionHasNoErrors();
        $this->assertSame('out', $delivery->fresh()->status);
        $this->assign($delivery, null)->assertSessionHasErrors('driver_id');
    }

    public function test_status_only_moves_one_step_at_a_time(): void
    {
        $delivery = $this->delivery($this->invoice());
        $this->assertSame('pending', $delivery->status);

        $this->mark($delivery, 'out')->assertSessionHasErrors('status');
        $this->assign($delivery, $this->musa);
        $this->mark($delivery, 'delivered')->assertSessionHasErrors('status');
        $this->mark($delivery, 'out');
        $this->mark($delivery, 'out')->assertSessionHasNoErrors(); // pressed twice
        $this->mark($delivery, 'delivered');
        $this->mark($delivery, 'out')->assertSessionHasErrors('status');
    }

    public function test_only_owner_or_manager_can_change_the_driver_after_delivery(): void
    {
        $delivery = $this->delivery($this->invoice(['driver_id' => $this->musa->id]));
        $this->mark($delivery, 'out');
        $this->mark($delivery, 'delivered');

        $cashier = $this->addMember($this->owner, 'Accountant');
        $this->assign($delivery, $this->tunde, $cashier)->assertForbidden();

        // Even a cashier who has been allowed to run deliveries may not.
        $this->role($this->owner, 'Accountant')->syncPermissions(['dashboard.view', 'deliveries.view', 'deliveries.manage']);
        $this->assign($delivery, $this->tunde, $cashier->fresh())->assertForbidden();
        $this->get("/deliveries/{$delivery->id}")->assertOk()->assertSee('Only the owner or a manager')->assertDontSee('Save driver');
        $this->assertSame($this->musa->id, $delivery->fresh()->driver_id);

        $this->assign($delivery, $this->tunde, $this->addMember($this->owner, 'Manager'))->assertSessionHasNoErrors();
        $this->assertSame('Tunde Ade', $delivery->fresh()->driverName());
        $this->assertSame('delivered', $delivery->fresh()->status);
        $this->assertStringContainsString('after delivery', implode('|', $this->logged()));
    }

    public function test_a_delivered_record_keeps_the_vehicle_it_went_in(): void
    {
        $invoice = $this->invoice(['driver_id' => $this->musa->id]);
        $delivery = $this->delivery($invoice);
        $this->mark($delivery, 'out');
        $this->mark($delivery, 'delivered');

        $this->musa->update(['vehicle' => 'Truck NEW-999']);

        $this->assertSame('Truck LAG-101', $delivery->fresh()->vehicleName());
        $this->assertStringContainsString('VehicleTruck LAG-101', $this->noteText($invoice));
    }

    public function test_a_delivery_can_be_added_to_a_till_sale_once(): void
    {
        $this->signedIn($this->owner)->post('/sales', [
            'token' => (string) Str::uuid(),
            'items' => [['type' => 'product', 'id' => $this->malt->id, 'qty' => '5']],
            'method' => 'Cash',
            'expected_total' => 215000,
        ])->assertSessionHasNoErrors();
        $sale = Sale::withoutGlobalScope('business')->latest('id')->firstOrFail();
        $this->get('/deliveries/create?sale='.$sale->id)->assertOk()->assertSee($sale->number);

        $form = ['sale_id' => $sale->id, 'driver_id' => $this->musa->id, 'delivery_date' => '2026-12-11', 'address' => '9 Broad Street'];
        $this->post('/deliveries', $form)->assertSessionHasNoErrors();
        $this->post('/deliveries', $form)->assertSessionHasNoErrors();

        $this->assertSame(1, Delivery::withoutGlobalScope('business')->count());
        $this->get("/sales/{$sale->id}")->assertOk()->assertSee('Mark Out for Delivery');
    }

    public function test_a_collected_order_is_not_put_on_the_list(): void
    {
        $this->assertNull($this->delivery($this->invoice(['delivery_address' => ''])));
    }

    public function test_a_draft_remembers_its_driver(): void
    {
        $draft = $this->invoice(['driver_id' => $this->tunde->id], false);
        $this->assertSame(0, Delivery::withoutGlobalScope('business')->count());

        $this->post("/invoices/{$draft->id}/paid", ['method' => 'Cash'])->assertSessionHasNoErrors();

        $delivery = $this->delivery($draft->fresh());
        $this->assertSame($this->tunde->id, $delivery->driver_id);
        $this->assertSame('assigned', $delivery->status);
    }

    public function test_cancelling_the_invoice_closes_the_delivery(): void
    {
        $invoice = $this->invoiceOnCredit($this->invoice(['driver_id' => $this->musa->id], false), $this->owner);
        $delivery = $this->delivery($invoice);
        $this->signedIn($this->owner)->post("/invoices/{$invoice->id}/cancel", ['confirm' => '1'])->assertSessionHasNoErrors();

        $this->mark($delivery, 'out')->assertSessionHasErrors('status');
        $this->get('/deliveries?status=cancelled')->assertOk()->assertSee($invoice->number);
        $this->get('/deliveries?status=assigned')->assertOk()->assertDontSee($invoice->number);
    }

    public function test_the_list_filters_by_driver_status_date_and_customer(): void
    {
        $first = $this->invoice(['driver_id' => $this->musa->id]);
        $other = Customer::create(['business_id' => $this->owner->business_id, 'name' => 'Chidi Stores', 'status' => 'active']);
        $second = $this->invoice(['customer_id' => $other->id]);

        $this->flushSession(); // the "invoice created" banner would otherwise name the second invoice
        $this->signedIn($this->owner);

        $has = fn (string $query, array $yes, array $no) => tap($this->get('/deliveries?'.$query)->assertOk(), function ($page) use ($yes, $no) {
            foreach ($yes as $invoice) {
                $page->assertSee($invoice->number);
            }
            foreach ($no as $invoice) {
                $page->assertDontSee($invoice->number);
            }
        });
        $has('driver='.$this->musa->id, [$first], [$second]);
        $has('driver=none', [$second], [$first]);
        $has('status=pending', [$second], [$first]);
        $has('q=Chidi', [$second], [$first]);
        $has('from=2026-12-10&to=2026-12-10', [$first, $second], []);
        $has('from=2026-12-11', [], [$first, $second]);
    }

    public function test_the_drivers_list_is_managed_in_settings(): void
    {
        $this->signedIn($this->owner)->from('/settings/drivers')
            ->post('/settings-drivers', ['name' => 'Emeka Obi', 'phone' => '08031234567', 'vehicle' => 'Keke 7'])->assertSessionHasNoErrors();
        $emeka = Driver::withoutGlobalScope('business')->where('name', 'Emeka Obi')->firstOrFail();
        $this->assertSame('+2348031234567', $emeka->phone);
        $this->post('/settings-drivers', ['name' => 'Emeka Obi'])->assertSessionHasErrors('name');
        $this->get('/settings/drivers')->assertOk()->assertSee('Emeka Obi');
        $this->get('/users')->assertOk()->assertSee('Emeka Obi');
        $this->assertSame(0, User::withoutGlobalScope('business')->where('name', 'Emeka Obi')->count());

        // Inactive drivers cannot be chosen; one with deliveries cannot be removed.
        $this->put("/settings-drivers/{$emeka->id}", ['name' => 'Emeka Obi'])->assertSessionHasNoErrors();
        $this->assertFalse($emeka->fresh()->is_active);
        $delivery = $this->delivery($this->invoice(['driver_id' => $this->musa->id]));
        $this->assign($delivery, $emeka)->assertSessionHasErrors('driver_id');
        $this->delete("/settings-drivers/{$this->musa->id}")->assertSessionHas('error');
        $this->delete("/settings-drivers/{$emeka->id}")->assertSessionHas('success');

        $cashier = $this->addMember($this->owner, 'Accountant');
        $this->signedIn($cashier)->post('/settings-drivers', ['name' => 'Nobody'])->assertForbidden();
    }

    public function test_roles_without_delivery_permission_are_kept_out(): void
    {
        $delivery = $this->delivery($this->invoice(['driver_id' => $this->musa->id]));
        $cashier = $this->addMember($this->owner, 'Accountant');

        $this->signedIn($cashier)->get('/deliveries')->assertForbidden();
        $this->mark($delivery, 'out', $cashier)->assertForbidden();
    }

    public function test_another_business_cannot_touch_a_delivery_or_use_its_drivers(): void
    {
        $delivery = $this->delivery($this->invoice());
        $stranger = $this->registerBusiness();
        $theirs = Driver::create(['business_id' => $stranger->business_id, 'name' => 'Not Ours']);

        $this->assign($delivery, $theirs)->assertSessionHasErrors('driver_id');
        $this->flushSession();
        $this->signedIn($stranger)->get("/deliveries/{$delivery->id}")->assertNotFound();
        $this->assign($delivery, $theirs, $stranger)->assertNotFound();
    }
}
