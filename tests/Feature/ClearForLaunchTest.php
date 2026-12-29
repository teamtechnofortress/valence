<?php

namespace Tests\Feature;

use App\Console\Commands\ClearForLaunchCommand;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The clean slate before launch clears what the client listed and leaves everything else. */
class ClearForLaunchTest extends TestCase
{
    private const QUESTION = 'Back up the database first. To go on, type the business name exactly';

    private function tryThingsOut(User $owner): void
    {
        $product = Product::create(['business_id' => $owner->business_id, 'name' => 'Malt', 'sku' => 'MALT', 'unit' => 'Cases',
            'selling_price' => 850000, 'cost' => 720000, 'stock' => 50]);
        $nbc = Supplier::create(['business_id' => $owner->business_id, 'name' => 'NBC']);
        $edwin = Customer::create(['business_id' => $owner->business_id, 'name' => 'Edwin', 'type' => 'salesman', 'status' => 'active', 'store_credit' => 5000]);
        $items = [['type' => 'product', 'id' => $product->id, 'qty' => '4']];

        $this->signedIn($owner);
        $this->postJson('/sales', ['token' => (string) Str::uuid(), 'items' => $items, 'customer_id' => $edwin->id,
            'method' => 'Credit Sale', 'amount_paid' => '0', 'expected_total' => 3655000])->assertCreated();
        $this->postJson('/pos/saved', ['items' => $items])->assertCreated();
        $this->post('/purchases', ['token' => (string) Str::uuid(), 'supplier_id' => $nbc->id, 'purchase_date' => now('Africa/Lagos')->toDateString(),
            'payment' => 'none', 'items' => [['what' => "{$product->id}::", 'qty' => '5', 'cost' => '7000']]])->assertSessionHasNoErrors();
        $sale = Sale::withoutGlobalScope('business')->where('business_id', $owner->business_id)->firstOrFail();
        $this->post('/sales/returns', ['sale' => $sale->id, 'token' => (string) Str::uuid(), 'qty' => [$sale->items()->first()->id => '1'],
            'reason' => 'customer_cancelled', 'method' => 'Cash', 'confirm' => '1'])->assertSessionHasNoErrors();
        $this->post('/sales/returns', ['sale' => $sale->id, 'token' => (string) Str::uuid(), 'action' => 'hold',
            'qty' => [$sale->items()->first()->id => '1'], 'confirm' => '1'])->assertSessionHasNoErrors();
    }

    public function test_it_clears_what_was_listed_and_keeps_the_rest(): void
    {
        $other = $this->registerBusiness();
        $this->tryThingsOut($other);
        $owner = $this->registerBusiness();
        $this->tryThingsOut($owner);
        auth()->logout();

        $count = fn (string $table, User $of) => DB::table($table)->where('business_id', $of->business_id)->count();
        $cleared = collect(ClearForLaunchCommand::CLEAR)->flatten()->all();
        $kept = ['products', 'customers', 'users', 'roles', 'settings', 'suppliers', 'stores', 'categories'];
        $keptBefore = collect($kept)->mapWithKeys(fn ($t) => [$t => $count($t, $owner)])->all();
        $theirsBefore = collect($cleared)->mapWithKeys(fn ($t) => [$t => $count($t, $other)])->all();
        $this->assertGreaterThan(0, $count('sales', $owner));
        $this->assertGreaterThan(0, $count('credits', $owner));
        $this->assertGreaterThan(0, $count('sale_returns', $owner));
        $this->assertGreaterThan(0, $count('held_loads', $owner));
        $this->assertGreaterThan(0, $count('saved_sales', $owner));
        $this->assertGreaterThan(0, $count('purchases', $owner));
        $stock = (float) Product::withoutGlobalScope('business')->where('business_id', $owner->business_id)->value('stock');

        $business = Business::find($owner->business_id);
        $this->artisan('valence:clear-for-launch')->assertFailed(); // two businesses: say which
        $this->artisan('valence:clear-for-launch', ['--business' => $business->code])->expectsQuestion(self::QUESTION, 'no')->assertFailed();
        $this->assertGreaterThan(0, $count('sales', $owner));

        $this->artisan('valence:clear-for-launch', ['--business' => $business->code])->expectsQuestion(self::QUESTION, $business->name)->assertSuccessful();

        foreach ($cleared as $table) {
            // Only the note that the clean-up happened is written afterwards.
            $this->assertSame($table === 'activity_logs' ? 1 : 0, $count($table, $owner), "{$table} should be empty");
        }
        foreach ($kept as $table) {
            $this->assertSame($keptBefore[$table], $count($table, $owner), "{$table} should be kept");
        }
        $this->assertSame($theirsBefore, collect($cleared)->mapWithKeys(fn ($t) => [$t => $count($t, $other)])->all(), 'another business is untouched');
        $this->assertSame($stock, (float) Product::withoutGlobalScope('business')->where('business_id', $owner->business_id)->value('stock'), 'stock figures are left as they are');
        $this->assertSame('Edwin', Customer::withoutGlobalScope('business')->where('business_id', $owner->business_id)->value('name'));
        $this->assertSame(0, Customer::withoutGlobalScope('business')->where('business_id', $owner->business_id)->value('store_credit'));
    }
}
