<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerField;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SavedSale;
use App\Models\Service;
use App\Models\User;
use App\Rules\NigerianPhone;
use App\Services\ActivityLogger;
use App\Services\AuthorizationCodes;
use App\Services\Checkout;
use App\Services\DocumentPdf;
use App\Services\Settings;
use App\Services\WholesaleDiscount;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** POS / New Sale — /sales/create (spec Section 7). */
class PosController extends Controller
{
    public function __construct(protected Settings $settings, protected Checkout $checkout) {}

    public function create(Request $request, AuthorizationCodes $codes, ?int $saved = null)
    {
        $user = $request->user();
        $open = $saved ? SavedSale::visibleTo($user)->with(['user', 'customer'])->find($saved) : null;
        if ($saved && ! $open) {
            return redirect()->route('sales.waiting')->with('error', 'That saved sale was already completed or deleted.');
        }

        return view('pos.till', ['store' => $user->store(), 'till' => $this->tillData($user, $open)]);
    }

    /**
     * Everything the till needs to build a cart, for the web screen and the Android app alike.
     *
     * @return array<string, mixed>
     */
    protected function tillData(User $user, ?SavedSale $open = null): array
    {
        $codes = app(AuthorizationCodes::class);
        $bid = $user->business_id;
        $get = fn (string $key) => $this->settings->get($bid, $key);
        $bulk = (bool) $get('bulk_sale');

        // Cost is deliberately not sent to the till.
        $products = Product::with(['variants', 'bulkPrices'])->where('status', 'active')->orderBy('name')->get()
            ->map(fn (Product $p) => [
                'type' => 'product',
                'id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                'barcode' => $p->barcode,
                'category' => $p->category_id,
                'price' => $p->selling_price,
                'stock' => (float) $p->stock,
                'unit' => $p->unit,
                'image' => $get('product_images') && $p->image_url ? url($p->image_url) : null,
                'variants' => $p->has_variants ? $p->variants->map(fn ($v) => [
                    'id' => $v->id, 'label' => $v->label(), 'sku' => $v->sku, 'barcode' => $v->barcode,
                    'price' => $v->selling_price, 'stock' => (float) $v->stock,
                ])->values() : [],
                'bulk' => $bulk && $p->allow_bulk_sale ? $p->bulkPrices->map(fn ($t) => [
                    'id' => $t->id, 'unit' => $t->bulk_unit, 'per' => $t->units_per_bulk, 'price' => $t->price,
                ])->values() : [],
            ]);

        $services = Service::where('status', 'active')->orderBy('name')->get()->map(fn (Service $s) => [
            'type' => 'service', 'id' => $s->id, 'name' => $s->name, 'category' => $s->category_id, 'price' => $s->price,
        ]);

        $zone = $get('timezone');

        return [
            'products' => $products,
            'services' => $services,
            'categories' => Category::orderBy('name')->get(['id', 'name', 'type']),
            'customers' => Customer::orderBy('name')->get(['id', 'name', 'phone', 'status', 'type', 'price_group', 'store_credit']),
            'methods' => $this->checkout->methods($bid),
            'tenders' => $this->checkout->tenders($bid),
            'tax' => $this->checkout->taxFor($bid),
            'maxDiscount' => $this->settings->maxDiscountFor($bid, $user->role_id),
            'wholesale' => app(WholesaleDiscount::class)->get($bid)['tiers'],
            'caseUnits' => WholesaleDiscount::CASE_UNITS,
            'canPrice' => $user->hasPermission('sales.alter_price') && $get('price_override'),
            'canBackdate' => $user->hasPermission('sales.backdate') && $get('backdated_sales'),
            'canComplete' => $user->hasPermission('sales.complete'),
            'canAddCustomer' => $user->hasPermission('customers.create'),
            'decimals' => (bool) $get('decimal_quantity'),
            'negativeStock' => (bool) $get('negative_stock'),
            'needsCode' => $codes->required($user, 'credit_sale'),
            'creditDays' => (int) $get('credit_term_days'),
            'today' => Carbon::now($zone)->toDateString(),
            'timezone' => $zone,
            'layout' => $get('display_mode'),
            'savedCount' => SavedSale::visibleTo($user)->count(),
            'codes' => SavedSaleController::codesOn($this->settings, $bid),
            'dockets' => (bool) $get('dockets_enabled'),
            'load' => $open?->forTill(),
            'canDelete' => $user->isOwner(),
            // Without "create sales" the saved cart can only be paid for, not changed.
            'locked' => ! $user->hasPermission('sales.create'),
            'token' => (string) Str::uuid(),
            'urls' => [
                'complete' => route('sales.store'),
                'customer' => route('sales.customer'),
                'code' => route('sales.code'),
                'saved' => route('sales.saved'),
            ],
        ];
    }

    public function store(Request $request)
    {
        $this->keepToTheSavedSale($request);

        $input = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.type' => ['required', 'in:product,service'],
            'items.*.id' => ['required', 'integer'],
            'items.*.variant_id' => ['nullable', 'integer'],
            'items.*.bulk_id' => ['nullable', 'integer'],
            'items.*.qty' => ['required'],
            'items.*.price' => ['nullable'],
            'expected_total' => ['required', 'integer', 'min:0'],
            'customer_id' => ['nullable', 'integer'],
            'discount_type' => ['nullable', 'in:amount,percent'],
            'discount_value' => ['nullable'],
            'method' => ['required', 'string', 'max:60'],
            'amount_paid' => ['nullable'],
            'deposit_method' => ['nullable', 'string', 'max:60'],
            'payments' => ['nullable', 'array', 'max:10'],
            'payments.*.method' => ['nullable', 'string', 'max:60'],
            'payments.*.amount' => ['nullable'],
            'on_credit' => ['nullable', 'boolean'],
            'use_store_credit' => ['nullable', 'boolean'],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
            'sale_date' => ['nullable', 'date_format:Y-m-d'],
            'auth_code' => ['nullable', 'string', 'max:10'],
            'note' => ['nullable', 'string', 'max:1000'],
            'accountant_note' => ['nullable', 'string', 'max:1000'],
            'saved_id' => ['nullable', 'integer'],
        ], ['items.required' => 'The cart is empty.']);

        // A saved cart leaves the list in the same transaction, so it cannot be completed twice.
        $loaded = empty($input['saved_id']) ? null : function (Sale $sale) use ($request, $input) {
            $saved = SavedSale::visibleTo($request->user())->with('user')->lockForUpdate()->find($input['saved_id']);
            if (! $saved) {
                throw ValidationException::withMessages(['saved_id' => 'That saved sale was already completed or deleted.']);
            }
            ActivityLogger::log('complete', 'Sales', "{$sale->number} was saved by {$saved->user->name}", $request->user());
            $saved->delete();
        };
        $sale = $this->checkout->complete($request->user(), $input, $loaded);

        return response()->json([
            'id' => $sale->id,
            'number' => $sale->number,
            'receipt' => route('sales.receipt', ['sale' => $sale, 'new' => 1]),
        ], 201);
    }

    /**
     * Someone who may not create sales gets exactly the items, buyer and note that were saved, whatever the
     * screen sends. The discount is theirs to give within their limit, which Checkout checks.
     */
    private function keepToTheSavedSale(Request $request): void
    {
        $user = $request->user();
        if ($user->hasPermission('sales.create')) {
            return;
        }
        $saved = SavedSale::visibleTo($user)->find($request->integer('saved_id'));
        if (! $saved) {
            // The same completion sent twice finds its sale already made.
            if (Sale::where('client_token', (string) $request->input('token'))->exists()) {
                return;
            }
            throw ValidationException::withMessages(['saved_id' => 'Open a sale from Saved Sales. This one was already completed or deleted.']);
        }
        $request->merge([
            'items' => $saved->cart['items'],
            'customer_id' => $saved->customer_id,
            'note' => $saved->cart['note'] ?? null,
        ] + ($request->has('discount_value') ? [] : [
            'discount_type' => $saved->cart['discount_type'] ?? 'percent',
            'discount_value' => $saved->cart['discount_value'] ?? null,
        ]));
    }

    public function storeCustomer(Request $request)
    {
        $v = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'phone' => ['nullable', new NigerianPhone],
            'type' => ['nullable', 'in:customer,salesman'],
        ]);
        $customer = Customer::create([
            'name' => $v['name'],
            'phone' => NigerianPhone::normalize($v['phone'] ?? null),
            'status' => 'active',
            'type' => $v['type'] ?? Customer::SALESMAN,
        ]);

        ActivityLogger::log('create', 'Customers', "Added {$customer->type} {$customer->name} at the till");

        return response()->json($customer->only('id', 'name', 'phone', 'status', 'type') + ['store_credit' => 0], 201);
    }

    public function sendCode(Request $request, AuthorizationCodes $codes)
    {
        $codes->issue($request->user(), 'credit_sale');

        return response()->json(['sent' => true]);
    }

    public function receipt(Request $request, Sale $sale)
    {
        $user = $request->user();
        // Without "view all team transactions" a user sees only their own sales.
        abort_unless($sale->user_id === $user->id || $user->hasPermission('dashboard.view_all_team'), 403, 'You can only open your own receipts.');

        $keys = ['receipt_style', 'receipt_header', 'receipt_footer', 'tax_id', 'payment_instructions', 'receipt_paper_width',
            'receipt_margin', 'receipt_text_size', 'receipt_show_customer', 'receipt_auto_print', 'show_tax_on_receipt'];

        $pdf = $request->boolean('pdf');
        $page = view('pos.receipt', [
            'sale' => $sale->load(['items', 'payments', 'credit', 'customer', 'user', 'store', 'refund', 'returns']),
            'business' => $user->business,
            'cfg' => collect($keys)->mapWithKeys(fn ($k) => [$k => $this->settings->get($user->business_id, $k)])->all(),
            'isNew' => $request->boolean('new'),
            'customerFields' => CustomerField::where('print_on_receipt', true)->orderBy('id')->get(),
            'pdf' => $pdf,
        ]);

        return $pdf ? app(DocumentPdf::class)->response(app(DocumentPdf::class)->slip($page->render(), (float) $page->getData()['cfg']['receipt_paper_width']), 'Receipt '.$sale->number.'.pdf') : $page;
    }
}
