<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\BulkPrice;
use App\Models\Credit;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Service;
use App\Models\StockCount;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Team, per-member Transactions, the Roles list and Activity Logs — spec Section 15. */
class TeamAndLogsTest extends TestCase
{
    private User $owner;

    private User $cashier;

    private User $manager;

    private User $keeper;

    private Product $malt;

    private BulkPrice $crate;

    private Customer $buyer;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00', 'Africa/Lagos'));
        $this->owner = $this->registerBusiness();
        $this->cashier = $this->addMember($this->owner, 'Accountant');
        $this->manager = $this->addMember($this->owner, 'Manager');
        $this->keeper = $this->addMember($this->owner, 'Store Keeper');
        $bid = $this->owner->business_id;
        $this->malt = Product::create(['business_id' => $bid, 'name' => 'Malt 33cl', 'sku' => 'MALT', 'unit' => 'Bottle',
            'cost' => 30000, 'selling_price' => 40000, 'stock' => 960, 'allow_bulk_sale' => true]);
        $this->crate = BulkPrice::create(['business_id' => $bid, 'product_id' => $this->malt->id, 'bulk_unit' => 'Crate', 'units_per_bulk' => 24, 'price' => 850000]);
        $this->buyer = Customer::create(['business_id' => $bid, 'name' => 'Mama Nkechi', 'status' => 'active']);
    }

    private function sell(array $over = [], int $crates = 1): Sale
    {
        $this->postJson('/sales', array_merge([
            'token' => (string) Str::uuid(),
            'items' => [['type' => 'product', 'id' => $this->malt->id, 'bulk_id' => $this->crate->id, 'qty' => (string) $crates]],
            'expected_total' => 913750 * $crates,
            'method' => 'Cash',
        ], $over))->assertCreated();

        return Sale::withoutGlobalScope('business')->with('items')->latest('id')->firstOrFail();
    }

    /** @return string[] "Module: action" for every entry, oldest first */
    private function logged(): array
    {
        return ActivityLog::withoutGlobalScope('business')->where('business_id', $this->owner->business_id)->orderBy('id')->get()
            ->map(fn ($l) => "{$l->module}: {$l->action}")->all();
    }

    private function entry(string $module, string $action): ActivityLog
    {
        return ActivityLog::withoutGlobalScope('business')->where('business_id', $this->owner->business_id)
            ->where('module', $module)->where('action', $action)->latest('id')->firstOrFail();
    }

    /** The cashier sells, and the owner does one of each thing the log must keep. */
    private function aBusyDay(): void
    {
        $this->post('/login', ['identifier' => $this->cashier->email, 'password' => self::PASSWORD])->assertRedirect();
        $first = $this->sell([], 2);
        $credit = $this->sell(['customer_id' => $this->buyer->id, 'method' => 'Credit Sale', 'amount_paid' => '0']);
        $this->post('/logout');

        $this->post('/login', ['identifier' => $this->owner->email, 'password' => 'wrong-password']);
        $this->signedIn($this->owner);
        app(Settings::class)->set($this->owner->business_id, 'price_override', true);
        $this->sell(['items' => [['type' => 'product', 'id' => $this->malt->id, 'qty' => '1', 'price' => '350']], 'expected_total' => 37625]);
        $this->post('/sales/returns', ['sale' => $first->id, 'token' => (string) Str::uuid(), 'qty' => [$first->items->first()->id => '1'],
            'reason' => 'customer_cancelled', 'method' => 'Cash', 'confirm' => '1'])->assertSessionHasNoErrors();
        $this->post("/sales/{$this->sell()->id}/refund", ['method' => 'Cash', 'reason' => 'Changed mind', 'confirm' => '1'])->assertSessionHasNoErrors();
        $this->post('/credits/'.Credit::withoutGlobalScope('business')->where('sale_id', $credit->id)->value('id').'/payments',
            ['token' => (string) Str::uuid(), 'amount' => '1000', 'method' => 'Cash'])->assertSessionHasNoErrors();
        $supplier = Supplier::create(['business_id' => $this->owner->business_id, 'name' => 'Bottling Co']);
        $this->post('/purchases', ['token' => (string) Str::uuid(), 'supplier_id' => $supplier->id, 'purchase_date' => '2026-12-15', 'payment' => 'none',
            'items' => [['what' => "{$this->malt->id}::", 'qty' => '10', 'cost' => '300']]])->assertSessionHasNoErrors();
        $this->post('/stock-reconciliation', ['token' => (string) Str::uuid(), 'action' => 'save', 'counted' => ["{$this->malt->id}:" => '800']])->assertSessionHasNoErrors();
        $count = StockCount::withoutGlobalScope('business')->latest('id')->firstOrFail();
        if ($count->status === 'pending') {
            $this->post("/stock-adjustments/{$count->id}/approve")->assertSessionHasNoErrors();
        }
        $this->put('/settings/sales_pos', ['display_mode' => 'grid', 'enabled_payment_methods' => ['Cash']])->assertSessionHasNoErrors();
        $this->put('/roles/'.$this->role($this->owner, 'Accountant')->id, ['permissions' => ['sales.create', 'sales.complete', 'sales.view']])->assertSessionHasNoErrors();
    }

    public function test_the_log_captures_everything_on_the_list(): void
    {
        $this->aBusyDay();
        $logged = $this->logged();

        foreach (['Auth: sign-in', 'Auth: sign-out', 'Auth: sign-in failed', 'Sales: create', 'Sales: price change', 'Sales: refund',
            'Credit: payment', 'Purchases: create', 'Stock Adjustments: create', 'Stock Adjustments: approve', 'Settings: update', 'Roles: update'] as $expected) {
            $this->assertContains($expected, $logged);
        }
        $sale = $this->entry('Sales', 'create');
        $this->assertSame($this->owner->id, $sale->user_id);
        $this->assertNotNull($sale->ip_address);
        $this->assertStringContainsString('sold at ₦350.00 instead of ₦400.00', $this->entry('Sales', 'price change')->description);
        $this->assertStringContainsString('removed:', $this->entry('Roles', 'update')->description);
    }

    public function test_changing_a_price_is_logged_with_the_old_and_new_figures(): void
    {
        $this->signedIn($this->owner);
        $form = ['name' => 'Malt 33cl', 'sku' => 'MALT', 'unit' => 'Bottle', 'cost' => '300', 'selling_price' => '450', 'stock' => '960', 'status' => 'active',
            'allow_bulk_sale' => '1', 'bulk_unit' => ['Crate'], 'units_per_bulk' => ['24'], 'bulk_price' => ['9,000']];
        $this->put("/products/{$this->malt->id}", $form)->assertSessionHasNoErrors();
        $this->assertSame('Malt 33cl (MALT): selling price ₦400.00 → ₦450.00; Crate of 24 price ₦8,500.00 → ₦9,000.00', $this->entry('Products', 'price change')->description);

        // Saving without touching a price adds no price entry.
        $this->put("/products/{$this->malt->id}", $form)->assertSessionHasNoErrors();
        $this->assertSame(1, ActivityLog::withoutGlobalScope('business')->where('action', 'price change')->count());

        $service = Service::create(['business_id' => $this->owner->business_id, 'name' => 'Delivery', 'price' => 50000]);
        $this->put("/services/{$service->id}", ['name' => 'Delivery', 'price' => '750', 'status' => 'active'])->assertSessionHasNoErrors();
        $this->assertSame('Delivery: price ₦500.00 → ₦750.00', $this->entry('Services', 'price change')->description);

        $this->postJson('/pos/customers', ['name' => 'Till Buyer'])->assertCreated();
        $this->assertStringContainsString('Till Buyer', $this->entry('Customers', 'create')->description);
    }

    public function test_the_log_page_filters_by_user_action_module_date_and_search(): void
    {
        $this->aBusyDay();
        // An older entry, to be left out by the date filter.
        ActivityLog::create(['business_id' => $this->owner->business_id, 'user_id' => $this->keeper->id, 'action' => 'create', 'module' => 'Brands',
            'status' => 'success', 'description' => 'Added brand Old One', 'created_at' => '2026-11-01 10:00:00']);
        $this->signedIn($this->owner);
        $shown = fn (string $query) => collect($this->get('/logs'.$query)->assertOk()->viewData('logs')->items());
        $total = ActivityLog::withoutGlobalScope('business')->where('business_id', $this->owner->business_id)->count();

        $this->assertSame($total, $this->get('/logs')->viewData('stats')['logs']);
        $this->assertSame(4, $this->get('/logs')->viewData('stats')['users']);
        $this->assertSame([$this->cashier->id], $shown('?user='.$this->cashier->id)->pluck('user_id')->unique()->values()->all());
        $this->assertSame(['refund'], $shown('?action=refund')->pluck('action')->unique()->values()->all());
        $this->assertSame(['Roles'], $shown('?module=Roles')->pluck('module')->unique()->values()->all());
        $this->assertSame(['Added brand Old One'], $shown('?from=2026-11-01&to=2026-11-01')->pluck('description')->all());
        $this->assertFalse($shown('?from=2026-12-15')->contains('description', 'Added brand Old One'));
        $this->assertSame(['Added brand Old One'], $shown('?q=Old+One')->pluck('description')->all());
        $this->assertCount(0, $shown('?q=%25nothing'));
        $this->assertCount($shown('?user='.$this->cashier->id)->count(), $shown('?q='.urlencode($this->cashier->name))->where('user_id', $this->cashier->id));
        $this->get('/logs?from=nonsense&user=abc')->assertOk();
        $this->get('/logs')->assertSee('Activity Logs')->assertSee('Users Status')->assertSee('15/12/2026 12:00');
    }

    public function test_the_csv_carries_the_filtered_entries_and_is_safe_to_open(): void
    {
        $this->signedIn($this->owner);
        $this->post('/brands', ['name' => '=HYPERLINK("x")'])->assertSessionHasNoErrors();
        ActivityLog::create(['action' => 'create', 'module' => 'Sales', 'status' => 'success', 'description' => '=1+1', 'user_id' => $this->owner->id]);

        $response = $this->get('/logs/export?module=Sales')->assertOk();
        $this->assertStringContainsString('spreadsheetml', $response->headers->get('Content-Type'));
        $lines = array_values(array_filter(explode("\n", $this->sheetText($response->getContent()))));
        $this->assertStringContainsString('Date,User,Status,Action,Module,Description,IP Address', $lines[0]);
        $this->assertCount(2, $lines);
        $this->assertStringContainsString('=1+1', $lines[1]);
        $this->assertStringContainsString('module: Sales', $this->entry('Activity Logs', 'export')->description);
    }

    public function test_users_status_shows_who_is_online_and_signing_out_ends_it(): void
    {
        $this->post('/login', ['identifier' => $this->cashier->email, 'password' => self::PASSWORD]);
        $this->get('/sales/create')->assertOk();
        $this->assertTrue($this->cashier->fresh()->isOnline());
        $this->signedIn($this->owner)->get('/logs?tab=users')->assertOk()->assertSee($this->cashier->name);
        $this->assertSame(2, $this->get('/logs')->viewData('stats')['online']);

        $this->signedIn($this->cashier->fresh())->post('/logout');
        $this->assertFalse($this->cashier->fresh()->isOnline());
        $this->signedIn($this->owner);
        $this->assertSame(1, $this->get('/logs')->viewData('stats')['online']);
        $this->get('/users')->assertSeeInOrder([$this->cashier->name, 'Offline']);
    }

    public function test_coming_back_with_keep_me_signed_in_is_logged(): void
    {
        $this->post('/login', ['identifier' => $this->owner->email, 'password' => self::PASSWORD, 'remember' => '1']);
        $user = $this->owner->fresh();
        $cookie = "{$user->id}|{$user->remember_token}|{$user->password}";
        $this->flushSession();
        Auth::forgetGuards();

        $this->withCookie(Auth::guard()->getRecallerName(), $cookie)->get('/dashboard')->assertOk();
        $this->assertSame('Signed in (kept signed in on this device)', $this->entry('Auth', 'sign-in')->description);
    }

    public function test_only_those_with_the_permission_see_the_log_and_only_their_own_business(): void
    {
        $this->aBusyDay();
        $this->signedIn($this->cashier->fresh())->get('/logs')->assertForbidden();
        $this->get('/logs/export')->assertForbidden();

        $this->role($this->owner, 'Staff')->syncPermissions(['logs.view']);
        $viewer = $this->addMember($this->owner, 'Staff');
        $this->signedIn($viewer)->get('/logs')->assertOk()->assertDontSee('Export CSV');
        $this->get('/logs/export')->assertForbidden();

        $this->flushSession();
        $this->signedIn($this->registerBusiness())->get('/logs?user='.$this->cashier->id)->assertOk()->assertDontSee('SALE-');
        $this->assertCount(0, $this->get('/logs?user='.$this->cashier->id)->viewData('logs'));
        $this->get("/users/{$this->cashier->id}/transactions")->assertNotFound();
    }

    public function test_the_team_shows_as_a_list_or_a_grid_with_filters(): void
    {
        $this->cashier->update(['phone' => '+2348031234567']);
        $this->signedIn($this->owner);
        foreach (['list', 'grid'] as $view) {
            $this->get("/users?view={$view}")->assertOk()->assertSee($this->cashier->username)->assertSee('+2348031234567')->assertSee('Add Team Member')->assertSee('Offline');
            $this->get("/users?view={$view}&role={$this->cashier->role_id}")->assertSee($this->cashier->name)->assertDontSee($this->keeper->username);
            $this->get("/users?view={$view}&status=inactive")->assertSee('No team members match.');
        }
        $this->assertSame('grid', $this->get('/users?view=grid')->viewData('view'));
        $this->get('/messages')->assertNotFound();
    }

    public function test_managing_a_member_is_logged_and_a_removed_one_cannot_sign_in(): void
    {
        $this->signedIn($this->owner)->post('/users', ['name' => 'Chidi Okafor', 'email' => 'chidi@example.test', 'password' => 'password123',
            'status' => 'active', 'role_id' => $this->cashier->role_id])->assertSessionHasNoErrors();
        $chidi = User::where('email', 'chidi@example.test')->firstOrFail();
        $this->put("/users/{$chidi->id}", ['name' => 'Chidi Okafor', 'email' => 'chidi@example.test', 'password' => 'another-password',
            'status' => 'inactive', 'role_id' => $this->keeper->role_id])->assertSessionHasNoErrors();
        $this->assertSame('Updated team member Chidi Okafor (role Accountant → Store Keeper, status active → inactive, password changed)', $this->entry('Team', 'update')->description);
        $this->assertStringNotContainsString('another-password', ActivityLog::withoutGlobalScope('business')->pluck('description')->implode(' '));

        $this->delete("/users/{$chidi->id}")->assertSessionHasNoErrors();
        $this->assertStringContainsString('Chidi Okafor', $this->entry('Team', 'delete')->description);
        // The name stays on what they did, and their email is not silently reused.
        $this->get('/logs?module=Team')->assertSee('Chidi Okafor');
        $this->post('/users', ['name' => 'New', 'email' => 'chidi@example.test', 'password' => 'password123', 'status' => 'active',
            'role_id' => $this->cashier->role_id])->assertSessionHasErrors('email');
        $this->post('/logout');
        $this->post('/login', ['identifier' => 'chidi@example.test', 'password' => 'another-password'])->assertSessionHasErrors('identifier');
    }

    public function test_nobody_can_take_over_an_account_that_can_do_more_than_theirs(): void
    {
        $hash = $this->owner->fresh()->password;
        $this->signedIn($this->manager);
        foreach ([$this->owner, $this->keeper] as $above) {
            $this->get("/users/{$above->id}/edit")->assertForbidden();
            $this->put("/users/{$above->id}", ['name' => 'Taken', 'email' => 'taken@example.test', 'password' => 'password999',
                'status' => 'active', 'role_id' => $this->cashier->role_id])->assertForbidden();
        }
        $this->assertSame($hash, $this->owner->fresh()->password);
        $this->get('/users')->assertDontSee("/users/{$this->owner->id}/edit")->assertSee("/users/{$this->cashier->id}/edit");

        $this->put("/users/{$this->cashier->id}", ['name' => 'Cashier Renamed', 'email' => $this->cashier->email, 'status' => 'active',
            'role_id' => $this->cashier->role_id])->assertSessionHasNoErrors();
        $this->signedIn($this->owner)->get("/users/{$this->keeper->id}/edit")->assertOk();
    }

    public function test_a_members_transactions_agree_with_the_staff_report(): void
    {
        $this->signedIn($this->cashier);
        $first = $this->sell([], 2);
        $credit = $this->sell(['customer_id' => $this->buyer->id, 'method' => 'Credit Sale', 'amount_paid' => '0']);
        $this->signedIn($this->owner);
        $this->post('/sales/returns', ['sale' => $first->id, 'token' => (string) Str::uuid(), 'qty' => [$first->items->first()->id => '1'],
            'reason' => 'customer_cancelled', 'method' => 'Cash', 'confirm' => '1'])->assertSessionHasNoErrors();
        $this->post('/credits/'.Credit::withoutGlobalScope('business')->where('sale_id', $credit->id)->value('id').'/payments',
            ['token' => (string) Str::uuid(), 'amount' => '1000', 'method' => 'Cash'])->assertSessionHasNoErrors();

        $url = "/users/{$this->cashier->id}/transactions";
        $page = $this->get($url)->assertOk()->assertSee($first->number)->assertSee($credit->number);
        $this->assertSame(['count' => 2, 'sales' => 2 * 913750, 'collected' => 0, 'givenBack' => 0], $page->viewData('totals'));
        $report = collect($this->get('/reports/staff?from=2026-12-01&to=2026-12-15')->viewData('tables'))->firstWhere('title', 'By team member')['rows'];
        $row = collect($report)->firstWhere(0, $this->cashier->name);
        $this->assertSame([$row[2], $row[3]], [$page->viewData('totals')['count'], $page->viewData('totals')['sales']]);

        // What the owner recorded is under the owner.
        $mine = $this->get("/users/{$this->owner->id}/transactions")->assertOk();
        $this->assertSame(['count' => 0, 'sales' => 0, 'collected' => 100000, 'givenBack' => 1], $mine->viewData('totals'));
        $this->assertSame(['payment', 'return'], collect($mine->viewData('transactions')->items())->pluck('type')->sort()->values()->all());
        $this->assertSame(['return'], collect($this->get("/users/{$this->owner->id}/transactions?type=return")->viewData('transactions')->items())->pluck('type')->all());
        $this->assertCount(0, $this->get($url.'?from=2026-11-01&to=2026-11-30')->viewData('transactions'));

        // Without "View All Team Transactions": your own only.
        $this->role($this->owner, 'Staff')->syncPermissions(['team.view']);
        $viewer = $this->addMember($this->owner, 'Staff');
        $this->signedIn($viewer)->get($url)->assertForbidden();
        $this->get("/users/{$viewer->id}/transactions")->assertOk();
        $this->get('/users')->assertDontSee($url)->assertSee("/users/{$viewer->id}/transactions");
    }

    public function test_a_members_purchases_and_stock_counts_are_listed(): void
    {
        $supplier = Supplier::create(['business_id' => $this->owner->business_id, 'name' => 'NBC Depot']);
        $this->signedIn($this->manager)->post('/purchases', ['token' => (string) Str::uuid(), 'supplier_id' => $supplier->id,
            'purchase_date' => '2026-12-10', 'payment' => 'none', 'invoice_no' => 'INV-77',
            'items' => [['what' => "{$this->malt->id}::", 'qty' => '10', 'cost' => '300']]])->assertSessionHasNoErrors();
        $this->signedIn($this->keeper)->post('/stock-reconciliation', ['token' => 'count-1', 'action' => 'save',
            'counted' => ["{$this->malt->id}:" => '960']])->assertSessionHasNoErrors();
        $count = StockCount::withoutGlobalScope('business')->firstOrFail();

        $this->signedIn($this->owner);
        $bought = $this->get("/users/{$this->manager->id}/transactions?type=purchase")->assertOk()->assertSee('INV-77')->assertSee('NBC Depot');
        $this->assertSame([300000], collect($bought->viewData('transactions')->items())->pluck('amount')->all());
        $page = $this->get("/users/{$this->keeper->id}/transactions")->assertOk()->assertSee($count->number)->assertSee("/stock-adjustments/{$count->id}");
        $this->assertSame(['count'], collect($page->viewData('transactions')->items())->pluck('type')->all());
    }

    public function test_the_roles_list_counts_permissions_and_members(): void
    {
        $roles = $this->signedIn($this->owner)->get('/roles')->assertOk()->assertSee('New Role')->viewData('roles')->keyBy('name');

        $this->assertSame(1, $roles['Accountant']->users_count);
        $this->assertSame(12, $roles['Accountant']->permissionCount());
        $this->assertSame(0, $roles['Staff']->users_count);
        $this->assertSame(8, $roles['Staff']->permissionCount());
    }
}
