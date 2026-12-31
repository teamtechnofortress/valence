<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Expense;
use App\Models\RegisterEntry;
use App\Models\User;
use App\Services\Expenses;
use App\Support\BusinessContext;
use App\Support\Xlsx;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Expenses — spec Section 12. */
class ExpensesTest extends TestCase
{
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00', 'Africa/Lagos'));
        $this->owner = $this->registerBusiness();
        $this->signedIn($this->owner);
    }

    private function form(array $over = []): array
    {
        return array_merge(['token' => (string) Str::uuid(), 'category' => 'Transport', 'amount' => '5,000',
            'expense_date' => '2026-12-10', 'note' => 'Diesel for the van', 'reference' => 'R-1', 'method' => 'Cash'], $over);
    }

    private function add(array $over = []): TestResponse
    {
        return $this->post('/expenses', $this->form($over));
    }

    private function upload(string $csv): TestResponse
    {
        return $this->post('/expenses/import', ['file' => UploadedFile::fake()->createWithContent('expenses.csv', $csv)]);
    }

    private function expenses()
    {
        return Expense::withoutGlobalScope('business')->where('business_id', $this->owner->business_id);
    }

    private function byCategory(?string $from = null, ?string $to = null): array
    {
        app(BusinessContext::class)->set($this->owner->business_id, $this->owner->store()?->id);

        return app(Expenses::class)->byCategory($from, $to)->mapWithKeys(fn ($r) => [$r->category => $r->total])->all();
    }

    private function text(string $url): string
    {
        $html = $this->get($url)->assertOk()->getContent();

        return preg_replace('/\s+/', ' ', strip_tags(str_replace(['</td>', '</div>'], [' </td>', ' </div>'], $html)));
    }

    public function test_an_expense_is_recorded_and_feeds_the_category_figures(): void
    {
        $token = (string) Str::uuid();
        $this->add(['token' => $token])->assertSessionHasNoErrors();
        $this->add(['token' => $token])->assertSessionHasNoErrors(); // pressed twice
        $this->add(['category' => 'Rent', 'amount' => '200000', 'expense_date' => '2026-11-30', 'note' => null]);
        $this->add(['amount' => '1000.50']);

        $this->assertSame(3, $this->expenses()->count());
        $this->assertSame(['Rent' => 20000000, 'Transport' => 600050], $this->byCategory());
        $this->assertSame(['Transport' => 600050], $this->byCategory('2026-12-01', '2026-12-31'));
        $this->assertDatabaseHas('activity_logs', ['module' => 'Expenses', 'action' => 'create']);

        $all = $this->text('/expenses');
        $this->assertStringContainsString('Total expenses ₦206,000.50', $all);
        $this->assertStringContainsString('This month ₦6,000.50', $all);
        $this->assertStringContainsString('Expense records 3', $all);
        $this->assertStringContainsString('Average expense ₦68,666.83', $all);

        $rent = $this->text('/expenses?category=Rent');
        $this->assertStringContainsString('Total expenses ₦200,000.00', $rent);
        $this->assertStringNotContainsString('Diesel', $rent);
        $this->assertStringContainsString('Expense records 2', $this->text('/expenses?from=2026-12-10&to=2026-12-10'));
        $this->get('/expenses?category=Beer')->assertSessionHasErrors('category');
    }

    public function test_cash_spent_today_comes_out_of_the_register(): void
    {
        $drawer = fn () => (int) RegisterEntry::withoutGlobalScope('business')->whereNotNull('expense_id')->sum('amount');

        $this->add(['method' => 'Barter'])->assertSessionHasErrors('method');
        $this->add(['expense_date' => '2026-12-01'])->assertSessionHasNoErrors(); // history
        $this->assertSame(0, $drawer());

        $this->add()->assertSessionHasNoErrors();
        $this->assertSame(-500000, $drawer());
        $expense = $this->expenses()->latest('id')->firstOrFail();

        $this->put("/expenses/{$expense->id}", $this->form(['amount' => '3,000']))->assertSessionHasNoErrors();
        $this->assertSame(-300000, $drawer());
        $this->delete("/expenses/{$expense->id}")->assertSessionHasNoErrors();
        $this->assertSame(0, $drawer());
    }

    public function test_an_expense_from_anyone_but_the_owner_waits_for_the_owners_approval(): void
    {
        $drawer = fn () => (int) RegisterEntry::withoutGlobalScope('business')->whereNotNull('expense_id')->sum('amount');
        $manager = $this->addMember($this->owner, 'Manager');

        // The Owner's own expense is approved at once.
        $this->add(['amount' => '1,000'])->assertSessionHasNoErrors();
        $this->assertSame(['approved', -100000], [$this->expenses()->firstOrFail()->status, $drawer()]);

        // The manager's waits: not in the totals, reports or register.
        $this->signedIn($manager)->add(['amount' => '5,000'])->assertSessionHasNoErrors();
        $pending = $this->expenses()->where('user_id', $manager->id)->firstOrFail();
        $this->assertSame('pending', $pending->status);
        $this->assertSame(-100000, $drawer());
        $this->assertSame(['Transport' => 100000], $this->byCategory());
        $this->get('/expenses')->assertOk()->assertSee('waiting for the Owner to approve')->assertDontSee("/expenses/{$pending->id}/approve", false);

        // Only the Owner decides.
        $this->post("/expenses/{$pending->id}/approve")->assertForbidden();
        $this->signedIn($this->owner)->get('/expenses')->assertSee("/expenses/{$pending->id}/approve", false);
        $this->post("/expenses/{$pending->id}/approve")->assertSessionHasNoErrors();
        $this->assertSame(['approved', $this->owner->id, -600000], [$pending->fresh()->status, $pending->fresh()->decided_by, $drawer()]);
        $this->assertSame(['Transport' => 600000], $this->byCategory());
        $this->post("/expenses/{$pending->id}/reject")->assertSessionHasErrors('expense'); // already decided

        // The manager changing an approved expense sends it back for approval and the cash goes back in the register.
        $this->signedIn($manager)->put("/expenses/{$pending->id}", $this->form(['amount' => '9,000']))->assertSessionHasNoErrors();
        $this->assertSame(['pending', -100000], [$pending->fresh()->status, $drawer()]);

        // A rejected expense stays visible and never counts.
        $this->signedIn($this->owner)->post("/expenses/{$pending->id}/reject")->assertSessionHasNoErrors();
        $this->assertSame('rejected', $pending->fresh()->status);
        $this->assertSame(-100000, $drawer());
        $this->assertSame(['Transport' => 100000], $this->byCategory());
        $this->get('/expenses')->assertSee('Rejected');
    }

    public function test_bad_input_is_refused(): void
    {
        $this->add(['category' => 'Beer'])->assertSessionHasErrors('category');
        $this->add(['amount' => '0'])->assertSessionHasErrors('amount');
        $this->add(['amount' => '-5'])->assertSessionHasErrors('amount');
        $this->add(['expense_date' => '2026-12-11'])->assertSessionHasErrors('expense_date');
        $this->assertSame(0, $this->expenses()->count());
    }

    public function test_an_expense_can_be_corrected_and_deleted_and_both_are_logged(): void
    {
        $this->add();
        $id = $this->expenses()->value('id');
        $this->get("/expenses/{$id}/edit")->assertOk()->assertSee('5000.00');

        $this->put("/expenses/{$id}", $this->form(['amount' => '4500']))->assertSessionHasNoErrors();
        $this->assertSame(['Transport' => 450000], $this->byCategory());

        $this->delete("/expenses/{$id}")->assertSessionHasNoErrors();
        $this->assertSame([], $this->byCategory());
        $this->assertSame(['create', 'delete', 'update'], ActivityLog::withoutGlobalScope('business')->where('module', 'Expenses')->orderBy('action')->pluck('action')->all());
    }

    public function test_an_excel_file_imports_with_dates_as_typed_in_excel(): void
    {
        // Excel keeps a typed date as a day number: 46361 is 5 December 2026.
        $bytes = Xlsx::build(['Sheet1' => [
            [['Date'], ['Category'], ['Amount'], ['Note']],
            [[46361], ['Delivery'], [700], ['Van fuel']],
        ]]);

        $this->post('/expenses/import', ['file' => UploadedFile::fake()->createWithContent('expenses.xlsx', $bytes)])
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Imported 1 expense(s).');
        $this->assertSame(['Delivery' => 70000], $this->byCategory());
        $this->assertSame('2026-12-05', $this->expenses()->first()->expense_date->toDateString());
    }

    public function test_csv_import_is_all_or_nothing_and_does_not_double_up(): void
    {
        $good = "Date,Category,Amount,Note,Reference\n01/12/2026,utilities,\"12,500\",NEPA bill,U-9\n2026-12-02,Salaries,80000,,\n";

        $this->upload($good."03/12/2026,Beer,100,,\n")->assertSessionHasErrors('file');
        $this->upload("Date,Amount\n01/12/2026,5\n")->assertSessionHasErrors('file');
        $this->upload("Date,Category,Amount\n11/12/2026,Rent,5\n")->assertSessionHasErrors('file'); // tomorrow
        $this->assertSame(0, $this->expenses()->count());

        $this->upload($good)->assertSessionHas('success', 'Imported 2 expense(s).');
        $this->upload($good)->assertSessionHas('success', 'Imported 0 expense(s). Skipped 2 already on file.');
        $this->assertSame(['Salaries' => 8000000, 'Utilities' => 1250000], $this->byCategory());

        // Two identical rows in a new file are two expenses.
        $this->upload("Date,Category,Amount\n05/12/2026,Delivery,700\n05/12/2026,Delivery,700\n")->assertSessionHas('success', 'Imported 2 expense(s).');
        $this->assertSame(4, $this->expenses()->count());
        $this->assertStringContainsString('Date,Category,Amount,Paid by,Note,Reference', $this->sheetText($this->get('/expenses/import/template')->assertOk()->getContent()));
    }

    public function test_only_roles_with_permission_and_only_their_own_business(): void
    {
        $this->add();
        $id = $this->expenses()->value('id');

        foreach (['Accountant', 'Store Keeper', 'Staff'] as $role) {
            $this->flushSession();
            $this->signedIn($this->addMember($this->owner, $role));
            $this->get('/expenses')->assertForbidden();
            $this->add()->assertForbidden();
        }
        $this->flushSession();
        $this->signedIn($this->addMember($this->owner, 'Manager'));
        $this->get('/expenses')->assertOk();
        $this->add()->assertSessionHasNoErrors();

        $this->flushSession();
        $this->signedIn($this->registerBusiness());
        $this->get("/expenses/{$id}/edit")->assertNotFound();
        $this->delete("/expenses/{$id}")->assertNotFound();
        $this->assertStringContainsString('Total expenses ₦0.00', $this->text('/expenses'));
    }
}
