<?php

namespace Tests\Feature;

use App\Console\Commands\ClearTestDataCommand;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Services\InvoiceAccounts;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Before real use starts, everything tried out is cleared; logins and set-up stay. */
class ClearTestDataTest extends TestCase
{
    /** A little of everything that links to something else. */
    private function tryThingsOut(User $owner): void
    {
        $product = Product::create(['business_id' => $owner->business_id, 'name' => 'Malt', 'sku' => 'MALT', 'unit' => 'Cases',
            'selling_price' => 850000, 'cost' => 720000, 'stock' => 50]);
        $nbc = Supplier::create(['business_id' => $owner->business_id, 'name' => 'NBC']);
        $boss = Customer::create(['business_id' => $owner->business_id, 'name' => 'Edwin', 'type' => 'salesman', 'status' => 'active']);
        $buyer = Customer::create(['business_id' => $owner->business_id, 'name' => 'Shop', 'status' => 'active', 'salesman_id' => $boss->id]);
        $items = [['type' => 'product', 'id' => $product->id, 'qty' => '2']];

        $this->signedIn($owner);
        $this->postJson('/sales', ['token' => (string) Str::uuid(), 'items' => $items, 'customer_id' => $buyer->id,
            'method' => 'Credit Sale', 'amount_paid' => '0', 'expected_total' => 1827500])->assertCreated();
        $this->postJson('/pos/saved', ['items' => $items])->assertCreated();
        $this->post('/purchases', ['token' => (string) Str::uuid(), 'supplier_id' => $nbc->id, 'purchase_date' => now('Africa/Lagos')->toDateString(),
            'payment' => 'none', 'items' => [['what' => "{$product->id}::", 'qty' => '5', 'cost' => '7000']]])->assertSessionHasNoErrors();
    }

    public function test_every_business_table_is_either_cleared_or_kept(): void
    {
        $tables = collect(Schema::getTables(Schema::getCurrentSchemaName()))->pluck('name')
            ->filter(fn ($t) => Schema::hasColumn($t, 'business_id'))->sort()->values()->all();

        $this->assertSame($tables, collect([...ClearTestDataCommand::CLEAR, ...ClearTestDataCommand::KEEP])->sort()->values()->all());
    }

    public function test_it_empties_one_business_and_keeps_logins_and_settings(): void
    {
        Storage::fake('local');
        $other = $this->registerBusiness();
        $this->tryThingsOut($other);
        $owner = $this->registerBusiness();
        $accountant = $this->addMember($owner, 'Accountant');
        $this->tryThingsOut($owner);

        // What the client said is real: logins, business details, bank accounts and logo.
        $this->signedIn($owner)->put('/settings/business', ['name' => 'Valence Enterprises', 'type' => 'Wholesale', 'store_name' => 'Valence',
            'street' => 'Pipeline Road', 'logo' => UploadedFile::fake()->image('logo.png', 100, 100)])->assertSessionHasNoErrors();
        $this->put('/invoices/payment-accounts', ['accounts' => [['name' => 'Valence Drinks', 'number' => '8123456789', 'bank' => 'Moniepoint']]])->assertSessionHasNoErrors();
        $logo = Business::find($owner->business_id)->logoUrl();
        $details = Business::find($owner->business_id)->only('name', 'street', 'code');
        $access = fn () => DB::table('role_permissions')->count();
        $permissions = $access();
        auth()->logout();
        $business = Business::find($owner->business_id);
        $count = fn (string $table, User $of) => DB::table($table)->where('business_id', $of->business_id)->count();
        $theirs = collect(ClearTestDataCommand::CLEAR)->mapWithKeys(fn ($t) => [$t => $count($t, $other)])->all();
        $kept = collect(ClearTestDataCommand::KEEP)->mapWithKeys(fn ($t) => [$t => $count($t, $owner)])->all();
        $question = 'Back up the database first. To go on, type the business name exactly';

        $this->artisan('valence:clear-test-data')->assertFailed(); // two businesses: say which
        $this->artisan('valence:clear-test-data', ['--business' => $business->code])->expectsQuestion($question, 'no')->assertFailed();
        $this->assertSame(1, $count('sales', $owner));

        $this->artisan('valence:clear-test-data', ['--business' => $business->code])->expectsQuestion($question, $business->name)->assertSuccessful();

        foreach (ClearTestDataCommand::CLEAR as $table) {
            // Left behind on purpose: the "Special Event" salesman and the note that it was cleared.
            $this->assertSame(in_array($table, ['customers', 'activity_logs'], true) ? 1 : 0, $count($table, $owner), $table);
            $this->assertSame($theirs[$table], $count($table, $other), "other business: $table");
        }
        foreach ($kept as $table => $before) {
            $this->assertSame($before, $count($table, $owner), $table);
        }
        $after = Business::find($owner->business_id);
        $this->assertSame($details, $after->only('name', 'street', 'code'));
        $this->assertSame($logo, $after->logoUrl());
        $this->assertFileExists(public_path(ltrim($logo, '/')));
        $this->assertSame('8123456789', app(InvoiceAccounts::class)->all($owner->business_id)['Moniepoint - Valence 1']['number']);
        $this->assertSame($permissions, $access());
        $this->assertTrue(Auth::validate(['email' => $accountant->email, 'password' => self::PASSWORD]));
        unlink(public_path(ltrim($logo, '/'))); // the test's own picture
        $this->assertSame('Special Event', DB::table('customers')->where('business_id', $owner->business_id)->value('name'));
        $this->signedIn($owner->fresh())->get('/dashboard')->assertOk();
        $this->get('/reports/salesmen')->assertOk();
    }
}
