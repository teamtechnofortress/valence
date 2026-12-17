<?php

namespace Tests\Feature;

use App\Models\Credit;
use App\Models\Customer;
use App\Models\CustomerField;
use App\Models\CustomerGroup;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Customers — spec Sections 11, 16 (custom fields) and 23. */
class CustomersTest extends TestCase
{
    private User $owner;

    private Product $water;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->registerBusiness();
        $this->water = Product::create(['business_id' => $this->owner->business_id, 'name' => 'Water', 'sku' => 'WTR',
            'cost' => 5000, 'selling_price' => 10000, 'stock' => 1000]);
    }

    private function add(array $over = []): Customer
    {
        $this->signedIn($this->owner)->post('/customers', $over + ['name' => 'Mama Nkechi', 'type' => 'salesman'])
            ->assertSessionHasNoErrors()->assertRedirect();

        return Customer::withoutGlobalScope('business')->latest('id')->firstOrFail();
    }

    private function sell(Customer $buyer, string $method = 'Credit Sale'): TestResponse
    {
        return $this->signedIn($this->owner)->postJson('/sales', [
            'token' => (string) Str::uuid(),
            'items' => [['type' => 'product', 'id' => $this->water->id, 'qty' => '2']],
            'expected_total' => 21500, // ₦200.00 + 7.5% VAT
            'customer_id' => $buyer->id,
            'method' => $method,
            'amount_paid' => $method === 'Credit Sale' ? '0' : '',
        ]);
    }

    private function names(string $query): array
    {
        return $this->signedIn($this->owner)->get('/customers?'.$query)->assertOk()
            ->viewData('customers')->pluck('name')->all();
    }

    private function csv(string $content): TestResponse
    {
        return $this->signedIn($this->owner)->from('/customers')
            ->post('/customers/import', ['file' => UploadedFile::fake()->createWithContent('c.csv', $content)]);
    }

    private function field(array $over): CustomerField
    {
        $this->signedIn($this->owner)->post('/settings-customer-fields', $over)->assertSessionHasNoErrors();

        return CustomerField::withoutGlobalScope('business')->latest('id')->firstOrFail();
    }

    // ---- Section 23 ----------------------------------------------------------

    public function test_customers_and_salesmen_are_listed_on_separate_tabs(): void
    {
        $this->add(['name' => 'Sam Salesman']);
        $this->add(['name' => 'Chief Okoro', 'type' => 'customer']);

        $this->assertSame(['Sam Salesman'], $this->names(''));
        $this->assertSame(['Chief Okoro'], $this->names('tab=customers'));
        $this->get('/customers?tab=customers')->assertSee('Total customers')->assertSee('Add Customer')->assertDontSee('Import from Excel');
        $this->get('/customers/create?type=customer')->assertSee('Add Customer')->assertSee('value="customer"', false);
    }

    public function test_a_blocked_customer_cannot_get_a_new_credit_sale_and_keeps_history(): void
    {
        $buyer = $this->add();
        $this->sell($buyer)->assertCreated();

        $this->signedIn($this->owner)->post("/customers/{$buyer->id}/block", ['blocked' => 1])->assertRedirect();
        $this->assertSame('blocked', $buyer->fresh()->status);

        $this->sell($buyer)->assertStatus(422)->assertJsonFragment(['Mama Nkechi is blocked and cannot buy on credit.']);
        $this->assertSame(1, Sale::withoutGlobalScope('business')->count());
        $this->assertSame(1, Credit::withoutGlobalScope('business')->count());

        // History stays, and cash is still welcome.
        $number = Sale::withoutGlobalScope('business')->first()->number;
        $this->signedIn($this->owner)->get("/customers/{$buyer->id}")->assertOk()->assertSee($number)->assertSee('₦215.00')->assertSee('Blocked');
        $this->sell($buyer, 'Cash')->assertCreated();

        $this->signedIn($this->owner)->post("/customers/{$buyer->id}/block", ['blocked' => 0]);
        $this->sell($buyer)->assertCreated();
    }

    // ---- Record ---------------------------------------------------------------

    public function test_a_customer_is_added_with_every_detail_and_edited(): void
    {
        $this->signedIn($this->owner)->post('/customers/groups', ['name' => 'Wholesale'])->assertSessionHasNoErrors();
        $group = CustomerGroup::withoutGlobalScope('business')->firstOrFail();

        $customer = $this->add(['phone' => '0803 123 4567', 'email' => 'mama@example.test', 'address' => '4 Broad Street', 'group_id' => $group->id]);
        $this->assertSame(['+2348031234567', 'CUS-'.str_pad((string) $customer->id, 6, '0', STR_PAD_LEFT), $group->id, 'active'],
            [$customer->phone, $customer->code, $customer->group_id, $customer->status]);

        $this->signedIn($this->owner)->put("/customers/{$customer->id}", ['name' => 'Mama N.', 'type' => 'salesman', 'phone' => '09031234567'])
            ->assertSessionHasNoErrors();
        $customer->refresh();
        $this->assertSame(['Mama N.', 'salesman', '+2349031234567', $group->id], [$customer->name, $customer->type, $customer->phone, $customer->group_id]);

        $this->signedIn($this->owner)->post('/customers', ['name' => '', 'type' => 'x', 'phone' => '123', 'email' => 'no'])
            ->assertSessionHasErrors(['name', 'type', 'phone', 'email']);
    }

    public function test_a_customer_added_at_the_till_also_gets_an_id(): void
    {
        $this->signedIn($this->owner)->postJson('/pos/customers', ['name' => 'Till Person'])->assertCreated();

        $this->assertStringStartsWith('CUS-', Customer::withoutGlobalScope('business')->firstOrFail()->code);
    }

    public function test_search_finds_by_name_phone_email_or_id(): void
    {
        $nkechi = $this->add(['phone' => '08031234567', 'email' => 'nk@example.test']);
        $this->add(['name' => 'Baba Tunde', 'phone' => '07069999999']);

        foreach (['q=nkec', 'q=0803+123', 'q=%2B2348031234567', 'q=nk@example', 'q='.$nkechi->code] as $query) {
            $this->assertSame(['Mama Nkechi'], $this->names($query), $query);
        }
        $this->assertSame([], $this->names('q=nobody'));
    }

    public function test_status_and_group_filters_and_the_cards(): void
    {
        $group = CustomerGroup::create(['business_id' => $this->owner->business_id, 'name' => 'VIP']);
        $owing = $this->add(['name' => 'Owing One', 'group_id' => $group->id]);
        $this->sell($owing)->assertCreated();
        $blocked = $this->add(['name' => 'Blocked One']);
        $this->signedIn($this->owner)->post("/customers/{$blocked->id}/block", ['blocked' => 1]);
        $this->add(['name' => 'Good One']);
        $this->add(['name' => 'Emeka', 'type' => 'salesman']);

        // One list: everyone on it is a salesman.
        $this->assertSame(['Blocked One', 'Emeka', 'Good One', 'Owing One'], $this->names(''));
        $this->assertSame(['Emeka', 'Good One', 'Owing One'], $this->names('status=active'));
        $this->assertSame(['Owing One'], $this->names('status=credit'));
        $this->assertSame(['Blocked One'], $this->names('status=blocked'));
        $this->assertSame(['Owing One'], $this->names('group='.$group->id));

        $stats = $this->signedIn($this->owner)->get('/customers')->viewData('stats');
        $this->assertSame(['total' => 4, 'active' => 3, 'withCredit' => 1, 'outstanding' => 21500], $stats);
    }

    public function test_outstanding_follows_returns_from_the_one_ledger(): void
    {
        $buyer = $this->add();
        $this->sell($buyer)->assertCreated();
        $sale = Sale::withoutGlobalScope('business')->with('items')->firstOrFail();
        $this->signedIn($this->owner)->post('/sales/returns', ['sale' => $sale->id, 'token' => (string) Str::uuid(),
            'qty' => [$sale->items->first()->id => '1'], 'reason' => 'customer_cancelled', 'confirm' => '1'])->assertSessionHasNoErrors();

        $list = $this->signedIn($this->owner)->get('/customers')->viewData('customers');
        $this->assertSame(10750, (int) $list->first()->outstanding);
        $this->assertSame(10750, $this->signedIn($this->owner)->get("/customers/{$buyer->id}")->viewData('outstanding'));
        $this->assertSame(10750, $this->signedIn($this->owner)->get('/dashboard')->viewData('stats')['debt']['total']);
    }

    // ---- Groups ---------------------------------------------------------------

    public function test_groups_are_renamed_and_only_an_empty_one_is_deleted(): void
    {
        $this->signedIn($this->owner)->post('/customers/groups', ['name' => 'Bars']);
        $group = CustomerGroup::withoutGlobalScope('business')->firstOrFail();
        $this->signedIn($this->owner)->post('/customers/groups', ['name' => 'Bars'])->assertSessionHasErrors('name');
        $this->signedIn($this->owner)->put("/customers/groups/{$group->id}", ['name' => 'Bars & Hotels'])->assertSessionHasNoErrors();
        $customer = $this->add(['group_id' => $group->id]);

        $this->signedIn($this->owner)->delete("/customers/groups/{$group->id}")->assertSessionHasErrors('group');
        $customer->update(['group_id' => null]);
        $this->signedIn($this->owner)->delete("/customers/groups/{$group->id}")->assertSessionHasNoErrors();
        $this->assertSame(0, CustomerGroup::withoutGlobalScope('business')->count());
    }

    // ---- Custom fields --------------------------------------------------------

    public function test_custom_fields_are_validated_listed_and_printed(): void
    {
        $area = $this->field(['label' => 'Area', 'type' => 'dropdown', 'options' => 'Ikeja, Yaba', 'is_required' => 1, 'show_on_list' => 1, 'print_on_receipt' => 1]);
        $since = $this->field(['label' => 'Since', 'type' => 'date']);

        $this->signedIn($this->owner)->post('/customers', ['name' => 'A', 'type' => 'customer', 'custom' => [$area->id => '']])->assertSessionHasErrors("custom.{$area->id}");
        $this->signedIn($this->owner)->post('/customers', ['name' => 'A', 'type' => 'customer', 'custom' => [$area->id => 'Lekki', $since->id => 'soon']])
            ->assertSessionHasErrors(["custom.{$area->id}", "custom.{$since->id}"]);

        $customer = $this->add(['custom' => [$area->id => 'Yaba', $since->id => '2026-01-31']]);
        $this->signedIn($this->owner)->get('/customers')->assertSee('Area')->assertSee('Yaba');
        $this->signedIn($this->owner)->get("/customers/{$customer->id}")->assertSee('31/01/2026');
        $this->sell($customer, 'Cash')->assertCreated();
        $sale = Sale::withoutGlobalScope('business')->firstOrFail();
        $this->signedIn($this->owner)->get("/sales/{$sale->id}/receipt")->assertSeeInOrder(['Area', 'Yaba'])->assertDontSee('Since:');

        $this->signedIn($this->owner)->post('/settings-customer-fields', ['label' => 'phone', 'type' => 'text'])->assertSessionHasErrors('label');
        $this->signedIn($this->owner)->post('/settings-customer-fields', ['label' => 'Size', 'type' => 'dropdown'])->assertSessionHasErrors('options');
        $this->signedIn($this->owner)->get('/settings/customer_fields')->assertOk()->assertSee('Ikeja, Yaba');
    }

    // ---- CSV ------------------------------------------------------------------

    public function test_csv_import_adds_new_rows_creates_groups_and_skips_known_ones(): void
    {
        $area = $this->field(['label' => 'Area', 'type' => 'text']);
        $this->add(['name' => 'Already Here', 'phone' => '08031234567']);

        $this->csv("Name,Type,Phone,Email,Address,Group,Status,Area\n"
            ."Ada,customer,08051112222,ada@example.test,1 Road,Bars,active,Yaba\n"
            ."Emeka,Salesman,,,,bars,blocked,\n"
            ."Someone Else,,0803 123 4567,,,,,\n"
            ."ada,,08051112222,,,,,\n")
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Imported 2 customer(s). Skipped 2 already on file.');

        $ada = Customer::withoutGlobalScope('business')->where('name', 'Ada')->firstOrFail();
        $this->assertSame(['+2348051112222', 'Yaba', 'salesman'], [$ada->phone, $ada->custom[$area->id], $ada->type]); // whatever the file says
        $emeka = Customer::withoutGlobalScope('business')->where('name', 'Emeka')->firstOrFail();
        $this->assertSame(['salesman', 'blocked', $ada->group_id], [$emeka->type, $emeka->status, $emeka->group_id]);
        $this->assertSame(1, CustomerGroup::withoutGlobalScope('business')->count());
    }

    public function test_a_csv_with_a_bad_row_imports_nothing(): void
    {
        $this->csv("Name,Phone,Group\nGood,,New Group\n,08031234567,\nBad Phone,123,\n")->assertSessionHasErrors('file');

        $this->assertSame(0, Customer::withoutGlobalScope('business')->count());
        $this->assertSame(0, CustomerGroup::withoutGlobalScope('business')->count());
        $this->signedIn($this->owner)->get('/customers/import/template')->assertOk();
    }

    // ---- Access ---------------------------------------------------------------

    public function test_roles_are_enforced_on_the_server(): void
    {
        $buyer = $this->add();
        $this->sell($buyer)->assertCreated();
        $cashier = $this->addMember($this->owner, 'Accountant');

        $this->signedIn($cashier)->get('/customers')->assertOk()->assertDontSee('Outstanding credit');
        $this->signedIn($cashier)->get("/customers/{$buyer->id}")->assertOk()->assertDontSee('Credit history');
        $this->signedIn($cashier)->post('/customers', ['name' => 'By Cashier', 'type' => 'customer'])->assertRedirect();
        $this->signedIn($cashier)->put("/customers/{$buyer->id}", ['name' => 'x', 'type' => 'customer'])->assertForbidden();
        $this->signedIn($cashier)->post("/customers/{$buyer->id}/block", ['blocked' => 1])->assertForbidden();
        $this->signedIn($cashier)->post('/settings-customer-fields', ['label' => 'x', 'type' => 'text'])->assertForbidden();

        $this->signedIn($this->addMember($this->owner, 'Store Keeper'))->get('/customers')->assertForbidden();
        $this->signedIn($this->addMember($this->owner, 'Staff'))->post('/customers', ['name' => 'x', 'type' => 'customer'])->assertForbidden();
        $this->assertSame('active', $buyer->fresh()->status);
    }

    public function test_another_business_sees_and_touches_nothing(): void
    {
        $group = CustomerGroup::create(['business_id' => $this->owner->business_id, 'name' => 'Mine']);
        $buyer = $this->add(['group_id' => $group->id]);
        $other = $this->registerBusiness();
        $this->flushSession(); // the "Mama Nkechi added" banner belongs to the first business's visit

        $this->signedIn($other)->get('/customers?tab=all')->assertOk()->assertDontSee('Mama Nkechi')->assertDontSee('Mine');
        $this->signedIn($other)->get("/customers/{$buyer->id}")->assertNotFound();
        $this->signedIn($other)->post("/customers/{$buyer->id}/block", ['blocked' => 1])->assertNotFound();
        $this->signedIn($other)->delete("/customers/groups/{$group->id}")->assertNotFound();
        $this->signedIn($other)->post('/customers', ['name' => 'x', 'type' => 'customer', 'group_id' => $group->id])->assertSessionHasErrors('group_id');
    }

    public function test_the_form_stops_at_address_and_saving_it_keeps_the_rest(): void
    {
        $group = CustomerGroup::create(['business_id' => $this->owner->business_id, 'name' => 'Island']);
        $customer = $this->add(['group_id' => $group->id]);

        $this->signedIn($this->owner)->get("/customers/{$customer->id}/edit")->assertOk()->assertSee('Address')
            ->assertDontSee('Price group')->assertDontSee('Salesman who serves them');
        $this->put("/customers/{$customer->id}", ['name' => 'New Name', 'type' => 'customer'])->assertSessionHasNoErrors();
        $this->assertSame($group->id, $customer->fresh()->group_id);
    }
}
