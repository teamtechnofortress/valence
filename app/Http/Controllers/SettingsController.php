<?php

namespace App\Http\Controllers;

use App\Models\CrateType;
use App\Models\CustomerField;
use App\Models\Driver;
use App\Models\Product;
use App\Models\Role;
use App\Models\TaxRate;
use App\Rules\NigerianPhone;
use App\Services\ActivityLogger;
use App\Services\Settings;
use App\Services\WholesaleDiscount;
use App\Support\Money;
use App\Support\TaxCalculator;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Settings (/settings) — spec Section 16. Reads need settings.view, writes settings.edit. */
class SettingsController extends Controller
{
    public function __construct(private Settings $settings) {}

    public function index()
    {
        return redirect()->route('settings.show', 'business');
    }

    public function show(Request $request, string $group)
    {
        $def = $this->group($group);
        $business = $request->user()->business;
        $values = [];
        foreach ($def['fields'] as $key => $field) {
            $values[$key] = $this->settings->get($business, $key);
        }

        $extra = match ($group) {
            'business' => ['business' => $business, 'store' => $request->user()->store(), 'states' => config('wholesale.states'), 'types' => config('wholesale.business_types')],
            'tax' => $this->taxData(),
            'crates' => [
                'crateTypes' => CrateType::withCount(['entries', 'products'])->orderBy('name')->get(),
                'untracked' => Product::whereNull('crate_type_id')->where('status', 'active')
                    ->where(fn ($q) => $q->where('unit', 'Crate')
                        ->orWhere(fn ($b) => $b->where('allow_bulk_sale', true)->whereHas('bulkPrices', fn ($t) => $t->where('bulk_unit', 'Crate'))))
                    ->orderBy('name')->get(),
            ],
            'customer_fields' => ['fields' => CustomerField::orderBy('id')->get()],
            'drivers' => ['drivers' => Driver::withCount('deliveries')->orderByDesc('is_active')->orderBy('name')->get()],
            'discount_limits' => [
                'roles' => Role::orderBy('id')->get(),
                'limits' => $this->settings->getRaw($business, 'discount_limits', []),
                'wholesale' => app(WholesaleDiscount::class)->get($business->id),
            ],
            default => [],
        };

        return view('settings.show', [
            'group' => $group, 'def' => $def, 'values' => $values, 'sections' => config('settings.sections'),
            'groups' => config('settings.groups'),
        ] + $extra);
    }

    public function update(Request $request, string $group)
    {
        $def = $this->group($group);
        $business = $request->user()->business;

        if ($group === 'business') {
            return $this->updateBusiness($request, $business);
        }
        if ($group === 'discount_limits') {
            return $request->has('wholesale_max') ? $this->updateWholesale($request, $business) : $this->updateDiscountLimits($request, $business);
        }

        $changed = [];
        foreach ($def['fields'] as $key => $field) {
            $new = $this->readField($request, $key, $field);
            if ($new !== $this->settings->get($business, $key)) {
                $changed[] = $key;
            }
            $this->settings->set($business, $key, $new);
        }
        if ($changed) {
            ActivityLogger::log('update', 'Settings', "Updated {$def['label']} settings (".implode(', ', $changed).')');
        }

        return back()->with('success', "{$def['label']} saved.");
    }

    // ---- tax records ------------------------------------------------------------

    public function storeTax(Request $request)
    {
        $data = $this->validateTax($request);
        if ($data['is_default']) {
            TaxRate::query()->update(['is_default' => false]);
        }
        $tax = TaxRate::create($data);
        ActivityLogger::log('create', 'Settings', "Added tax record {$tax->name} ({$tax->rate}%)");

        return back()->with('success', 'Tax record added.');
    }

    public function updateTax(Request $request, TaxRate $tax)
    {
        $data = $this->validateTax($request);
        if ($data['is_default']) {
            TaxRate::whereKeyNot($tax->id)->update(['is_default' => false]);
        }
        $old = $tax->rate;
        $tax->update($data);
        ActivityLogger::log('update', 'Settings', "Changed tax record {$tax->name}: rate {$old}% → {$tax->rate}%");

        return back()->with('success', 'Tax record updated.');
    }

    // ---- helpers ----------------------------------------------------------------

    private function group(string $group): array
    {
        return config("settings.groups.$group") ?? abort(404);
    }

    private function taxData(): array
    {
        $business = auth()->user()->business;
        $default = TaxRate::where('is_default', true)->where('is_active', true)->first();
        $mode = $this->settings->get($business, 'tax_mode');
        $examples = null;
        if ($default) {
            $rate = (string) $default->rate;
            $examples = [
                'rate' => rtrim(rtrim($rate, '0'), '.'),
                'exclusive' => TaxCalculator::compute(10_000_000, $rate, 'exclusive'),
                'inclusive' => TaxCalculator::compute(10_750_000, $rate, 'inclusive'),
            ];
        }

        return ['taxes' => TaxRate::orderByDesc('is_default')->orderBy('name')->get(), 'examples' => $examples, 'mode' => $mode];
    }

    private function validateTax(Request $request): array
    {
        $v = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'rate' => ['required', 'numeric', 'min:0', 'max:100', 'regex:/^\d{1,3}(\.\d{1,3})?$/'],
            'scope' => ['required', 'in:business,product,category'],
        ]);
        $v['is_default'] = $request->boolean('is_default');
        $v['is_active'] = $request->boolean('is_active', true);

        return $v;
    }

    private function updateBusiness(Request $request, $business)
    {
        $v = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'type' => ['required', Rule::in(config('wholesale.business_types'))],
            'email' => ['nullable', 'email'],
            'phone' => ['nullable', new NigerianPhone],
            'street' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', Rule::in(config('wholesale.states'))],
            'product_variations' => ['nullable', 'boolean'],
            'store_name' => ['required', 'string', 'max:150'],
            'store_address' => ['nullable', 'string', 'max:255'],
            'store_phone' => ['nullable', new NigerianPhone],
            'logo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'remove_logo' => ['nullable', 'boolean'],
        ], ['logo.mimes' => 'The logo must be a PNG, JPG or WebP picture.', 'logo.max' => 'The logo must be smaller than 2 MB.']);
        $this->saveLogo($request, $business);
        unset($v['logo'], $v['remove_logo']);
        $store = $request->user()->store();
        $store?->update(['name' => $v['store_name'], 'address' => $v['store_address'] ?? null, 'phone' => NigerianPhone::normalize($v['store_phone'] ?? null)]);
        unset($v['store_name'], $v['store_address'], $v['store_phone']);
        $v['phone'] = NigerianPhone::normalize($v['phone'] ?? null);
        $this->settings->set($business, 'product_variations', $request->boolean('product_variations'));
        unset($v['product_variations']);
        $business->update($v);
        ActivityLogger::log('update', 'Settings', 'Updated business details');

        return back()->with('success', 'Business details saved.');
    }

    /** Kept in public/ so no storage link is needed; a new logo or "remove" replaces the old file. */
    private function saveLogo(Request $request, $business): void
    {
        $old = $business->logoUrl();
        if ($file = $request->file('logo')) {
            $folder = "uploads/logos/{$business->id}";
            $name = \Illuminate\Support\Str::random(40).'.'.$file->extension();
            $file->move(public_path($folder), $name);
            $this->settings->setRaw($business, 'business_logo', "/{$folder}/{$name}");
            ActivityLogger::log('update', 'Settings', 'Uploaded the company logo');
        } elseif ($request->boolean('remove_logo') && $old) {
            $this->settings->setRaw($business, 'business_logo', null);
            ActivityLogger::log('update', 'Settings', 'Removed the company logo');
        } else {
            return;
        }
        if ($old) {
            @unlink(public_path(ltrim($old, '/')));
        }
    }

    private function updateDiscountLimits(Request $request, $business)
    {
        $roles = Role::pluck('id')->all();
        $input = $request->validate(['limits' => ['required', 'array'], 'limits.*' => ['required', 'numeric', 'min:0', 'max:100']])['limits'];
        $before = $this->settings->getRaw($business, 'discount_limits', []);

        $limits = [];
        foreach ($roles as $id) {
            $limits[$id] = (float) ($input[$id] ?? 0);
        }
        $this->settings->setRaw($business, 'discount_limits', $limits);
        if ($before != $limits) {
            ActivityLogger::log('update', 'Settings', 'Changed maximum discount % per role');
        }

        return back()->with('success', 'Discount limits saved. They are enforced on the server at the till.');
    }

    private function updateWholesale(Request $request, $business)
    {
        $v = $request->validate([
            'wholesale_max' => ['required', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
            'tiers' => ['nullable', 'array', 'max:20'],
            'tiers.*.from' => ['nullable', 'required_with:tiers.*.percent', 'numeric', 'min:0', 'max:1000000'],
            'tiers.*.percent' => ['nullable', 'required_with:tiers.*.from', 'numeric', 'min:0', 'lte:wholesale_max', 'decimal:0,2'],
        ], [
            'tiers.*.percent.lte' => 'No step may be above the highest discount allowed.',
            'tiers.*.from.required_with' => 'Each step needs both a quantity and a percentage.',
            'tiers.*.percent.required_with' => 'Each step needs both a quantity and a percentage.',
        ]);
        $tiers = collect($v['tiers'] ?? [])->filter(fn ($t) => ($t['from'] ?? '') !== '' && ($t['percent'] ?? '') !== '')
            ->map(fn ($t) => ['from' => (float) $t['from'], 'percent' => (float) $t['percent']])->sortBy('from')->values();
        if ($tiers->pluck('from')->duplicates()->isNotEmpty()) {
            return back()->withInput()->withErrors(['tiers' => 'Two steps start at the same quantity.']);
        }
        app(WholesaleDiscount::class)->save($business->id, (float) $v['wholesale_max'], $tiers->all());
        ActivityLogger::log('update', 'Settings', 'Set wholesale discount limits: '.($tiers->isEmpty() ? 'none'
            : $tiers->map(fn ($t) => "from {$t['from']} up to {$t['percent']}%")->implode(', ')));

        return back()->with('success', 'Wholesale discount saved. The till follows it from now.');
    }

    /** Custom payment methods from this request (or the stored list when the form didn't send them). */
    private function customMethods(Request $request): array
    {
        if (! $request->has('custom_payment_methods')) {
            return $this->settings->get(auth()->user()->business, 'custom_payment_methods');
        }

        return array_values(array_unique(array_filter(array_map('trim', preg_split('/\R/', (string) $request->input('custom_payment_methods'))))));
    }

    /** Read + validate one registry field from the request. */
    private function readField(Request $request, string $key, array $field): mixed
    {
        $rules = match ($field['type']) {
            'bool' => ['nullable'],
            'int' => ['required', 'integer', 'min:'.($field['min'] ?? 0)],
            'money' => ['required', 'string', 'regex:/^\s*₦?\s*\d[\d,]*(\.\d{1,2})?\s*$/u'],
            'select' => ['required', Rule::in(array_keys($field['options']))],
            'list' => ['nullable', 'array'],
            default => ['nullable', 'string', 'max:2000'],
        };
        if ($field['type'] === 'list' && $key === 'custom_payment_methods') {
            $rules = ['nullable', 'string', 'max:1000'];
        }
        $request->validate([$key => $rules]);

        return match ($field['type']) {
            'bool' => $request->boolean($key),
            'int' => (int) $request->input($key),
            'money' => max($field['min'] ?? 0, Money::parse($request->input($key))),
            'list' => $key === 'custom_payment_methods'
                ? $this->customMethods($request)
                : array_values(array_intersect((array) $request->input($key, []), array_merge(config('wholesale.payment_methods'), $this->customMethods($request)))),
            default => trim((string) $request->input($key, '')),
        };
    }
}
