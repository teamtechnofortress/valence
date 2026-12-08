<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Batch;
use App\Models\BulkPrice;
use App\Models\DamagedStock;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\StockCount;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Stock count with approval, damaged stock, batches and expiry — spec Section 9. */
class StockControlTest extends TestCase
{
    private User $owner;

    private User $keeper;

    private Product $malt;

    private Product $water;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00', 'Africa/Lagos'));
        $this->owner = $this->registerBusiness();
        $this->keeper = $this->addMember($this->owner, 'Store Keeper');
        $bid = $this->owner->business_id;
        $this->malt = Product::create(['business_id' => $bid, 'name' => 'Malt 33cl', 'sku' => 'MALT', 'unit' => 'Bottle',
            'cost' => 25000, 'selling_price' => 40000, 'stock' => 100, 'allow_bulk_sale' => true]);
        $this->water = Product::create(['business_id' => $bid, 'name' => 'Water 75cl', 'sku' => 'WATER', 'unit' => 'Bottle',
            'cost' => 10000, 'selling_price' => 15000, 'stock' => 50]);
    }

    private function tally(array $counted, ?User $by = null, string $action = 'save', ?string $token = null): TestResponse
    {
        $by ??= $this->keeper;
        $keys = [];
        foreach (['malt' => $this->malt, 'water' => $this->water] as $name => $product) {
            if (array_key_exists($name, $counted)) {
                $keys["{$product->id}:"] = $counted[$name];
            }
        }

        return $this->signedIn($by)->from('/stock-reconciliation/create')->post('/stock-reconciliation',
            ['token' => $token ?? (string) Str::uuid(), 'action' => $action, 'counted' => $keys]);
    }

    private function latest(): StockCount
    {
        return StockCount::withoutGlobalScope('business')->with(['items' => fn ($q) => $q->withoutGlobalScope('business')->orderBy('id')])->latest('id')->firstOrFail();
    }

    private function decide(StockCount $count, string $how, ?User $by = null, array $data = []): TestResponse
    {
        return $this->signedIn($by ?? $this->owner)->from("/stock-adjustments/{$count->id}")->post("/stock-adjustments/{$count->id}/{$how}", $data);
    }

    private function stock(?Product $product = null): float
    {
        return (float) Product::withoutGlobalScope('business')->find(($product ?? $this->malt)->id)->stock;
    }

    private function damage(array $over = [], ?User $by = null): TestResponse
    {
        return $this->signedIn($by ?? $this->keeper)->from('/damaged-stock/create')->post('/damaged-stock', $over + [
            'token' => (string) Str::uuid(), 'what' => "{$this->malt->id}::", 'qty' => '3', 'reason' => 'broken', 'damaged_on' => '2026-12-10', 'confirm' => '1',
        ]);
    }

    // ---- Stock count ---------------------------------------------------------

    public function test_variance_and_value_are_computed_correctly(): void
    {
        $this->tally(['malt' => '94', 'water' => '52'])->assertSessionHasNoErrors();
        $count = $this->latest();

        $this->assertSame([['100.000', '94.000', '-6.000', -150000], ['50.000', '52.000', '2.000', 20000]],
            $count->items->map(fn ($i) => [$i->recorded, $i->counted, $i->variance, $i->value])->all());
        $this->assertSame(-130000, $count->variance_value);
        $this->assertSame($this->keeper->id, $count->user_id);
        $this->signedIn($this->owner)->get("/stock-adjustments/{$count->id}")->assertOk()->assertSee('-₦1,300.00')->assertSee('-6')->assertSee('+2');
    }

    public function test_a_store_keepers_count_stays_pending_and_stock_is_unchanged_until_approved(): void
    {
        $this->tally(['malt' => '94'])->assertSessionHasNoErrors();
        $count = $this->latest();

        $this->assertSame('pending', $count->status);
        $this->assertSame(100.0, $this->stock());
        $this->decide($count, 'approve', $this->keeper)->assertForbidden();
        $this->decide($count, 'reject', $this->keeper)->assertForbidden();
        $this->assertSame(100.0, $this->stock());
        $this->signedIn($this->keeper)->get("/stock-adjustments/{$count->id}")->assertOk()->assertDontSee('Approve and update stock');

        $manager = $this->addMember($this->owner, 'Manager');
        $this->decide($count, 'approve', $manager)->assertSessionHasNoErrors();
        $this->assertSame(94.0, $this->stock());
        $this->decide($count, 'approve', $manager)->assertSessionHasNoErrors(); // twice changes nothing
        $this->assertSame(94.0, $this->stock());

        $count = $this->latest();
        $this->assertSame(['approved', $manager->id, '10/12/2026'], [$count->status, $count->decided_by, $count->decided_at->timezone('Africa/Lagos')->format('d/m/Y')]);
        $this->signedIn($this->owner)->get('/stock-adjustments?status=approved')->assertSee($count->number)->assertSee($this->keeper->name)->assertSee($manager->name);
        $this->assertSame(['create', 'approve'], ActivityLog::withoutGlobalScope('business')->where('module', 'Stock Adjustments')->orderBy('id')->pluck('action')->all());
    }

    public function test_rejection_leaves_stock_unchanged(): void
    {
        $this->tally(['malt' => '10']);
        $count = $this->latest();
        $this->decide($count, 'reject', null, ['why' => 'Count again'])->assertSessionHasNoErrors();

        $this->assertSame(100.0, $this->stock());
        $this->assertSame(['rejected', 'Count again'], [$this->latest()->status, $this->latest()->decision_note]);
        $this->decide($count, 'approve')->assertSessionHasErrors('count');
        $this->assertSame(100.0, $this->stock());
        $this->assertSame('reject', ActivityLog::withoutGlobalScope('business')->where('module', 'Stock Adjustments')->latest('id')->value('action'));
    }

    public function test_every_role_saves_as_pending_including_the_owner_and_a_permitted_cashier(): void
    {
        $this->tally(['malt' => '90'], $this->owner)->assertSessionHasNoErrors();
        $this->assertSame('pending', $this->latest()->status);

        $cashier = $this->addMember($this->owner, 'Accountant');
        $this->tally(['water' => '40'], $cashier)->assertForbidden(); // not by default
        $this->role($this->owner, 'Accountant')->syncPermissions(['stock_adjustments.create']);
        $this->tally(['water' => '40'], $cashier->fresh())->assertSessionHasNoErrors();
        $this->assertSame('pending', $this->latest()->status);
        $this->assertSame([100.0, 50.0], [$this->stock(), $this->stock($this->water)]);
    }

    public function test_a_difference_found_is_applied_on_top_of_later_sales(): void
    {
        $this->tally(['malt' => '94']); // six missing
        Product::withoutGlobalScope('business')->whereKey($this->malt->id)->update(['stock' => 80]); // twenty sold since

        $count = $this->latest();
        $this->signedIn($this->owner)->get("/stock-adjustments/{$count->id}")->assertSee('Stock has moved since this was counted')->assertSee('74');
        $this->decide($count, 'approve')->assertSessionHasNoErrors();
        $this->assertSame(74.0, $this->stock());
    }

    public function test_approval_is_refused_when_it_would_leave_less_than_nothing(): void
    {
        $this->tally(['malt' => '10']); // ninety missing
        Product::withoutGlobalScope('business')->whereKey($this->malt->id)->update(['stock' => 40]);

        $this->decide($this->latest(), 'approve')->assertSessionHasErrors('count');
        $this->assertSame(40.0, $this->stock());
        $this->assertSame('pending', $this->latest()->status);
    }

    public function test_a_product_cannot_be_waiting_twice(): void
    {
        $token = (string) Str::uuid();
        $this->tally(['malt' => '94'], null, 'save', $token);
        $this->tally(['malt' => '94'], null, 'save', $token)->assertSessionHasNoErrors(); // pressed twice
        $this->tally(['malt' => '94'], $this->owner)->assertSessionHasErrors('counted');

        $this->assertSame(1, StockCount::withoutGlobalScope('business')->count());
        $this->tally(['water' => '49'])->assertSessionHasNoErrors();
    }

    public function test_a_draft_changes_nothing_and_can_be_finished(): void
    {
        $this->tally(['malt' => '94'], null, 'draft')->assertSessionHasNoErrors();
        $this->assertSame('draft', $this->latest()->status);
        $this->signedIn($this->keeper)->get('/stock-reconciliation/create')->assertOk()->assertSee('continuing your saved draft')->assertSee('value="94"', false);
        $this->get('/stock-adjustments')->assertDontSee('ADJ-');
        $this->signedIn($this->owner)->get('/stock-adjustments/'.$this->latest()->id)->assertNotFound();

        Product::withoutGlobalScope('business')->whereKey($this->malt->id)->update(['stock' => 90]);
        $this->tally(['malt' => '94', 'water' => '50'])->assertSessionHasNoErrors();

        $count = $this->latest();
        $this->assertSame(1, StockCount::withoutGlobalScope('business')->count());
        // The malt was counted when there were 100, so it is still measured against 100.
        $this->assertSame(['-6.000', '0.000'], $count->items->pluck('variance')->all());
        $this->assertSame(90.0, $this->stock());
    }

    public function test_bad_counts_are_refused(): void
    {
        $this->tally(['malt' => ''])->assertSessionHasErrors('counted');
        $this->tally(['malt' => '-1'])->assertSessionHasErrors('counted');
        $this->tally(['malt' => 'ten'])->assertSessionHasErrors('counted');
        $this->tally(['malt' => '1.5'])->assertSessionHasErrors('counted');
        $this->assertSame(0, StockCount::withoutGlobalScope('business')->count());
    }

    public function test_variants_are_counted_one_by_one(): void
    {
        $this->water->update(['has_variants' => true, 'stock' => 50]);
        $small = ProductVariant::create(['business_id' => $this->owner->business_id, 'product_id' => $this->water->id, 'size' => '35cl', 'sku' => 'WATER-35', 'cost' => 5000, 'stock' => 20]);
        ProductVariant::create(['business_id' => $this->owner->business_id, 'product_id' => $this->water->id, 'size' => '75cl', 'sku' => 'WATER-75', 'cost' => 8000, 'stock' => 30]);

        $this->signedIn($this->keeper)->post('/stock-reconciliation', ['token' => 't1', 'action' => 'save', 'counted' => ["{$this->water->id}:{$small->id}" => '18']])->assertSessionHasNoErrors();
        $this->decide($this->latest(), 'approve');

        $this->assertSame('18.000', ProductVariant::withoutGlobalScope('business')->find($small->id)->stock);
        $this->assertSame(48.0, $this->stock($this->water));
        $this->assertSame(-10000, $this->latest()->variance_value);
    }

    public function test_the_owners_limit_can_let_small_differences_through(): void
    {
        app(Settings::class)->set($this->owner->business_id, 'stock_adjust_auto_approve_below', 100000); // ₦1,000

        $this->tally(['malt' => '96']); // ₦1,000 short: not under the limit
        $this->assertSame('pending', $this->latest()->status);
        $this->decide($this->latest(), 'reject');

        // Up and down do not cancel each other out.
        $this->tally(['malt' => '97', 'water' => '55']);
        $this->assertSame('pending', $this->latest()->status);
        $this->decide($this->latest(), 'reject');

        $this->tally(['malt' => '99']);
        $this->assertSame(['approved', true, null], [$this->latest()->status, $this->latest()->auto_approved, $this->latest()->decided_by]);
        $this->assertSame(99.0, $this->stock());

        // Without a cost the size of the difference is unknown.
        Product::withoutGlobalScope('business')->whereKey($this->water->id)->update(['cost' => 0]);
        $this->tally(['water' => '1']);
        $this->assertSame('pending', $this->latest()->status);
        $this->assertSame(50.0, $this->stock($this->water));
    }

    public function test_stock_cannot_be_retyped_on_the_product_without_the_right_to_approve(): void
    {
        $form = ['name' => 'Malt 33cl', 'sku' => 'MALT', 'unit' => 'Bottle', 'cost' => '250', 'selling_price' => '450', 'stock' => '7', 'status' => 'active'];

        $this->signedIn($this->keeper)->get("/products/{$this->malt->id}/edit")->assertSee('Change stock through Stock Count');
        $this->put("/products/{$this->malt->id}", $form)->assertSessionHasNoErrors();
        $this->assertSame(100.0, $this->stock());
        unset($form['stock']);
        $this->put("/products/{$this->malt->id}", $form)->assertSessionHasNoErrors();
        $this->assertSame(100.0, $this->stock());
        $this->assertSame(45000, Product::withoutGlobalScope('business')->find($this->malt->id)->selling_price);

        $this->signedIn($this->owner)->put("/products/{$this->malt->id}", $form + ['stock' => '7'])->assertSessionHasNoErrors();
        $this->assertSame(7.0, $this->stock());
        $this->assertStringContainsString('stock 100 → 7', ActivityLog::withoutGlobalScope('business')->where('module', 'Products')->latest('id')->value('description'));
    }

    public function test_stock_screens_are_gated_and_businesses_kept_apart(): void
    {
        $this->tally(['malt' => '94']);
        $count = $this->latest();

        $cashier = $this->addMember($this->owner, 'Accountant');
        $this->signedIn($cashier)->get('/stock-reconciliation/create')->assertForbidden();
        $this->get('/stock-adjustments')->assertForbidden();
        $this->get('/damaged-stock')->assertForbidden();
        $this->damage([], $cashier)->assertForbidden();

        $this->flushSession();
        $stranger = $this->registerBusiness();
        $this->signedIn($stranger)->get("/stock-adjustments/{$count->id}")->assertNotFound();
        $this->decide($count, 'approve', $stranger)->assertNotFound();
        $this->tally(['malt' => '1'], $stranger)->assertSessionHasErrors('counted');
        $this->damage([], $stranger)->assertSessionHasErrors('what');
        $this->assertSame(100.0, $this->stock());
    }

    // ---- Damaged stock -------------------------------------------------------

    public function test_a_store_keepers_damaged_stock_waits_for_approval(): void
    {
        $this->damage()->assertSessionHasNoErrors();
        $this->damage()->assertSessionHasNoErrors();
        [$first, $second] = DamagedStock::withoutGlobalScope('business')->orderBy('id')->get()->all();

        $this->assertSame([100.0, 'pending'], [$this->stock(), $first->status]);
        $this->get('/damaged-stock')->assertSee('waiting for approval')->assertDontSee('>Approve<', false);
        $this->post("/damaged-stock/{$first->id}/approve")->assertForbidden();

        $this->signedIn($this->owner)->get('/damaged-stock')->assertSee('>Approve<', false)->assertSee('data-figure="value">₦0.00', false);
        $this->post("/damaged-stock/{$first->id}/approve")->assertSessionHasNoErrors();
        $this->post("/damaged-stock/{$first->id}/approve")->assertSessionHasNoErrors(); // pressed twice
        $this->post("/damaged-stock/{$second->id}/reject")->assertSessionHasNoErrors();

        $this->assertSame(97.0, $this->stock());
        $this->assertSame(['approved', 'rejected'], [$first->fresh()->status, $second->fresh()->status]);
        $this->get('/damaged-stock')->assertSee('data-figure="value">₦750.00', false);
    }

    public function test_damaged_stock_leaves_sellable_stock_and_is_kept_with_its_value(): void
    {
        $crate = BulkPrice::create(['business_id' => $this->owner->business_id, 'product_id' => $this->malt->id, 'bulk_unit' => 'Crate', 'units_per_bulk' => 24, 'price' => 850000]);
        $token = (string) Str::uuid();

        $this->damage(['token' => $token], $this->owner)->assertSessionHasNoErrors();
        $this->damage(['token' => $token], $this->owner)->assertSessionHasNoErrors(); // pressed twice
        $this->damage(['what' => "{$this->malt->id}::{$crate->id}", 'qty' => '2', 'reason' => 'expired'], $this->owner)->assertSessionHasNoErrors();

        $this->assertSame(100.0 - 3 - 48, $this->stock());
        $this->assertSame([['3.000', 75000], ['48.000', 1200000]], DamagedStock::withoutGlobalScope('business')->orderBy('id')->get()->map(fn ($d) => [$d->base_units, $d->value])->all());
        $this->get('/damaged-stock')->assertOk()->assertSee('DMG-')->assertSee('₦12,750.00')->assertSee('Expired')->assertSee('10/12/2026');

        // The till can no longer sell what was damaged.
        $this->signedIn($this->owner)->post('/sales', ['token' => (string) Str::uuid(), 'method' => 'Cash', 'expected_total' => 2150000,
            'items' => [['type' => 'product', 'id' => $this->malt->id, 'qty' => '50']]]);
        $this->assertSame(49.0, $this->stock()); // too few left for 50
        $this->signedIn($this->owner)->post('/sales', ['token' => (string) Str::uuid(), 'method' => 'Cash', 'expected_total' => 430000,
            'items' => [['type' => 'product', 'id' => $this->malt->id, 'qty' => '10']]])->assertSessionHasNoErrors();
        $this->assertSame(39.0, $this->stock());

        // A customer's damaged drinks, swapped free, are recorded here too.
        $sale = Sale::withoutGlobalScope('business')->with(['items' => fn ($q) => $q->withoutGlobalScope('business')])->latest('id')->firstOrFail();
        $this->post('/sales/returns', ['sale' => $sale->id, 'token' => (string) Str::uuid(), 'qty' => [$sale->items->first()->id => '2'],
            'reason' => 'damaged', 'confirm' => '1'])->assertSessionHasNoErrors();
        $swap = DamagedStock::withoutGlobalScope('business')->latest('id')->firstOrFail();
        $this->assertSame(['customer_swap', '2.000', 50000], [$swap->reason, $swap->base_units, $swap->value]);
        $this->assertSame(37.0, $this->stock());
        $this->get('/damaged-stock')->assertSee('Swapped for a customer')->assertSee('RET-');
    }

    public function test_damage_is_checked_before_anything_moves(): void
    {
        $this->damage(['qty' => '0'])->assertSessionHasErrors('qty');
        $this->damage(['qty' => '101'])->assertSessionHasErrors('qty');
        $this->damage(['reason' => 'customer_swap'])->assertSessionHasErrors('reason');
        $this->damage(['damaged_on' => '2026-12-11'])->assertSessionHasErrors('damaged_on');
        $this->damage(['confirm' => ''])->assertSessionHasErrors('confirm');
        $this->assertSame(100.0, $this->stock());
        $this->assertSame(0, DamagedStock::withoutGlobalScope('business')->count());
    }

    // ---- Batches and expiry --------------------------------------------------

    private function buy(Supplier $supplier, string $qty, ?string $expiry): void
    {
        $this->signedIn($this->owner)->post('/purchases', ['token' => (string) Str::uuid(), 'supplier_id' => $supplier->id, 'purchase_date' => '2026-12-10', 'payment' => 'none',
            'items' => [['what' => "{$this->water->id}::", 'qty' => $qty, 'cost' => '100', 'expiry_date' => $expiry]]])->assertSessionHasNoErrors();
    }

    public function test_batches_and_the_expiring_soon_filter(): void
    {
        app(Settings::class)->set($this->owner->business_id, 'track_batches', true);
        Product::withoutGlobalScope('business')->whereKey($this->water->id)->update(['stock' => 0]);
        $supplier = Supplier::create(['business_id' => $this->owner->business_id, 'name' => 'Depot']);
        $this->buy($supplier, '24', '2026-12-25');  // inside 30 days
        $this->buy($supplier, '24', '2027-06-01');  // far off

        $this->signedIn($this->owner)->get('/batches')->assertOk()->assertSee('B-261210-')->assertSee('25/12/2026')->assertSee('Expiring soon');
        $this->get('/products?status=expiring')->assertSee('Water 75cl')->assertDontSee('Malt 33cl');

        // Twenty-four sold: the ones expiring first are taken to be gone.
        Product::withoutGlobalScope('business')->whereKey($this->water->id)->update(['stock' => 24]);
        $this->get('/products?status=expiring')->assertDontSee('Water 75cl');
        $this->get('/batches?show=expiring')->assertSee('No batches to show.');
        $this->get('/batches?show=all')->assertSee('Sold out')->assertSee('01/06/2027');

        // Some of the early batch is still there.
        Product::withoutGlobalScope('business')->whereKey($this->water->id)->update(['stock' => 30]);
        $this->get('/batches?show=expiring')->assertSee('25/12/2026')->assertDontSee('01/06/2027');
        $this->get('/products?status=expiring')->assertSee('Water 75cl');

        // The window is the business's own.
        app(Settings::class)->set($this->owner->business_id, 'expiry_alert_days', 7);
        $this->get('/products?status=expiring')->assertDontSee('Water 75cl');

        Carbon::setTestNow(Carbon::parse('2026-12-26 09:00', 'Africa/Lagos'));
        $this->get('/batches?show=expired')->assertSee('Expired')->assertSee('25/12/2026');
        $this->assertSame(2, Batch::withoutGlobalScope('business')->count());
    }
}
