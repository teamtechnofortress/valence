<?php

namespace App\Http\Controllers;

use App\Models\CrateEntry;
use App\Models\Credit;
use App\Models\Customer;
use App\Models\CustomerField;
use App\Models\CustomerGroup;
use App\Rules\NigerianPhone;
use App\Services\ActivityLogger;
use App\Services\Crates;
use App\Support\Csv;
use App\Support\Xlsx;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Salesmen and customers — /customers (spec Section 11), on separate tabs (client's rule). Either
 * may be the buyer or debtor. Money owed is only shown to roles that may view credit sales.
 */
class CustomerController extends Controller
{
    private const CSV_COLUMNS = ['Name', 'Phone', 'Email', 'Address', 'Group', 'Status'];

    private const STATUSES = ['active' => 'Active', 'credit' => 'Credit', 'blocked' => 'Blocked'];

    public function index(Request $request)
    {
        $q = is_string($request->query('q')) ? $request->query('q') : '';
        $status = array_key_exists((string) $request->query('status'), self::STATUSES) ? $request->query('status') : null;
        $credit = $request->user()->hasPermission('credits.view');
        if ($status === 'credit' && ! $credit) {
            $status = null;
        }

        $type = $request->query('tab') === 'customers' ? 'customer' : Customer::SALESMAN;
        $base = fn () => Customer::where('type', $type);

        $customers = $base()->with('group')->search($q)
            ->when($status === 'active', fn (Builder $w) => $w->where('status', 'active'))
            ->when($status === 'blocked', fn (Builder $w) => $w->where('status', 'blocked'))
            ->when($status === 'credit', fn (Builder $w) => $w->whereHas('credits', fn ($c) => $c->owing()))
            ->when($request->filled('group'), fn (Builder $w) => $w->where('group_id', $request->integer('group')))
            ->when($credit, fn (Builder $w) => $w->withSum(['credits as outstanding' => fn ($c) => $c->owing()], DB::raw(Credit::OUTSTANDING_SQL)))
            ->orderBy('name')->orderBy('id')
            ->paginate(25)->withQueryString();

        return view('customers.index', [
            'tab' => $type === Customer::SALESMAN ? 'salesmen' : 'customers',
            'type' => $type,
            'customers' => $customers,
            'q' => $q,
            'status' => $status,
            'statuses' => $credit ? self::STATUSES : array_diff_key(self::STATUSES, ['credit' => 1]),
            'groups' => CustomerGroup::orderBy('name')->get(),
            'listFields' => CustomerField::where('show_on_list', true)->orderBy('id')->get(),
            'showCredit' => $credit,
            'stats' => [
                'total' => $base()->count(),
                'active' => $base()->where('status', 'active')->count(),
                'withCredit' => $credit ? $base()->whereHas('credits', fn ($c) => $c->owing())->count() : null,
                'outstanding' => $credit ? (int) Credit::owing()->whereIn('customer_id', $base()->select('id'))->sum(DB::raw(Credit::OUTSTANDING_SQL)) : null,
            ],
        ]);
    }

    public function create(Request $request)
    {
        $type = $request->query('type') === 'customer' ? 'customer' : Customer::SALESMAN;

        return view('customers.form', $this->formData(new Customer(['status' => 'active', 'type' => $type])));
    }

    public function store(Request $request)
    {
        $customer = $this->createFrom($request);

        return redirect()->route('customers.show', $customer)->with('success', "{$customer->name} added.");
    }

    protected function createFrom(Request $request): Customer
    {
        $customer = Customer::create($this->validated($request, null));
        ActivityLogger::log('create', 'Customers', "Added {$customer->type} {$customer->name} ({$customer->code})");

        return $customer;
    }

    public function show(Request $request, Customer $customer)
    {
        $credit = $request->user()->hasPermission('credits.view');
        $credits = $credit ? $customer->credits()->with(['sale.payments', 'payments.user'])->orderByDesc('id')->get() : collect();

        $crates = $request->user()->hasPermission('crates.view');

        return view('customers.show', [
            'showCrates' => $crates,
            'crateRows' => $crates ? app(Crates::class)->forCustomer($customer->id) : collect(),
            'crateEntries' => $crates ? CrateEntry::where('customer_id', $customer->id)->with(['crateType', 'sale', 'saleReturn', 'user'])
                ->orderByDesc('entry_date')->orderByDesc('id')->limit(100)->get() : collect(),
            'customer' => $customer->load('group'),
            'fields' => CustomerField::orderBy('id')->get(),
            'showCredit' => $credit,
            'credits' => $credits,
            'outstanding' => $credits->sum(fn (Credit $c) => $c->outstanding()),
        ]);
    }

    public function edit(Customer $customer)
    {
        return view('customers.form', $this->formData($customer));
    }

    public function update(Request $request, Customer $customer)
    {
        $customer->update($this->validated($request, $customer));
        if (! $customer->isSalesman()) {
            Customer::where('salesman_id', $customer->id)->update(['salesman_id' => null]);
        }
        ActivityLogger::log('update', 'Customers', "Updated {$customer->name} ({$customer->code})");

        return redirect()->route('customers.show', $customer)->with('success', 'Saved.');
    }

    /** Blocking stops new credit sales (enforced at checkout). Nothing already recorded changes. */
    public function block(Request $request, Customer $customer)
    {
        $block = $request->boolean('blocked');
        $customer->update(['status' => $block ? 'blocked' : 'active']);
        ActivityLogger::log($block ? 'block' : 'unblock', 'Customers', ($block ? 'Blocked ' : 'Unblocked ')."{$customer->name} ({$customer->code})");

        return back()->with('success', $block
            ? "{$customer->name} is blocked and cannot buy on credit."
            : "{$customer->name} is unblocked.");
    }

    // ---- Excel -----------------------------------------------------------------

    public function template()
    {
        $columns = array_merge(self::CSV_COLUMNS, CustomerField::orderBy('id')->pluck('label')->all());

        return Xlsx::download('customers-template.xlsx', [$columns]);
    }

    public function import(Request $request)
    {
        $request->validate(['file' => ['required', 'file', 'mimes:xlsx,csv,txt', 'max:5120']]);

        [$header, $records] = Csv::read($request->file('file')->getRealPath());
        if (! in_array('name', $header, true) || $records === []) {
            return back()->withErrors(['file' => 'The file needs a “Name” column and at least one row. Download the template and try again.']);
        }

        $fields = CustomerField::orderBy('id')->get();
        $problems = $rows = [];
        foreach ($records as $record) {
            $cell = fn (string $key) => Csv::unsafe($record[$key] ?? '') ?: null;
            $row = [
                'name' => $cell('name'),
                'type' => Customer::SALESMAN, // everyone on this list is a salesman (client's rule)
                'phone' => $cell('phone'),
                'email' => $cell('email'),
                'address' => $cell('address'),
                'group' => $cell('group'),
                'status' => mb_strtolower($cell('status') ?? 'active'),
                'custom' => [],
            ];
            foreach ($fields as $field) {
                $row['custom'][$field->id] = $field->fromImport($record[mb_strtolower($field->label)] ?? null);
            }

            $validator = Validator::make($row, $this->rules($fields) + [
                'group' => ['nullable', 'string', 'max:150'],
                'status' => ['required', 'in:active,blocked'],
            ], [], $this->attributeNames($fields));

            if ($validator->fails()) {
                $problems[] = "Row {$record['_line']}: ".$validator->errors()->first();

                continue;
            }
            $rows[] = $row;
        }
        if ($problems) {
            return back()->withErrors(['file' => array_merge(['Nothing was imported. Fix these rows and upload again:'], array_slice($problems, 0, 20))]);
        }

        $added = $skipped = 0;
        DB::transaction(function () use ($rows, $fields, &$added, &$skipped) {
            foreach ($rows as $row) {
                $phone = NigerianPhone::normalize($row['phone']);
                // Same phone, or same name when there is no phone, means we already have them.
                $exists = $phone
                    ? Customer::where('phone', $phone)->exists()
                    : Customer::whereRaw('LOWER(name) = ?', [mb_strtolower($row['name'])])->exists();
                if ($exists) {
                    $skipped++;

                    continue;
                }

                Customer::create([
                    'name' => $row['name'],
                    'type' => $row['type'],
                    'phone' => $phone,
                    'email' => $row['email'],
                    'address' => $row['address'],
                    'group_id' => $row['group'] ? $this->groupByName($row['group'])->id : null,
                    'status' => $row['status'],
                    'custom' => $this->customValues($fields, $row['custom']),
                ]);
                $added++;
            }
        });

        ActivityLogger::log('create', 'Customers', "Imported {$added} customer(s) from Excel, skipped {$skipped} already on file");

        return redirect()->route('customers.index')
            ->with('success', "Imported {$added} customer(s).".($skipped ? " Skipped {$skipped} already on file." : ''));
    }

    // ---- helpers ---------------------------------------------------------------

    private function groupByName(string $name): CustomerGroup
    {
        return CustomerGroup::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first()
            ?? CustomerGroup::create(['name' => $name]);
    }

    private function formData(Customer $customer): array
    {
        return [
            'customer' => $customer,
        ];
    }

    private function rules($fields): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:150'],
            'type' => ['nullable', Rule::in(array_keys(Customer::TYPES))],
            'phone' => ['nullable', new NigerianPhone],
            'email' => ['nullable', 'email', 'max:191'],
            'address' => ['nullable', 'string', 'max:500'],
        ];
        foreach ($fields as $field) {
            $rules["custom.{$field->id}"] = $field->rules();
        }

        return $rules;
    }

    private function attributeNames($fields): array
    {
        return $fields->mapWithKeys(fn (CustomerField $f) => ["custom.{$f->id}" => $f->label])->all();
    }

    private function customValues($fields, array $input): array
    {
        return $fields->mapWithKeys(fn (CustomerField $f) => [$f->id => $f->clean($input[$f->id] ?? null)])->all();
    }

    private function validated(Request $request, ?Customer $editing): array
    {
        // The form stops at Address (client's rule). What it does not send is left as it was.
        $fields = $request->has('custom') ? CustomerField::orderBy('id')->get() : collect();
        $v = $request->validate($this->rules($fields) + [
            'group_id' => ['nullable', 'integer', Rule::exists('customer_groups', 'id')->where('business_id', $request->user()->business_id)],
            'price_group' => ['nullable', Rule::in(array_keys(Customer::PRICE_GROUPS))],
            'salesman_id' => ['nullable', 'integer', Rule::exists('customers', 'id')->where('business_id', $request->user()->business_id)
                ->where('type', Customer::SALESMAN)->whereNull('deleted_at')],
        ], [], $this->attributeNames($fields) + ['salesman_id' => 'salesman']);

        return [
            'name' => $v['name'],
            'type' => $type = $v['type'] ?? $editing?->type ?? Customer::SALESMAN,
            'phone' => NigerianPhone::normalize($v['phone'] ?? null),
            'email' => $v['email'] ?? null,
            'address' => $v['address'] ?? null,
            'group_id' => $request->has('group_id') ? ($v['group_id'] ?? null) : $editing?->group_id,
            'price_group' => $v['price_group'] ?? $editing?->price_group ?? 'wholesale',
            // A salesman does not serve under another one.
            'salesman_id' => $type === Customer::SALESMAN ? null
                : ($request->has('salesman_id') ? ($v['salesman_id'] ?? null) : $editing?->salesman_id),
            // array_replace keeps values of fields that have since been removed.
            'custom' => array_replace($editing?->custom ?? [], $this->customValues($fields, $v['custom'] ?? [])),
        ];
    }
}
