<?php

namespace Tests\Feature;

use App\Models\BulkPrice;
use App\Models\CrateType;
use App\Models\Credit;
use App\Models\Customer;
use App\Models\DamagedStock;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Role;
use App\Models\Sale;
use App\Models\StockCount;
use App\Models\Supplier;
use App\Models\Supply;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

/**
 * Customer, Products, Inventory, Damaged Products, Staff Performance and Purchases reports —
 * spec Section 13. Everything is done through the app, then each report is checked against
 * the records behind it.
 *
 * Crate of malt: ₦8,500 + 7.5% VAT = ₦9,137.50; its 24 bottles cost ₦7,200. Water: ₦150, costs ₦100.
 */
class ReportsRecordsTest extends TestCase
{
    private const CRATE = 913750;

    private const DECEMBER = '?from=2026-12-01&to=2026-12-15';

    private User $owner;

    private User $cashier;

    private Product $malt;

    private Product $water;

    private BulkPrice $crate;

    private CrateType $glass;

    private Customer $buyer;

    private Customer $other;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00', 'Africa/Lagos'));
        $this->owner = $this->registerBusiness();
        $this->cashier = $this->addMember($this->owner, 'Accountant');
        $bid = $this->owner->business_id;
        $this->glass = CrateType::create(['business_id' => $bid, 'name' => '24-bottle crate']);
        $this->malt = Product::create(['business_id' => $bid, 'name' => 'Malt 33cl', 'sku' => 'MALT', 'unit' => 'Bottle',
            'cost' => 30000, 'selling_price' => 40000, 'stock' => 960, 'allow_bulk_sale' => true, 'crate_type_id' => $this->glass->id]);
        $this->crate = BulkPrice::create(['business_id' => $bid, 'product_id' => $this->malt->id, 'bulk_unit' => 'Crate', 'units_per_bulk' => 24, 'price' => 850000]);
        $this->water = Product::create(['business_id' => $bid, 'name' => 'Water 75cl', 'sku' => 'WATER', 'unit' => 'Bottle',
            'cost' => 10000, 'selling_price' => 15000, 'stock' => 100, 'min_stock_level' => 200]);
        $this->buyer = Customer::create(['business_id' => $bid, 'name' => 'Mama Nkechi', 'type' => 'salesman', 'status' => 'active']);
        $this->other = Customer::create(['business_id' => $bid, 'name' => 'Chidi Stores', 'type' => 'salesman', 'status' => 'active']);
        $this->supplier = Supplier::create(['business_id' => $bid, 'name' => 'Bottling Co']);
        $this->signedIn($this->owner);
    }

    private function sell(array $over = [], int $crates = 1): Sale
    {
        $this->postJson('/sales', array_merge([
            'token' => (string) Str::uuid(),
            'items' => [['type' => 'product', 'id' => $this->malt->id, 'bulk_id' => $this->crate->id, 'qty' => (string) $crates]],
            'expected_total' => self::CRATE * $crates,
            'method' => 'Cash',
        ], $over))->assertCreated();

        return Sale::withoutGlobalScope('business')->with('items')->latest('id')->firstOrFail();
    }

    private function giveBack(Sale $sale, string $qty, string $reason = 'customer_cancelled'): void
    {
        $this->post('/sales/returns', ['sale' => $sale->id, 'token' => (string) Str::uuid(), 'qty' => [$sale->items->first()->id => $qty],
            'reason' => $reason, 'method' => 'Cash', 'confirm' => '1'])->assertSessionHasNoErrors();
    }

    private function purchase(string $crates, string $payment): Purchase
    {
        $this->post('/purchases', ['token' => (string) Str::uuid(), 'supplier_id' => $this->supplier->id, 'purchase_date' => '2026-12-15',
            'payment' => $payment, 'method' => 'Cash', 'items' => [['what' => "{$this->malt->id}::{$this->crate->id}", 'qty' => $crates, 'cost' => '7,200']],
        ])->assertSessionHasNoErrors();

        return Purchase::withoutGlobalScope('business')->latest('id')->firstOrFail();
    }

    /** Every kind of thing that moves stock, plus a debt, a part payment and a broken crate. */
    private function trading(): void
    {
        $ten = $this->sell(['customer_id' => $this->buyer->id], 10);                 // spec: sell 10 crates,
        $this->giveBack($ten, '6');                                                  // return 6,
        $this->giveBack($ten, '1', 'damaged');                                       // 1 damaged and swapped

        $credit = $this->sell(['customer_id' => $this->other->id, 'method' => 'Credit Sale', 'amount_paid' => '5000'], 3);
        $this->post('/credits/'.Credit::withoutGlobalScope('business')->where('sale_id', $credit->id)->value('id').'/payments',
            ['token' => (string) Str::uuid(), 'amount' => '3000', 'method' => 'Cash'])->assertSessionHasNoErrors();
        $this->post('/credits/debts', ['token' => (string) Str::uuid(), 'customer_id' => $this->other->id, 'amount' => '10000',
            'started_on' => '2026-12-15', 'description' => 'Old balance'])->assertSessionHasNoErrors();

        $refunded = $this->sell();
        $this->post("/sales/{$refunded->id}/refund", ['method' => 'Cash', 'reason' => 'Changed mind', 'confirm' => '1'])->assertSessionHasNoErrors();

        // The cashier sells 10 bottles of water.
        $this->signedIn($this->cashier);
        $this->sell(['items' => [['type' => 'product', 'id' => $this->water->id, 'qty' => '10']], 'expected_total' => 161250]);
        $this->signedIn($this->owner);

        $this->post('/damaged-stock', ['token' => (string) Str::uuid(), 'what' => "{$this->water->id}::", 'qty' => '3',
            'reason' => 'broken', 'damaged_on' => '2026-12-15', 'confirm' => '1'])->assertSessionHasNoErrors();
        $this->post('/crates/return', ['token' => (string) Str::uuid(), 'customer_id' => $this->buyer->id, 'crate_type_id' => $this->glass->id,
            'returned' => '1', 'damaged' => '2', 'entry_date' => '2026-12-15', 'note' => 'Broken slats'])->assertSessionHasNoErrors();

        $bought = $this->purchase('5', 'full');
        $this->post("/purchases/{$bought->id}/return", ['token' => (string) Str::uuid(), 'reason' => 'damaged', 'confirm' => '1',
            'qty' => [PurchaseItem::withoutGlobalScope('business')->where('purchase_id', $bought->id)->value('id') => '1']])->assertSessionHasNoErrors();
        $this->purchase('2', 'none');

        $this->post('/purchase-orders', ['token' => (string) Str::uuid(), 'order_to' => 'warehouse',
            'items' => [['what' => "{$this->water->id}::", 'qty' => '20', 'cost' => '100']]])->assertSessionHasNoErrors();
        $order = PurchaseOrder::withoutGlobalScope('business')->latest('id')->first();
        $line = PurchaseOrderItem::withoutGlobalScope('business')->where('purchase_order_id', $order->id)->value('id');
        $this->post("/purchase-orders/{$order->id}/supply", ['token' => (string) Str::uuid(), 'sent_date' => '2026-12-15', 'qty' => [$line => '20']])
            ->assertSessionHasNoErrors();
        $this->post('/supplies/incoming/'.Supply::withoutGlobalScope('business')->latest('id')->value('id').'/accept')->assertSessionHasNoErrors();

        // A count that finds 2 bottles of water missing, then approved.
        $this->post('/stock-reconciliation', ['token' => (string) Str::uuid(), 'action' => 'save',
            'counted' => ["{$this->water->id}:" => (string) ($this->stock($this->water) - 2)]])->assertSessionHasNoErrors();
        $count = StockCount::withoutGlobalScope('business')->latest('id')->firstOrFail();
        if ($count->status === 'pending') {
            $this->post("/stock-adjustments/{$count->id}/approve")->assertSessionHasNoErrors();
        }
    }

    private function stock(Product $product): float
    {
        return (float) Product::withoutGlobalScope('business')->find($product->id)->stock;
    }

    private function cards(string $url): array
    {
        return collect($this->get($url)->assertOk()->viewData('cards'))->pluck('value', 'label')->all();
    }

    /** @return array<string, array> a table's rows keyed by their first column */
    private function rows(string $url, string $title): array
    {
        return collect($this->table($url, $title)['rows'])->keyBy(0)->all();
    }

    private function table(string $url, string $title): array
    {
        return collect($this->get($url)->assertOk()->viewData('tables'))->firstWhere('title', $title);
    }

    public function test_the_customer_report_agrees_with_sales_and_the_debt_ledger(): void
    {
        $this->trading();
        $url = '/reports/customers'.self::DECEMBER;
        $rows = $this->rows($url, 'By customer');
        $cards = $this->cards($url);

        $debts = Credit::withoutGlobalScope('business')->where('customer_id', $this->other->id)->get();
        $onSale = $debts->whereNotNull('sale_id')->sum(fn ($d) => $d->outstanding());
        $old = $debts->whereNull('sale_id')->sum(fn ($d) => $d->outstanding());

        // Name => sales, bought, paid, owing on these, owes on all sales, other debts, owes now.
        $this->assertSame([1, 3 * self::CRATE, 800000, 3 * self::CRATE - 800000, $onSale, $old, $onSale + $old],
            array_slice($rows['Chidi Stores'], 2, 7));
        $this->assertSame([1, 4 * self::CRATE, 4 * self::CRATE, 0, 0, 0, 0], array_slice($rows['Mama Nkechi'], 2, 7));
        $this->assertSame(161250, $rows['Walk-in Customer'][3]);
        $this->assertSame($onSale + $old, $cards['Owed to you now']);
        $this->assertSame(1, $cards['Customers owing']);

        // The same sales as the Sales Report, and the same balance as the Customers page.
        $this->assertSame((int) Sale::withoutGlobalScope('business')->where('status', 'completed')->sum(\DB::raw('total - returned_total')), $cards['Total sales']);
        $this->assertSame($cards['Total sales'], $this->table($url, 'By customer')['foot'][3]);
        $this->get('/customers')->assertSee(money($onSale + $old));

        // A part payment reduces it here too.
        $this->post('/credits/'.$debts->whereNull('sale_id')->first()->id.'/payments', ['token' => (string) Str::uuid(), 'amount' => '4000', 'method' => 'Cash'])->assertSessionHasNoErrors();
        $this->assertSame($onSale + $old - 400000, $this->cards($url)['Owed to you now']);
    }

    public function test_the_products_report_agrees_with_the_sale_lines(): void
    {
        $this->trading();
        $url = '/reports/products'.self::DECEMBER;
        $rows = $this->rows($url, 'By product');

        // 10 sold − 6 returned = 4 crates, plus 3 on credit; the refunded crate is out. 168 bottles at ₦300.
        $this->assertSame(['No category', 168.0, 'Bottle', 7 * 850000, 168 * 30000, 7 * 850000 - 168 * 30000], array_slice($rows['Malt 33cl'], 1, 6));
        $this->assertSame([10.0, 150000, 100000, 50000], [$rows['Water 75cl'][2], $rows['Water 75cl'][4], $rows['Water 75cl'][5], $rows['Water 75cl'][6]]);
        $this->assertSame($this->stock($this->malt), $rows['Malt 33cl'][8]);

        $cards = $this->cards($url);
        $sales = $this->cards('/reports/sales'.self::DECEMBER);
        $this->assertSame(7 * 850000 + 150000, $cards['Revenue']);
        $this->assertSame(168 * 30000 + 100000, $cards['Cost of goods']);
        $this->assertSame($sales['Total profit'], $cards['Profit']);
    }

    public function test_inventory_movements_add_up_to_the_change_in_stock(): void
    {
        $before = ['Malt 33cl' => 960.0, 'Water 75cl' => 100.0];
        $this->trading();
        $url = '/reports/inventory'.self::DECEMBER;

        $table = $this->table($url, 'Movements by product');
        $columns = array_keys($table['columns']);
        $moves = collect($table['rows'])->keyBy(0)->map(fn ($row) => array_combine($columns, $row));

        // Every bottle is accounted for: opening stock + the movements listed = stock now.
        foreach (['Malt 33cl' => $this->malt, 'Water 75cl' => $this->water] as $name => $product) {
            $this->assertEqualsWithDelta($this->stock($product) - $before[$name], $moves[$name]['Net change'], 0.001, $name);
        }
        $malt = $moves['Malt 33cl'];
        $this->assertSame([168.0, -336.0, 168.0, -24.0, -24.0], [$malt['Bought'], $malt['Sold'], $malt['Returned by customers'], $malt['Replacements given'], $malt['Sent back to suppliers']]);
        $water = $moves['Water 75cl'];
        $this->assertSame([20.0, -10.0, -3.0, -2.0], [$water['From warehouse'], $water['Sold'], $water['Damaged'], $water['Count corrections']]);

        $cards = $this->cards($url);
        $this->assertSame((int) ($this->stock($this->malt) * 30000 + $this->stock($this->water) * 10000), $cards['Closing stock value']);
        $this->assertSame($cards['Closing stock value'], $this->table($url, 'Stock on hand')['foot'][5]);
        // Water is under its minimum of 200.
        $this->assertSame(1, $cards['Low stock']);
        $this->assertSame(['Water 75cl'], array_keys($this->rows($url, 'Low stock')));
        // Stock on hand is as it was at the end date: at the end of November nothing had moved yet.
        $november = '/reports/inventory?from=2026-11-01&to=2026-11-30';
        $this->assertSame(960 * 30000 + 100 * 10000, $this->cards($november)['Closing stock value']);
        $this->assertSame(960.0, $this->rows($november, 'Stock on hand')['Malt 33cl'][2]);
        $this->assertSame([], $this->table($november, 'Movements by product')['rows']);
        // Opening and closing for a period: December opens with what November closed with.
        $this->assertSame(960 * 30000 + 100 * 10000, $this->cards($url)['Opening stock value']);
        $this->assertSame($cards['Closing stock value'], $this->cards($url)['Closing stock value']);
        $this->get($november)->assertSee('as they were at the end of');
    }

    public function test_damaged_drinks_and_damaged_crates_appear(): void
    {
        $this->trading();
        $url = '/reports/damaged'.self::DECEMBER;
        $cards = $this->cards($url);
        $records = DamagedStock::withoutGlobalScope('business')->get();

        $this->assertSame(2, $cards['Damaged records']);
        $this->assertSame('27 Bottle', $cards['Quantity damaged']);
        // The swapped crate (24 × ₦300) and 3 bottles of water (× ₦100).
        $this->assertSame(24 * 30000 + 3 * 10000, $cards['Value lost']);
        $this->assertSame((int) $records->sum('value'), $cards['Value lost']);
        $this->assertSame($cards['Value lost'], $this->table($url, 'Damaged drinks by product')['foot'][4]);
        $this->assertSame(24.0, $this->rows($url, 'Damaged drinks by product')['Malt 33cl'][2]);

        $this->assertSame(2, $cards['Damaged crates']);
        $crates = $this->table($url, 'Damaged crates')['rows'];
        $this->assertSame(['Mama Nkechi', '24-bottle crate', 2], array_slice($crates[0], 1, 3));
        $this->get($url)->assertSee('Broken slats')->assertSee('Swapped on RET-')->assertSee('Recorded in store');

        $this->assertSame(0, $this->cards('/reports/damaged?from=2026-11-01&to=2026-11-30')['Damaged crates']);
    }

    public function test_quantities_in_different_units_are_not_added_together(): void
    {
        Product::withoutGlobalScope('business')->whereKey($this->water->id)->update(['unit' => 'Pack']);
        $this->trading();
        $url = '/reports/damaged'.self::DECEMBER;

        $this->assertSame('24 Bottle, 3 Pack', $this->cards($url)['Quantity damaged']);
        $this->assertNull($this->table($url, 'Damaged drinks by product')['foot'][2]);
        $sold = collect($this->table('/reports/inventory'.self::DECEMBER, 'Movements by type')['rows'])->where(0, 'Sold')->pluck(4, 1)->all();
        $this->assertSame(['Bottle' => 336.0, 'Pack' => 10.0], $sold);
    }

    public function test_staff_performance_agrees_with_each_persons_sales(): void
    {
        $this->trading();
        $url = '/reports/staff'.self::DECEMBER;
        $rows = $this->rows($url, 'By team member');

        // Role, transactions, total.
        $this->assertSame(['Accountant', 1, 161250], array_slice($rows[$this->cashier->name], 1, 3));
        $this->assertSame(['Owner', 2, 7 * self::CRATE], array_slice($rows[$this->owner->name], 1, 3));
        $this->assertSame(300000, $rows[$this->owner->name][8]);
        $this->assertSame($this->cards('/reports/sales'.self::DECEMBER)['Total transactions'], $this->cards($url)['Transactions']);

        // Without “View All Team Transactions” only your own figures are there.
        $role = Role::withoutGlobalScope('business')->find($this->cashier->role_id);
        $role->syncPermissions(array_merge($role->permissionKeys(), ['reports.view', 'reports.export']));
        $this->signedIn($this->cashier->fresh());
        foreach (['staff', 'sales', 'customers', 'products'] as $report) {
            $this->get("/reports/{$report}".self::DECEMBER)->assertOk()->assertSee('your own sales only')
                ->assertDontSee($this->owner->name.'</td>', false)->assertDontSee('Chidi Stores');
            $this->get("/reports/{$report}/print".self::DECEMBER)->assertOk()->assertDontSee('Chidi Stores');
        }
        $this->assertSame([$this->cashier->name], array_keys($this->rows($url, 'By team member')));
        $this->assertSame(161250, $this->cards($url)['Total sales']);
        $this->assertSame(0, $this->cards('/reports/customers'.self::DECEMBER)['Owed to you now']);
        $this->assertSame(150000, $this->cards('/reports/products'.self::DECEMBER)['Revenue']);
    }

    public function test_the_purchases_report_agrees_with_the_purchases(): void
    {
        $this->trading();
        $url = '/reports/purchases'.self::DECEMBER;
        $cards = $this->cards($url);

        // 5 crates paid in full, 1 sent back; 2 crates not paid.
        $this->assertSame(2, $cards['Purchases']);
        $this->assertSame(6 * 720000, $cards['Total value']);
        $this->assertSame(5 * 720000, $cards['Total paid']);
        $this->assertSame(2 * 720000, $cards['Balance due']);
        $this->assertSame(720000, $cards['Sent back']);
        $this->assertStringContainsString('Suppliers owe you ₦7,200.00', $this->get($url)->getContent());
        $this->assertSame([2, 6 * 720000, 5 * 720000, 2 * 720000, 720000], array_slice($this->rows($url, 'By supplier')['Bottling Co'], 1));
        $this->assertSame(2 * 720000, $this->rows($url, 'By payment status')['Unpaid'][4]);
        $this->assertSame(6 * 720000, $this->rows($url, 'By day')['15/12/2026'][2]);

        // The same four figures as the Purchases page.
        $stats = $this->get('/purchases')->viewData('stats');
        $this->assertSame([$stats['count'], $stats['value'], $stats['paid'], $stats['due']],
            [$cards['Purchases'], $cards['Total value'], $cards['Total paid'], $cards['Balance due']]);

        $this->assertSame(1, $this->cards($url.'&status=unpaid')['Purchases']);
        $this->assertSame(2, $this->cards($url.'&supplier='.$this->supplier->id)['Purchases']);
        $this->assertSame(0, $this->cards($url.'&supplier=999999')['Purchases']);
        $this->get($url.'&status=unpaid')->assertSee('Payment status: Unpaid');
    }

    public function test_every_report_prints_and_exports_and_there_is_no_tax_report(): void
    {
        $this->trading();
        $all = ['daily', 'sales', 'expenses', 'financial', 'salesmen', 'customers', 'products', 'inventory', 'damaged', 'staff', 'purchases', 'discounts'];
        $list = $this->get('/reports')->assertOk()->assertDontSee('Tax Report');
        $this->assertSame($all, $list->viewData('reports')->keys()->all());

        foreach ($all as $report) {
            $this->get("/reports/{$report}")->assertOk()->assertSee('Apply')->assertSee('Reset')->assertDontSee('Tax Report');
            $this->get("/reports/{$report}/print".self::DECEMBER)->assertOk()->assertSee('01/12/2026 to 15/12/2026');
            $this->assertStringStartsWith('%PDF', $this->get("/reports/{$report}/pdf".self::DECEMBER)->assertOk()->getContent(), $report);

            $file = tempnam(sys_get_temp_dir(), 'x');
            file_put_contents($file, $this->get("/reports/{$report}/excel".self::DECEMBER)->assertOk()->getContent());
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($file), $report);
            $this->assertNotFalse(simplexml_load_string($zip->getFromName('xl/workbook.xml')), $report);
            for ($n = 1; $sheet = $zip->getFromName("xl/worksheets/sheet{$n}.xml"); $n++) {
                $this->assertNotFalse(simplexml_load_string($sheet), "{$report} sheet {$n}");
            }
            $zip->close();
            unlink($file);
        }

        $this->get('/reports/tax')->assertNotFound();
        $this->get('/reports/tax/excel')->assertNotFound();
    }

    public function test_another_business_sees_nothing_of_this_one(): void
    {
        $this->trading();
        $this->flushSession();
        $this->signedIn($this->registerBusiness());

        $this->assertSame(0, $this->cards('/reports/customers'.self::DECEMBER)['Owed to you now']);
        $this->assertSame(0, $this->cards('/reports/products'.self::DECEMBER)['Revenue']);
        $this->assertSame(0, $this->cards('/reports/inventory'.self::DECEMBER)['Closing stock value']);
        $this->assertSame(0, $this->cards('/reports/damaged'.self::DECEMBER)['Damaged crates']);
        $this->assertSame(0, $this->cards('/reports/staff'.self::DECEMBER)['Total sales']);
        $this->assertSame(0, $this->cards('/reports/purchases'.self::DECEMBER.'&supplier='.$this->supplier->id)['Purchases']);
        $this->get('/reports/purchases'.self::DECEMBER.'&supplier='.$this->supplier->id)->assertDontSee('Bottling Co');
    }
}
