<?php

namespace Tests\Feature;

use App\Models\Credit;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The client's daily sheet as a report: old debt, sales, money by method, new debt and products, salesman by salesman. */
class SalesmenReportTest extends TestCase
{
    /** One bottle at ₦400.00 with 7.5% VAT. */
    private const BOTTLE = 43000;

    private User $owner;

    private Product $malt;

    private Customer $edwin;

    private Customer $ade;

    protected function setUp(): void
    {
        parent::setUp();
        $this->on('2026-12-14');
        $this->owner = $this->registerBusiness();
        $this->malt = Product::create(['business_id' => $this->owner->business_id, 'name' => 'Malt 33cl', 'sku' => 'MALT', 'unit' => 'Bottle',
            'cost' => 30000, 'selling_price' => 40000, 'stock' => 200]);
        [$this->edwin, $this->ade] = array_map(fn ($name) => Customer::create(['business_id' => $this->owner->business_id, 'name' => $name,
            'type' => 'salesman', 'status' => 'active']), ['Edwin', 'Ade']);
    }

    private function on(string $day): void
    {
        Carbon::setTestNow(Carbon::parse("$day 12:00", 'Africa/Lagos'));
    }

    private function sell(?Customer $who, int $bottles, array $over = []): Sale
    {
        $this->signedIn($this->owner)->postJson('/sales', array_merge([
            'token' => (string) Str::uuid(), 'customer_id' => $who?->id,
            'items' => [['type' => 'product', 'id' => $this->malt->id, 'qty' => (string) $bottles]],
            'expected_total' => self::BOTTLE * $bottles, 'method' => 'Cash',
        ], $over))->assertCreated();

        return Sale::withoutGlobalScope('business')->with('items', 'credit')->latest('id')->firstOrFail();
    }

    private function owing(Customer $who, int $bottles): Sale
    {
        return $this->sell($who, $bottles, ['method' => 'Credit Sale', 'amount_paid' => '0']);
    }

    private function pay(Credit $credit, string $naira, string $method): void
    {
        $this->signedIn($this->owner)->post("/credits/{$credit->id}/payments", ['token' => (string) Str::uuid(), 'amount' => $naira, 'method' => $method])
            ->assertSessionHasNoErrors();
    }

    private function sendBack(Sale $sale, int $bottles): void
    {
        $this->signedIn($this->owner)->post('/sales/returns', ['sale' => $sale->id, 'token' => (string) Str::uuid(),
            'qty' => [$sale->items->first()->id => (string) $bottles], 'reason' => 'customer_cancelled', 'method' => 'Cash', 'confirm' => '1'])
            ->assertSessionHasNoErrors();
    }

    private function report(string $query): array
    {
        return $this->signedIn($this->owner)->get("/reports/salesmen?$query")->assertOk()->viewData('tables');
    }

    /** A side by side table as [line => [column => value]]. */
    private function lines(array $tables, string $title): array
    {
        $table = collect($tables)->firstWhere('title', $title);
        $names = array_keys($table['columns']);

        return collect($table['rows'])->mapWithKeys(fn ($row) => [$row[0] => array_combine($names, $row)])->all();
    }

    private function owedNow(Customer $who): int
    {
        return (int) Credit::withoutGlobalScope('business')->where('customer_id', $who->id)->get()->sum(fn (Credit $c) => $c->outstanding());
    }

    public function test_each_salesman_account_adds_up_like_the_daily_sheet(): void
    {
        // Yesterday: Edwin took 10 on credit and paid part of it.
        $first = $this->owing($this->edwin, 10);
        $this->pay($first->credit, '1000', 'Cash');
        $yesterday = $this->owedNow($this->edwin);

        // Today: more on credit, a cash sale, money by transfer for the old debt, and bottles sent back.
        $this->on('2026-12-15');
        $second = $this->owing($this->edwin, 5);
        $this->sell($this->edwin, 2);
        $this->pay($first->credit, '500', 'Bank Transfer');
        $this->sendBack($second, 1);
        $this->sell($this->ade, 4, ['method' => 'Bank Transfer']);
        $this->sell(null, 1);

        $tables = $this->report('from=2026-12-15&to=2026-12-15');
        $account = $this->lines($tables, 'Salesman accounts');
        $this->assertSame($yesterday, $account['Old debt']['Edwin']);
        $this->assertSame(self::BOTTLE * 7, $account['Sales']['Edwin']);
        $this->assertSame(self::BOTTLE, $account['Less returns']['Edwin']);
        $this->assertSame(self::BOTTLE * 2, $account['Paid: Cash']['Edwin']);
        $this->assertSame(50000, $account['Paid: Bank Transfer']['Edwin']);
        $this->assertSame($this->owedNow($this->edwin), $account['New debt']['Edwin']);
        $this->assertSame(0, $account['New debt']['Ade']);
        $this->assertSame(self::BOTTLE * 12, $account['Sales']['Total']);
        $this->assertSame($this->owedNow($this->edwin), $account['New debt']['Total']);

        $products = $this->lines($tables, 'Products bought');
        $this->assertEquals(6, $products['Malt 33cl (Bottle)']['Edwin'], '5 + 2 less 1 sent back');
        $this->assertEquals(4, $products['Malt 33cl (Bottle)']['Ade']);
        $this->assertEquals(11, $products['Malt 33cl (Bottle)']['Total']);

        // Both days together start from nothing owed and end at the same figure.
        $both = $this->lines($this->report('from=2026-12-14&to=2026-12-15'), 'Salesman accounts');
        $this->assertSame(0, $both['Old debt']['Edwin']);
        $this->assertSame($this->owedNow($this->edwin), $both['New debt']['Edwin']);

        // One salesman on their own.
        $one = $this->report("from=2026-12-15&to=2026-12-15&salesman={$this->edwin->id}");
        $this->assertSame(['Account', 'Edwin', 'Total'], array_keys(collect($one)->firstWhere('title', 'Salesman accounts')['columns']));
        $bought = collect($one)->firstWhere('title', 'Products bought');
        $this->assertEquals([['Malt 33cl', 6.0, 'Bottle', 240000]], $bought['rows']);
        $this->assertFalse(collect($one)->firstWhere('title', 'Sales one by one')['excelOnly']);
        $days = collect($one)->firstWhere('title', 'Day by day');
        $this->assertSame($this->owedNow($this->edwin), $days['rows'][0][6]);

        $this->get('/reports/salesmen')->assertSee('This week')->assertSee('This year')->assertSee('All salesmen');
        foreach (['print', 'pdf', 'excel'] as $way) {
            $this->get("/reports/salesmen/$way?from=2026-01-01&to=2026-12-15")->assertOk();
        }
    }

    public function test_debts_written_down_and_refunds_are_carried_correctly(): void
    {
        $this->signedIn($this->owner)->post('/credits/debts', ['token' => (string) Str::uuid(), 'customer_id' => $this->ade->id, 'amount' => '9000',
            'paid' => '1000', 'started_on' => '2026-12-14'])->assertSessionHasNoErrors();
        $sale = $this->owing($this->ade, 3);

        $this->on('2026-12-15');
        $this->signedIn($this->owner)->post("/sales/{$sale->id}/refund", ['reason' => 'Wrong order', 'confirm' => '1'])->assertSessionHasNoErrors();

        $day = $this->lines($this->report('from=2026-12-15&to=2026-12-15'), 'Salesman accounts');
        $this->assertSame(800000 + self::BOTTLE * 3, $day['Old debt']['Ade']);
        $this->assertSame(800000, $day['New debt']['Ade']);

        $both = $this->lines($this->report('from=2026-12-14&to=2026-12-15'), 'Salesman accounts');
        $this->assertSame(800000, $both['Other debts written down']['Ade']);
        $this->assertSame(800000, $both['New debt']['Ade']);

        // Later, it is simply old debt.
        $this->on('2026-12-20');
        $later = $this->lines($this->report('from=2026-12-20&to=2026-12-20'), 'Salesman accounts');
        $this->assertSame(800000, $later['Old debt']['Ade']);
    }

    public function test_only_those_who_see_the_whole_team_can_open_it(): void
    {
        $this->signedIn($this->addMember($this->owner, 'Manager'))->get('/reports/salesmen')->assertOk();
        $this->signedIn($this->addMember($this->owner, 'Store Keeper'))->get('/reports/salesmen')->assertForbidden();
        $this->signedIn($this->owner)->get('/reports')->assertSee('Salesmen Report');
    }
}
