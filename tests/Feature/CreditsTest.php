<?php

namespace Tests\Feature;

use App\Models\Credit;
use App\Models\CreditPayment;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Register;
use App\Models\RegisterEntry;
use App\Models\Sale;
use App\Models\User;
use App\Services\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Credit Sales & Debts — spec Sections 8, 21 and 23. */
class CreditsTest extends TestCase
{
    /** Two bottles at ₦100.00 with 7.5% VAT. */
    private const SALE = 21500;

    private User $owner;

    private Product $water;

    private Customer $buyer;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-01 09:00', 'Africa/Lagos'));
        $this->owner = $this->registerBusiness();
        $this->water = Product::create(['business_id' => $this->owner->business_id, 'name' => 'Water', 'sku' => 'WTR',
            'cost' => 5000, 'selling_price' => 10000, 'stock' => 100]);
        $this->buyer = Customer::create(['business_id' => $this->owner->business_id, 'name' => 'Mama Nkechi', 'type' => 'salesman', 'status' => 'active', 'phone' => '+2348031234567']);
    }

    private function creditSale(string $deposit = '0'): Credit
    {
        $this->signedIn($this->owner)->postJson('/sales', [
            'token' => (string) Str::uuid(),
            'items' => [['type' => 'product', 'id' => $this->water->id, 'qty' => '2']],
            'expected_total' => self::SALE,
            'customer_id' => $this->buyer->id,
            'method' => 'Credit Sale',
            'amount_paid' => $deposit,
        ])->assertCreated();

        return Credit::withoutGlobalScope('business')->latest('id')->firstOrFail();
    }

    private function debt(array $over = []): TestResponse
    {
        return $this->signedIn($this->owner)->from('/credits/debts/create')->post('/credits/debts', array_merge([
            'token' => (string) Str::uuid(),
            'customer_id' => $this->buyer->id,
            'amount' => '5,000',
            'started_on' => '2026-12-01',
            'description' => 'Old balance from the book',
        ], $over));
    }

    private function pay(Credit $credit, string $amount, array $over = [], ?User $by = null): TestResponse
    {
        return $this->signedIn($by ?? $this->owner)->from("/credits/{$credit->id}")->post("/credits/{$credit->id}/payments", array_merge([
            'token' => (string) Str::uuid(), 'amount' => $amount, 'method' => 'Cash',
        ], $over));
    }

    private function cards(): array
    {
        return $this->signedIn($this->owner)->get('/credits')->assertOk()->viewData('cards');
    }

    private function dashboard(): array
    {
        return $this->signedIn($this->owner)->get('/dashboard')->assertOk()->viewData('stats');
    }

    private function stock(): float
    {
        return (float) Product::withoutGlobalScope('business')->find($this->water->id)->stock;
    }

    private function revenue(): int
    {
        return (int) $this->signedIn($this->owner)->get('/sales')->assertOk()->viewData('stats')['total'];
    }

    // ---- Section 23 ----------------------------------------------------------

    public function test_a_credit_sale_creates_an_outstanding_balance(): void
    {
        $credit = $this->creditSale();

        $this->assertSame(self::SALE, $credit->outstanding());
        $this->assertSame('2026-12-31', $credit->due_date->toDateString());
        $this->assertSame('2026-12-01', $credit->started_on->toDateString());
        $cards = $this->cards();
        $this->assertSame([self::SALE, self::SALE, 0, 0, self::SALE], [$cards['total'], $cards['outstanding'], $cards['collected'], $cards['debts'], $cards['owed']]);
        $this->signedIn($this->owner)->get('/credits')->assertSee($credit->sale->number)->assertSee('Mama Nkechi');
    }

    public function test_a_part_payment_reduces_the_balance_everywhere(): void
    {
        $credit = $this->creditSale();
        $this->pay($credit, '100')->assertSessionHasNoErrors()->assertSessionHas('success', 'Payment recorded. ₦115.00 still owed.');
        $left = self::SALE - 10000;

        $this->assertSame($left, $credit->fresh()->outstanding());
        // Credit Sales
        $cards = $this->cards();
        $this->assertSame([self::SALE, $left, 10000, $left], [$cards['total'], $cards['outstanding'], $cards['collected'], $cards['owed']]);
        $this->signedIn($this->owner)->get("/credits/{$credit->id}")->assertSee('₦115.00')->assertSee('Part paid');
        // Customers: list, cards, record
        $page = $this->signedIn($this->owner)->get('/customers');
        $this->assertSame($left, (int) $page->viewData('customers')->first()->outstanding);
        $this->assertSame($left, $page->viewData('stats')['outstanding']);
        $this->assertSame($left, $this->signedIn($this->owner)->get("/customers/{$this->buyer->id}")->viewData('outstanding'));
        // Dashboard: debt and money received
        $stats = $this->dashboard();
        $this->assertSame($left, $stats['debt']['total']);
        $this->assertSame(10000, $stats['money']['month']['received']);
        $this->assertSame(10000, $stats['money']['allTime']);
        // Sale page, history, receipt, debtors list
        $this->signedIn($this->owner)->get("/sales/{$credit->sale_id}")->assertSee('Paid later')->assertSee('₦115.00');
        $this->signedIn($this->owner)->get('/sales')->assertSee('Owing ₦115.00');
        $this->signedIn($this->owner)->get("/sales/{$credit->sale_id}/receipt")->assertSee('₦115.00');
        $this->assertStringContainsString('115,0,115', $this->sheetText($this->signedIn($this->owner)->get('/credits/debtors.xlsx')->assertOk()->getContent()));
        $this->assertSame('partial', Sale::withoutGlobalScope('business')->find($credit->sale_id)->payment_status);
        // The money is in the register.
        $this->assertSame(10000, (int) RegisterEntry::where('type', 'debt_payment')->sum('amount'));
    }

    public function test_paying_the_rest_settles_it_in_full(): void
    {
        $credit = $this->creditSale('15');
        $this->pay($credit, '100');
        $this->pay($credit, '100')->assertSessionHas('success', 'Payment recorded — this sale is settled in full');

        $this->assertSame([0, 'closed'], [$credit->fresh()->outstanding(), $credit->fresh()->status]);
        $this->assertSame('paid', Sale::withoutGlobalScope('business')->find($credit->sale_id)->payment_status);
        $this->assertSame(0, $this->cards()['owed']);
        $this->assertSame(self::SALE, $this->dashboard()['money']['allTime']);
        $this->assertSame(self::SALE, $this->revenue(), 'paying a debt is not a second sale');
        $this->pay($credit, '1')->assertSessionHasErrors('amount');
    }

    public function test_a_standalone_debt_touches_no_stock_and_no_revenue(): void
    {
        $this->debt(['paid' => '1000'])->assertSessionHasNoErrors()->assertRedirect();
        $credit = Credit::withoutGlobalScope('business')->firstOrFail();

        $this->assertSame(100.0, $this->stock());
        $this->assertSame(0, Sale::withoutGlobalScope('business')->count());
        $this->assertSame(0, $this->revenue());
        $stats = $this->dashboard();
        $this->assertSame([0, 0, 0], [$stats['sales']['month']['revenue'], $stats['sales']['month']['profit'], $stats['sales']['transactions']]);
        $this->assertSame(0, $stats['money']['allTime'], 'what was paid before it was written down is not money received now');
        $this->assertSame(0, RegisterEntry::count());
        $this->assertSame(400000, $stats['debt']['total']);

        $cards = $this->cards();
        $this->assertSame([0, 0, 400000, 400000], [$cards['total'], $cards['outstanding'], $cards['debts'], $cards['owed']]);
        $this->assertSame(400000, $this->signedIn($this->owner)->get("/customers/{$this->buyer->id}")->viewData('outstanding'));

        // Paying it is money in, still not revenue.
        $this->pay($credit, '4000')->assertSessionHas('success', 'Payment recorded — this debt is settled in full');
        $this->assertSame(400000, $this->dashboard()['money']['allTime']);
        $this->assertSame(0, $this->revenue());
        $this->assertSame(100.0, $this->stock());
        $this->assertSame($credit->reference().' · Mama Nkechi', RegisterEntry::first()->note);
        $this->signedIn($this->owner)->get('/registers')->assertSee('Cash debt payments')->assertSee($credit->reference());
    }

    // ---- Cards and filters ---------------------------------------------------

    public function test_overdue_and_due_today(): void
    {
        $this->debt(['amount' => '50', 'started_on' => '2026-10-01']); // due 31/10: overdue
        $this->debt(['amount' => '70', 'started_on' => '2026-11-01']); // due today (01/12)
        $this->debt(['amount' => '90']);

        $cards = $this->cards();
        $this->assertSame([21000, 5000, 7000], [$cards['owed'], $cards['overdue'], $cards['dueToday']]);
        $amounts = fn (string $query) => $this->signedIn($this->owner)->get('/credits?'.$query)->viewData('credits')->pluck('amount_owed')->sort()->values()->all();
        $this->assertSame([5000], $amounts('status=overdue'));
        $this->assertSame([7000, 9000], $amounts('from=2026-11-01'));
        $this->assertSame([7000], $amounts('min=60&max=80'));
        $this->assertSame([5000, 7000, 9000], $amounts('q=nkechi&status=unpaid'));
        $this->assertSame([], $amounts('status=settled'));
        $this->assertCount(1, $amounts('q=book&to=2026-10-31'));
        $this->signedIn($this->owner)->get('/credits?min=abc')->assertRedirect('/credits');
    }

    public function test_returns_and_refunds_still_balance_after_a_payment(): void
    {
        $credit = $this->creditSale();
        $this->pay($credit, '100');
        $sale = Sale::with(['items'])->withoutGlobalScope('business')->find($credit->sale_id);
        // One bottle back (₦107.50) comes off the ₦115.00 still owed.
        $this->signedIn($this->owner)->post('/sales/returns', ['sale' => $sale->id, 'token' => (string) Str::uuid(),
            'qty' => [$sale->items->first()->id => '1'], 'reason' => 'customer_cancelled', 'confirm' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(750, $credit->fresh()->outstanding());
        $cards = $this->cards();
        $this->assertSame([self::SALE, 750, 10000, 10750], [$cards['total'], $cards['outstanding'], $cards['collected'], $cards['returned']]);

        $second = $this->creditSale();
        $this->pay($second, '50');
        $this->signedIn($this->owner)->post("/sales/{$second->sale_id}/refund", ['method' => 'Cash', 'reason' => 'x', 'confirm' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(0, $second->fresh()->outstanding());
        $this->assertSame(10000, $this->dashboard()['money']['allTime'], 'the ₦50 went back');
        $this->pay($second, '1')->assertSessionHasErrors('amount');
    }

    // ---- Guards --------------------------------------------------------------

    public function test_bad_payments_and_debts_are_refused(): void
    {
        $credit = $this->creditSale();
        foreach (['0', '-5', 'abc', '215.01'] as $bad) {
            $this->pay($credit, $bad)->assertSessionHasErrors('amount');
        }
        $this->pay($credit, '10', ['method' => 'Store Credit'])->assertSessionHasErrors('method');
        $this->assertSame(0, CreditPayment::withoutGlobalScope('business')->count());

        $this->debt(['amount' => '0'])->assertSessionHasErrors('amount');
        $this->debt(['paid' => '6000'])->assertSessionHasErrors('paid');
        $this->debt(['started_on' => '2026-12-02'])->assertSessionHasErrors('started_on');
        $this->debt(['customer_id' => ''])->assertSessionHasErrors('customer_id');
        $this->assertSame(1, Credit::withoutGlobalScope('business')->count());
    }

    public function test_the_same_form_sent_twice_records_once(): void
    {
        $token = (string) Str::uuid();
        $this->debt(['token' => $token]);
        $this->debt(['token' => $token])->assertSessionHasNoErrors();
        $credit = Credit::withoutGlobalScope('business')->firstOrFail();
        $this->pay($credit, '100', ['token' => 'pay-1']);
        $this->pay($credit, '100', ['token' => 'pay-1'])->assertSessionHasNoErrors();

        $this->assertSame(1, Credit::withoutGlobalScope('business')->count());
        $this->assertSame(10000, $credit->fresh()->amount_paid);
    }

    public function test_an_authorization_code_is_required_when_switched_on(): void
    {
        $credit = $this->creditSale();
        app(Settings::class)->set($this->owner->business_id, 'auth_enabled', true);
        app(Settings::class)->set($this->owner->business_id, 'auth_credit_payment', true);

        $this->signedIn($this->owner)->get("/credits/{$credit->id}")->assertSee('Authorization code');
        $this->pay($credit, '10')->assertSessionHasErrors('auth_code');
        $this->assertSame(0, $credit->fresh()->amount_paid);
    }

    public function test_roles_and_tenancy_are_enforced_on_the_server(): void
    {
        $credit = $this->creditSale();
        foreach (['Accountant', 'Store Keeper', 'Staff'] as $role) {
            $user = $this->addMember($this->owner, $role);
            $this->signedIn($user)->get('/credits')->assertForbidden();
            $this->signedIn($user)->get('/credits/debtors.xlsx')->assertForbidden();
            $this->pay($credit, '10', [], $user)->assertForbidden();
        }

        $other = $this->registerBusiness();
        $this->signedIn($other)->get("/credits/{$credit->id}")->assertNotFound();
        $this->pay($credit, '10', [], $other)->assertNotFound();
        $this->signedIn($other)->post('/credits/debts', ['token' => 'x', 'customer_id' => $this->buyer->id, 'amount' => '5', 'started_on' => '2026-12-01'])
            ->assertSessionHasErrors('customer_id');
        $this->assertStringNotContainsString('Mama', $this->sheetText($this->signedIn($other)->get('/credits/debtors.xlsx')->getContent()));
        $this->assertSame(0, $credit->fresh()->amount_paid);
        $this->assertSame(0, Register::withoutGlobalScope('business')->where('business_id', $other->business_id)->count());
    }
}
