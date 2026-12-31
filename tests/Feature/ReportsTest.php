<?php

namespace Tests\Feature;

use App\Models\BulkPrice;
use App\Models\Credit;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

/**
 * Daily, Sales, Expenses and Financial reports — spec Section 13. One busy fortnight, worked
 * out by hand, then checked against the reports, the screens and the records behind them.
 *
 * Crate of malt: ₦8,500 + 7.5% VAT = ₦9,137.50; its 24 bottles cost ₦7,200. Water: ₦150, costs ₦100.
 */
class ReportsTest extends TestCase
{
    private const CRATE = 913750;

    private const DECEMBER = '?from=2026-12-01&to=2026-12-15';

    private const TODAY = '?from=2026-12-15&to=2026-12-15';

    private User $owner;

    private Product $malt;

    private Product $water;

    private BulkPrice $crate;

    private Customer $buyer;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00', 'Africa/Lagos'));
        $this->owner = $this->registerBusiness();
        $bid = $this->owner->business_id;
        $this->malt = Product::create(['business_id' => $bid, 'name' => 'Malt 33cl', 'sku' => 'MALT', 'unit' => 'Bottle',
            'cost' => 30000, 'selling_price' => 40000, 'stock' => 960, 'allow_bulk_sale' => true]);
        $this->crate = BulkPrice::create(['business_id' => $bid, 'product_id' => $this->malt->id, 'bulk_unit' => 'Crate', 'units_per_bulk' => 24, 'price' => 850000]);
        $this->water = Product::create(['business_id' => $bid, 'name' => 'Water 75cl', 'sku' => 'WATER', 'unit' => 'Bottle',
            'cost' => 10000, 'selling_price' => 15000, 'stock' => 100]);
        $this->buyer = Customer::create(['business_id' => $bid, 'name' => 'Mama Nkechi', 'status' => 'active']);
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

    private function giveBack(Sale $sale, string $qty): void
    {
        $this->post('/sales/returns', ['sale' => $sale->id, 'token' => (string) Str::uuid(), 'qty' => [$sale->items->first()->id => $qty],
            'reason' => 'customer_cancelled', 'method' => 'Cash', 'confirm' => '1'])->assertSessionHasNoErrors();
    }

    private function spend(string $category, string $amount, string $date): void
    {
        $this->post('/expenses', ['token' => (string) Str::uuid(), 'category' => $category, 'amount' => $amount, 'expense_date' => $date, 'method' => 'Cash'])->assertSessionHasNoErrors();
    }

    private function fortnight(): void
    {
        $this->sell([], 2);                                                                                  // A: cash
        $b = $this->sell(['customer_id' => $this->buyer->id, 'method' => 'Credit Sale', 'amount_paid' => '5000'], 3); // B: credit
        $this->giveBack($b, '1');                                                                            //    1 crate back, off the debt
        $this->post('/credits/'.Credit::withoutGlobalScope('business')->where('sale_id', $b->id)->value('id').'/payments',
            ['token' => (string) Str::uuid(), 'amount' => '3000', 'method' => 'Bank Transfer'])->assertSessionHasNoErrors();
        $this->sell(['items' => [['type' => 'product', 'id' => $this->water->id, 'qty' => '10']], 'method' => 'Split Payment', // C: split, discounted
            'discount_type' => 'amount', 'discount_value' => '100', 'expected_total' => 150500,
            'payments' => [['method' => 'UBA', 'amount' => '1000'], ['method' => 'Cash', 'amount' => '505']]]);
        $d = $this->sell();                                                                                  // D: refunded
        $this->post("/sales/{$d->id}/refund", ['method' => 'Cash', 'reason' => 'Changed mind', 'confirm' => '1'])->assertSessionHasNoErrors();
        $e = $this->sell(['customer_id' => $this->buyer->id, 'method' => 'Credit Sale', 'amount_paid' => '0']); // E: cancelled unpaid
        $this->giveBack($e, '1');
        $this->sell(['sale_date' => '2026-11-20']);                                                          // F: last month
        $g = $this->sell(['method' => 'UBA'], 2);                                                           // G: paid, 1 crate back in cash
        $this->giveBack($g, '1');

        // A debt that is not a sale, part paid today.
        $this->post('/credits/debts', ['token' => (string) Str::uuid(), 'customer_id' => $this->buyer->id, 'amount' => '10000',
            'started_on' => '2026-12-15', 'description' => 'Old balance'])->assertSessionHasNoErrors();
        $this->post('/credits/'.Credit::withoutGlobalScope('business')->whereNull('sale_id')->value('id').'/payments',
            ['token' => (string) Str::uuid(), 'amount' => '2000', 'method' => 'Cash'])->assertSessionHasNoErrors();

        $this->spend('Transport', '500', '2026-12-15');
        $this->spend('Rent', '1000', '2026-12-01');
        $this->spend('Utilities', '300', '2026-11-10');
    }

    /** @return array<string, int|string> card label => value */
    private function cards(string $url): array
    {
        return collect($this->get($url)->assertOk()->viewData('cards'))->pluck('value', 'label')->all();
    }

    private function table(string $url, string $title): array
    {
        return collect($this->get($url)->assertOk()->viewData('tables'))->firstWhere('title', $title);
    }

    public function test_the_sales_report_reconciles_to_the_sales(): void
    {
        $this->fortnight();
        $url = '/reports/sales'.self::DECEMBER;
        $cards = $this->cards($url);

        $this->assertSame(7460500, $cards['Total sales (gross)']);
        $this->assertSame(2741250, $cards['Refunds and returns']);
        $this->assertSame(3691750, $cards['Net sales (cash received)']);
        $this->assertSame(1027500, $cards['Credit outstanding']);
        $this->assertSame(4, $cards['Total transactions']);
        $this->assertSame(1179813, $cards['Average sale']);
        $this->assertSame(10000, $cards['Total discount']);
        $this->assertSame(329250, $cards['Tax collected']);
        $this->assertSame(690000, $cards['Total profit']);
        $this->assertSame(0, $cards['Shipping (pass-through)']);
        // Gross, less what came back, is what was received plus what is still owed.
        $this->assertSame($cards['Total sales (gross)'] - $cards['Refunds and returns'], $cards['Net sales (cash received)'] + $cards['Credit outstanding']);

        $methods = $this->table($url, 'Payment method breakdown');
        $this->assertSame([['UBA', 1927500, 2], ['Cash', 1464250, 4], ['Bank Transfer', 300000, 1]], $methods['rows']);
        $this->assertSame($cards['Net sales (cash received)'], $methods['foot'][1]);

        $top = $this->table($url, 'Top selling products');
        $this->assertSame([[1, 'Malt 33cl', 4250000, 120.0, 'Bottle'], [2, 'Water 75cl', 140000, 10.0, 'Bottle']], $top['rows']);
        $this->assertSame(7460500 - 2741250 - 329250, $top['foot'][2], 'products add up to revenue');

        // The same figures as Sales History, and as the debts still open on these sales.
        $history = $this->get('/sales?from=2026-12-01&to=2026-12-15')->viewData('stats');
        $this->assertSame($history['total'], $cards['Total sales (gross)'] - $cards['Refunds and returns']);
        $this->assertSame($history['count'], $cards['Total transactions']);
        $this->assertSame((int) Credit::withoutGlobalScope('business')->owing()->whereNotNull('sale_id')->sum(\DB::raw(Credit::OUTSTANDING_SQL)), $cards['Credit outstanding']);

        $each = $this->table($url, 'Each sale');
        $this->assertCount(5, $each['rows']); // A B C D G; the cancelled one is left out
        $this->assertSame(690000, $each['foot'][10]);

        $this->assertSame(1, $this->cards('/reports/sales?from=2026-11-01&to=2026-11-30')['Total transactions']);
        $this->assertSame(1, $this->cards($url.'&status=partial')['Total transactions']);
        $this->assertSame(3, $this->cards($url.'&status=paid')['Total transactions']);
        $this->assertSame(0, $this->cards($url.'&status=unpaid')['Total transactions']);
        $this->assertSame(2, $this->cards($url.'&method=UBA')['Total transactions']);
        $this->assertSame(1, $this->cards($url.'&method=Credit+Sale')['Total transactions']);
    }

    public function test_the_financial_report_is_revenue_less_cost_and_expenses(): void
    {
        $this->fortnight();
        $url = '/reports/financial'.self::DECEMBER;
        $cards = $this->cards($url);

        $this->assertSame(
            ['Revenue' => 4390000, 'Cost of goods' => 3700000, 'Gross profit' => 690000, 'Expenses' => 150000, 'Damaged stock' => 0, 'Net profit' => 540000],
            $cards,
        );
        $lines = collect($this->table($url, 'Profit and loss')['rows'])->pluck(1, 0)->all();
        $this->assertSame(4719250, $lines['Sales, VAT included, less returns']);
        $this->assertSame(-329250, $lines['Less VAT']);
        $this->assertSame(-100000, $lines['Less expense: Rent']);
        $this->assertSame(540000, $lines['Net profit']);

        // Cost of goods from the sale lines themselves: quantity kept × cost price.
        $cost = Sale::withoutGlobalScope('business')->with('items')->where('status', 'completed')->where('sold_at', '>=', '2026-11-30 23:00:00')->get()
            ->flatMap->items->sum(fn ($i) => (int) round($i->unit_cost * ((float) $i->quantity - (float) $i->returned_quantity)));
        $this->assertSame($cost, $cards['Cost of goods']);
        $this->assertSame((int) Expense::withoutGlobalScope('business')->whereDate('expense_date', '>=', '2026-12-01')->sum('amount'), $cards['Expenses']);

        // The dashboard's profit for the month is the report's gross profit.
        $this->assertSame($cards['Gross profit'], $this->get('/dashboard')->viewData('stats')['sales']['month']['profit']);

        $both = $this->table('/reports/financial?from=2026-11-01&to=2026-12-15', 'By month');
        $this->assertSame(['November 2026', 'December 2026'], array_column($both['rows'], 0));
        $this->assertSame(540000, $both['rows'][1][6]);
        $this->assertSame($both['rows'][0][6] + 540000, $both['foot'][6]);
    }

    public function test_the_daily_report_shows_money_that_changed_hands_that_day(): void
    {
        $this->fortnight();
        $url = '/reports/daily'.self::TODAY;
        $cards = $this->cards($url);

        $this->assertSame(4719250, $cards['Sales']);
        $this->assertSame(4, $cards['Transactions']);
        $this->assertSame(3891750, $cards['Money received']); // includes ₦2,000 off the old debt
        $this->assertSame(1027500, $cards['Sold on credit, still owed']);
        $this->assertSame(50000, $cards['Expenses']);
        $this->assertSame(690000, $cards['Gross profit']);
        $this->assertSame(640000, $cards['Net profit']);
        $this->assertSame($cards['Money received'], $this->table($url, 'Payments by method')['foot'][4]);
        $this->assertSame($cards['Money received'], $this->get('/dashboard')->viewData('stats')['money']['today']['received']);
        $this->assertSame($cards, $this->cards('/reports/daily'), 'it opens on today');

        $this->assertSame(0, $this->cards('/reports/daily?from=2026-12-14&to=2026-12-14')['Money received']);
        $days = $this->table('/reports/daily'.self::DECEMBER, 'Day by day');
        $this->assertSame(['01/12/2026', '15/12/2026'], array_column($days['rows'], 0));
        $this->assertSame(540000, $days['foot'][7]);
    }

    public function test_a_later_return_and_damaged_stock_come_off_the_day_they_happen(): void
    {
        $sale = $this->sell([], 2);
        Carbon::setTestNow(Carbon::parse('2026-12-17 12:00', 'Africa/Lagos'));
        $this->signedIn($this->owner);
        $this->giveBack($sale, '1');
        $this->post('/damaged-stock', ['token' => (string) Str::uuid(), 'what' => "{$this->water->id}::", 'qty' => '3',
            'reason' => 'broken', 'damaged_on' => '2026-12-17', 'confirm' => '1'])->assertSessionHasNoErrors();

        $then = $this->cards('/reports/financial?from=2026-12-15&to=2026-12-15');
        $this->assertSame([1700000, 1440000, 0, 260000], [$then['Revenue'], $then['Cost of goods'], $then['Damaged stock'], $then['Net profit']]);
        $now = $this->cards('/reports/financial?from=2026-12-17&to=2026-12-17');
        $this->assertSame([-850000, -720000, 30000, -160000], [$now['Revenue'], $now['Cost of goods'], $now['Damaged stock'], $now['Net profit']]);
        $this->assertSame(0, $this->cards('/reports/sales?from=2026-12-17&to=2026-12-17')['Total transactions']);
        $this->assertSame(850000 - 720000, $this->cards('/reports/products?from=2026-12-15&to=2026-12-17')['Profit']);
        $this->assertSame(130000, $this->get('/dashboard')->viewData('stats')['sales']['month']['profit']);
    }

    public function test_the_expenses_report_reconciles_by_category_store_and_period(): void
    {
        $this->fortnight();
        $url = '/reports/expenses?from=2026-11-01&to=2026-12-15';

        $this->assertSame(['Total expenses' => 180000, 'Expense records' => 3, 'Average expense' => 60000, 'Biggest category' => 'Rent'], $this->cards($url));
        foreach (['By category' => 2, 'By store' => 2, 'By day' => 2, 'Each expense' => 5] as $title => $column) {
            $this->assertSame(180000, $this->table($url, $title)['foot'][$column], $title);
        }
        $this->assertSame(180000, (int) Expense::withoutGlobalScope('business')->sum('amount'));
        $this->assertSame(30000, $this->cards($url.'&category=Utilities')['Total expenses']);
        $this->assertSame(150000, $this->cards('/reports/expenses')['Total expenses'], 'it opens on this month');
        $this->assertNotNull($this->table('/reports/expenses?from=2026-01-01&to=2026-12-15', 'By month'));
    }

    public function test_vat_inclusive_and_exclusive_and_an_old_debt_is_not_revenue(): void
    {
        $this->malt->update(['selling_price' => 10750000, 'cost' => 8000000, 'stock' => 10]);
        app(Settings::class)->set($this->owner->business_id, 'tax_mode', 'inclusive');
        $this->sell(['items' => [['type' => 'product', 'id' => $this->malt->id, 'qty' => '1']], 'expected_total' => 10750000]);

        $this->assertSame(['Revenue' => 10000000, 'Cost of goods' => 8000000, 'Gross profit' => 2000000, 'Expenses' => 0, 'Damaged stock' => 0, 'Net profit' => 2000000], $this->cards('/reports/financial'));
        $this->assertSame(750000, $this->cards('/reports/sales')['Tax collected']);

        $this->post('/credits/debts', ['token' => (string) Str::uuid(), 'customer_id' => $this->buyer->id, 'amount' => '999',
            'started_on' => '2026-12-15', 'description' => 'Loan'])->assertSessionHasNoErrors();
        $this->assertSame(10000000, $this->cards('/reports/financial')['Revenue']);
        $this->assertSame(0, $this->cards('/reports/sales')['Credit outstanding']);
    }

    public function test_purchases_are_shown_beside_the_profit_not_in_it(): void
    {
        $supplier = Supplier::create(['business_id' => $this->owner->business_id, 'name' => 'Bottling Co']);
        $this->post('/purchases', ['token' => (string) Str::uuid(), 'supplier_id' => $supplier->id, 'purchase_date' => '2026-12-10', 'payment' => 'none',
            'items' => [['what' => "{$this->water->id}::", 'qty' => '50', 'cost' => '100']]])->assertSessionHasNoErrors();

        $url = '/reports/financial'.self::DECEMBER;
        $this->assertSame(0, $this->cards($url)['Net profit']);
        $memo = $this->table($url, 'Not counted in the profit above')['rows'];
        $this->assertSame((int) Purchase::withoutGlobalScope('business')->sum('total'), $memo[0][1]);
        $this->assertSame(500000, $memo[0][1]);
    }

    public function test_print_pdf_and_excel_carry_the_same_figures(): void
    {
        $this->fortnight();
        $this->get('/reports')->assertOk()->assertSee('VAT 7.5% Nigeria')->assertDontSee('IFRS')->assertDontSee('Audit Ready')->assertSee('Profit &amp; Loss', false)
            ->assertDontSee('Tax Report');
        $this->get('/reports/tax')->assertNotFound();

        foreach (['daily', 'sales', 'expenses', 'financial'] as $report) {
            $this->get("/reports/{$report}".self::DECEMBER)->assertOk()->assertSee('Apply')->assertDontSee('Excel');
            $this->get("/reports/{$report}/print".self::DECEMBER)->assertOk()->assertSee('01/12/2026 to 15/12/2026');

            $pdf = $this->get("/reports/{$report}/pdf".self::DECEMBER)->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF', $pdf->getContent(), $report);
            $this->assertStringContainsString("{$report}-report-2026-12-01-to-2026-12-15.pdf", $pdf->headers->get('Content-Disposition'));

            $path = tempnam(sys_get_temp_dir(), 'x');
            file_put_contents($path, $this->get("/reports/{$report}/excel".self::DECEMBER)->assertOk()->getContent());
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path));
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $this->assertNotFalse(simplexml_load_string($zip->getFromIndex($i)), $zip->getNameIndex($i));
            }
            if ($report === 'financial') {
                $this->assertStringContainsString('<v>5400</v>', $zip->getFromName('xl/worksheets/sheet1.xml')); // net profit, in naira
                $this->assertStringContainsString('Net profit', $zip->getFromName('xl/worksheets/sheet2.xml'));
            }
            $zip->close();
            unlink($path);
        }
        $this->assertDatabaseHas('activity_logs', ['module' => 'Reports', 'action' => 'export']);

        $this->get('/reports/sales?from=2026-12-10&to=2026-12-01')->assertSessionHasErrors('to');
        $this->get('/reports/sales?from=nonsense')->assertSessionHasErrors('from');
        $this->get('/reports/sales?status=lost')->assertSessionHasErrors('status');
    }

    public function test_who_may_see_reports_and_whose(): void
    {
        $this->fortnight();

        $this->flushSession();
        $this->signedIn($this->addMember($this->owner, 'Manager'));
        $this->assertSame(540000, $this->cards('/reports/financial'.self::DECEMBER)['Net profit']);

        foreach (['Accountant', 'Store Keeper', 'Staff'] as $role) {
            $this->flushSession();
            $this->signedIn($this->addMember($this->owner, $role));
            foreach (['/reports', '/reports/sales', '/reports/daily/pdf', '/reports/financial/excel'] as $url) {
                $this->get($url)->assertForbidden();
            }
        }

        $this->flushSession();
        $this->signedIn($this->registerBusiness());
        $this->assertSame(0, $this->cards('/reports/sales'.self::DECEMBER)['Total sales (gross)']);
        $this->assertSame(0, $this->cards('/reports/expenses'.self::DECEMBER)['Total expenses']);
        $this->assertSame(0, $this->cards('/reports/daily'.self::TODAY)['Money received']);
    }
}
