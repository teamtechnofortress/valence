<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Register;
use App\Models\Sale;
use App\Models\TaxRate;
use App\Models\User;
use App\Services\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Cash Register — spec Sections 8, 21 and 23. */
class CashRegisterTest extends TestCase
{
    private User $owner;

    private User $cashier;

    private Product $water;

    protected function setUp(): void
    {
        parent::setUp();
        $this->day(1);
        $this->owner = $this->registerBusiness();
        $this->cashier = $this->addMember($this->owner, 'Cashier');
        // ₦100.00 with no tax rate, so drawer sums stay readable.
        TaxRate::withoutGlobalScope('business')->where('business_id', $this->owner->business_id)->update(['is_default' => false]);
        $this->water = Product::create(['business_id' => $this->owner->business_id, 'name' => 'Water', 'sku' => 'WTR',
            'cost' => 5000, 'selling_price' => 10000, 'stock' => 1000]);
    }

    private function day(int $day): void
    {
        Carbon::setTestNow(Carbon::parse("2026-12-0{$day} 09:00", 'Africa/Lagos'));
    }

    private function sell(int $bottles, string $method = 'Cash', ?User $by = null): Sale
    {
        $this->signedIn($by ?? $this->cashier)->postJson('/sales', [
            'token' => (string) Str::uuid(),
            'items' => [['type' => 'product', 'id' => $this->water->id, 'qty' => (string) $bottles]],
            'expected_total' => 10000 * $bottles,
            'method' => $method,
        ])->assertCreated();

        return Sale::withoutGlobalScope('business')->with('items')->latest('id')->firstOrFail();
    }

    private function openWith(string $float): Register
    {
        $this->signedIn($this->cashier)->post('/registers/open', ['opening_float' => $float])->assertSessionHasNoErrors();

        return $this->current();
    }

    private function current(): Register
    {
        return Register::withoutGlobalScope('business')->where('business_id', $this->owner->business_id)->latest('id')->firstOrFail();
    }

    private function close(Register $register, string $counted, ?User $by = null)
    {
        return $this->signedIn($by ?? $this->cashier)->from("/registers/{$register->id}/close")
            ->post("/registers/{$register->id}/close", ['counted' => $counted, 'confirm' => '1']);
    }

    private function move(Register $register, string $type, string $amount): void
    {
        $this->signedIn($this->cashier)->post("/registers/{$register->id}/cash", ['type' => $type, 'amount' => $amount, 'note' => 'Diesel'])
            ->assertSessionHasNoErrors();
    }

    // ---- Section 23 ----------------------------------------------------------

    public function test_blind_close_reveals_variance_only_after_the_count_is_entered(): void
    {
        $register = $this->openWith('1,000');
        $this->sell(3);                      // + ₦300 cash
        $this->sell(2, 'Card');              // not cash
        $this->move($register, 'paid_in', '50');
        $this->move($register, 'paid_out', '120');
        $expected = '₦1,230.00';             // 1,000 + 300 + 50 − 120

        // Nothing before the count tells the cashier what to expect.
        foreach (['/registers', '/registers/history', "/registers/{$register->id}/close"] as $page) {
            $this->signedIn($this->cashier)->get($page)->assertOk()->assertDontSee($expected);
        }
        $this->assertNull($this->signedIn($this->cashier)->get('/registers')->viewData('summary'));
        $this->signedIn($this->cashier)->get("/registers/{$register->id}")->assertRedirect('/registers');

        $this->close($register, '1200')->assertRedirect("/registers/{$register->id}");
        $this->signedIn($this->cashier)->get("/registers/{$register->id}")->assertOk()
            ->assertSee($expected)->assertSee('₦1,200.00')->assertSee('-₦30.00')->assertSee('Short ₦30.00');

        $register->refresh();
        $this->assertSame([123000, 120000, -3000, 'closed'], [$register->expected, $register->counted, $register->variance, $register->status]);
    }

    public function test_next_day_opens_at_yesterdays_counted_close(): void
    {
        $first = $this->openWith('450');
        $this->close($first, '450')->assertSessionHasNoErrors();

        $this->day(2);
        $this->signedIn($this->cashier)->get('/registers')->assertSee('It will open with <b>₦450.00</b>', false);
        $this->signedIn($this->cashier)->post('/registers/open', ['opening_float' => '9999'])->assertSessionHasNoErrors();
        $second = $this->current();
        $this->assertSame(45000, $second->opening_float, 'a typed figure cannot replace the carried one');

        $this->sell(5);                      // ₦500 more
        $this->close($second, '950');
        $this->assertSame([95000, 0], [$second->fresh()->expected, $second->fresh()->variance]);

        $this->day(3);
        $this->sell(1);                      // opening by selling carries over too
        $this->assertSame(95000, $this->current()->opening_float);
    }

    public function test_it_is_the_counted_cash_that_carries_over_not_the_expected(): void
    {
        $register = $this->openWith('450');
        $this->close($register, '400');
        $this->signedIn($this->cashier)->post('/registers/open');

        $this->assertSame(40000, $this->current()->opening_float);
    }

    // ---- First day -----------------------------------------------------------

    public function test_the_first_day_needs_a_float_typed_by_hand(): void
    {
        $this->signedIn($this->cashier)->post('/registers/open')->assertSessionHasErrors('opening_float');
        $this->assertSame(0, Register::withoutGlobalScope('business')->count());

        $this->openWith('0');                // an empty drawer is a valid answer
        $this->assertSame(0, $this->current()->opening_float);
        $this->signedIn($this->cashier)->post('/registers/open', ['opening_float' => '5'])->assertSessionHasErrors('register');
    }

    public function test_a_sale_before_any_float_asks_for_it_once_and_blocks_closing(): void
    {
        $this->sell(2);
        $register = $this->current();
        $this->assertNull($register->opening_float);

        $this->signedIn($this->cashier)->get('/registers')->assertSee('Enter the opening float');
        $this->signedIn($this->cashier)->get("/registers/{$register->id}/close")->assertRedirect('/registers');
        $this->close($register, '200')->assertSessionHasErrors('counted');

        $this->signedIn($this->cashier)->post("/registers/{$register->id}/float", ['opening_float' => '100'])->assertSessionHasNoErrors();
        $this->signedIn($this->cashier)->post("/registers/{$register->id}/float", ['opening_float' => '900'])->assertSessionHasErrors('opening_float');
        $this->assertSame(10000, $register->fresh()->opening_float);

        $this->close($register, '300');
        $this->assertSame(0, $register->fresh()->variance);
    }

    // ---- Figures -------------------------------------------------------------

    public function test_supervisor_sees_expected_methods_and_transactions_while_open(): void
    {
        $register = $this->openWith('100');
        $sale = $this->sell(3);
        $this->sell(2, 'Card');
        $this->move($register, 'paid_out', '25');

        $page = $this->signedIn($this->owner)->get('/registers')->assertOk()
            ->assertSee($sale->number)->assertSee($this->cashier->name)->assertSee('Cash paid out')->assertSee('Diesel');
        $summary = $page->viewData('summary');
        $this->assertSame(10000 + 30000 - 2500, $summary['expected']);
        $this->assertSame(50000, $summary['totalSales']);
        $this->assertSame(['Cash' => 30000, 'Card' => 20000], $summary['methods']->pluck('net', 'method')->all());

        $this->close($register, '375', $this->owner);
        $this->signedIn($this->owner)->get('/registers/history')->assertOk()
            ->assertSee('₦500.00')->assertSee('₦375.00')->assertSee('Balanced');
    }

    public function test_cash_handed_back_lowers_expected_cash(): void
    {
        $register = $this->openWith('100');
        $sale = $this->sell(3);
        $this->signedIn($this->owner)->post("/sales/{$sale->id}/refund", ['method' => 'Cash', 'reason' => 'x', 'confirm' => '1'])
            ->assertSessionHasNoErrors();

        $this->close($register, '100');
        $this->assertSame([10000, 0], [$register->fresh()->expected, $register->fresh()->variance]);
    }

    // ---- Guards --------------------------------------------------------------

    public function test_a_closed_register_cannot_be_changed_and_new_money_goes_to_a_new_one(): void
    {
        $register = $this->openWith('100');
        $this->close($register, '100');

        $this->close($register, '500')->assertSessionHasErrors('register');
        $this->signedIn($this->cashier)->post("/registers/{$register->id}/cash", ['type' => 'paid_in', 'amount' => '5', 'note' => 'x'])
            ->assertSessionHasErrors('register');
        $this->assertSame(10000, $register->fresh()->counted);

        $this->sell(1);
        $this->assertNotSame($register->id, $this->current()->id);
        $this->assertSame(0, $register->entries()->withoutGlobalScope('business')->count());
    }

    public function test_bad_amounts_are_refused(): void
    {
        $register = $this->openWith('100');

        foreach (['', '-5', 'abc', '1.234'] as $bad) {
            $this->close($register, $bad)->assertSessionHasErrors('counted');
        }
        foreach (['0', '-5'] as $bad) {
            $this->signedIn($this->cashier)->post("/registers/{$register->id}/cash", ['type' => 'paid_out', 'amount' => $bad, 'note' => 'x'])
                ->assertSessionHasErrors('amount');
        }
        $this->signedIn($this->cashier)->post("/registers/{$register->id}/cash", ['type' => 'paid_out', 'amount' => '5'])
            ->assertSessionHasErrors('note');
        $this->signedIn($this->cashier)->post("/registers/{$register->id}/close", ['counted' => '100'])->assertSessionHasErrors('confirm');
        $this->assertSame('open', $register->fresh()->status);
    }

    public function test_permissions_and_the_setting_are_enforced_on_the_server(): void
    {
        $register = $this->openWith('100');
        $keeper = $this->addMember($this->owner, 'Store Keeper');

        $this->signedIn($keeper)->get('/registers')->assertForbidden();
        $this->close($register, '100', $keeper)->assertForbidden();
        $this->signedIn($this->addMember($this->owner, 'Staff'))->get('/registers/history')->assertForbidden();

        app(Settings::class)->set($this->owner->business_id, 'cash_register', false);
        $this->signedIn($this->owner)->get('/registers')->assertOk()->assertSee('switched off');
        $this->close($register, '100', $this->owner)->assertForbidden();
    }

    public function test_another_business_cannot_see_or_touch_the_register(): void
    {
        $register = $this->openWith('100');
        $other = $this->registerBusiness();

        $this->signedIn($other)->get('/registers')->assertSee('The register is closed');
        $this->signedIn($other)->get("/registers/{$register->id}/close")->assertNotFound();
        $this->close($register, '1', $other)->assertNotFound();
        $this->assertSame('open', $register->fresh()->status);
    }
}
