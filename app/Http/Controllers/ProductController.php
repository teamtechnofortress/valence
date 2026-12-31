<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Models\Category;
use App\Models\CrateType;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\ActivityLogger;
use App\Services\Settings;
use App\Support\Csv;
use App\Support\Money;
use App\Support\Quantity;
use App\Support\Xlsx;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Products — /products (spec Section 9): Single Add, Bulk Add, Import CSV, variants, bulk pricing. */
class ProductController extends Controller
{
    /** CSV template / import column order. */
    private const CSV_COLUMNS = ['Name', 'Description', 'Category', 'Brand', 'SKU', 'Barcode',
        'Cost', 'Selling Price', 'Stock', 'Min Stock', 'Unit', 'Color', 'Size', 'Expiry Date', 'Images'];

    /** @return string[] column headers, for the form hint and the template. */
    public static function csvColumns(): array
    {
        return self::CSV_COLUMNS;
    }

    public function index(Request $request)
    {
        $status = $request->input('status', 'all');

        $products = Product::with(['category', 'brand'])->withCount('variants')
            ->search($request->input('q'))
            ->when($request->filled('category'), fn ($q) => $q->where('category_id', $request->integer('category')))
            ->when($status === 'active', fn ($q) => $q->where('status', 'active'))
            ->when($status === 'inactive', fn ($q) => $q->where('status', 'inactive'))
            ->when($status === 'low', fn ($q) => $q->lowStock())
            ->when($status === 'expiring', fn ($q) => $q->expiringSoon())
            ->orderBy('name')->orderBy('id')
            ->paginate(25)->withQueryString();

        return view('products.index', [
            'products' => $products,
            'categories' => Category::where('type', 'product')->orderBy('name')->get(),
            'status' => $status,
        ]);
    }

    public function create()
    {
        return view('products.form', $this->formData(new Product(['status' => 'active', 'unit' => 'Piece'])));
    }

    public function store(Request $request)
    {
        if ($request->has('rows')) {
            return $this->storeBulk($request);
        }

        $product = $this->createFrom($request);

        return redirect()->route('products.index')->with('success', "{$product->name} added.");
    }

    protected function createFrom(Request $request): Product
    {
        $v = $this->validateSingle($request, null);
        $product = Product::create($this->attributesFrom($request, $v) + ['has_variants' => false]);
        $this->syncBulkPrices($request, $product);

        ActivityLogger::log('create', 'Products', "Added product {$product->name} ({$product->sku})");

        return $product;
    }

    public function edit(Product $product)
    {
        $product->load(['variants', 'bulkPrices']);

        return view('products.form', $this->formData($product));
    }

    public function update(Request $request, Product $product)
    {
        $this->updateFrom($request, $product);

        return redirect()->route('products.index')->with('success', 'Product updated.');
    }

    protected function updateFrom(Request $request, Product $product): void
    {
        $v = $this->validateSingle($request, $product);
        $before = $product->displayStock();
        $prices = $this->prices($product);
        $product->update($this->attributesFrom($request, $v, $product));

        if ($product->has_variants) {
            $this->syncVariants($request, $product);
        }
        $this->syncBulkPrices($request, $product);

        $after = $product->refresh()->displayStock();
        ActivityLogger::log('update', 'Products', "Updated product {$product->name} ({$product->sku})"
            .($after !== $before ? ": stock {$before} → {$after}" : ''));
        $this->logPriceChanges($product, $prices);
    }

    public function destroy(Product $product)
    {
        $name = $product->name;
        $product->delete();
        ActivityLogger::log('delete', 'Products', "Deleted product {$name}");

        return redirect()->route('products.index')->with('success', 'Product removed.');
    }

    // ---- Bulk Add -----------------------------------------------------------

    private function storeBulk(Request $request)
    {
        $request->validate([
            'rows' => ['array'],
            'rows.*.name' => ['nullable', 'string', 'max:191'],
            'rows.*.category_id' => ['nullable', 'integer', $this->ownCategory($request)],
            'rows.*.cost' => ['nullable', Quantity::rule()],
            'rows.*.selling_price' => ['nullable', Quantity::rule()],
            'rows.*.stock' => ['nullable', Quantity::rule()],
        ]);

        $created = 0;
        foreach ($request->input('rows', []) as $row) {
            $name = trim($row['name'] ?? '');
            if ($name === '') {
                continue; // blank rows are skipped
            }
            Product::create([
                'store_id' => $request->user()->store()?->id,
                'category_id' => $row['category_id'] ?? null,
                'name' => $name,
                'sku' => Product::generateSku($name),
                'unit' => $row['unit'] ?? 'Piece',
                'cost' => Money::parse($row['cost'] ?? null),
                'selling_price' => Money::parse($row['selling_price'] ?? null),
                'stock' => Quantity::normalize($row['stock'] ?? null) ?? 0,
                'status' => 'active',
                'has_variants' => false,
            ]);
            $created++;
        }

        ActivityLogger::log('create', 'Products', "Bulk-added {$created} product(s)");

        return redirect()->route('products.index')->with('success', "{$created} product(s) added.");
    }

    /** @return array<string, int> every price the product carries, by what it is called */
    private function prices(Product $product): array
    {
        $product->load(['variants', 'bulkPrices']);
        $prices = [];
        foreach ($product->has_variants ? $product->variants : [null] as $variant) {
            $name = $variant ? $variant->label().' ' : '';
            $prices[$name.'selling price'] = (int) ($variant ?? $product)->selling_price;
            $prices[$name.'cost'] = (int) ($variant ?? $product)->cost;
        }
        foreach ($product->bulkPrices as $tier) {
            $prices["{$tier->bulk_unit} of {$tier->units_per_bulk} price"] = (int) $tier->price;
        }

        return $prices;
    }

    private function logPriceChanges(Product $product, array $before): void
    {
        $after = $this->prices($product);
        $changes = [];
        foreach (array_keys($before + $after) as $what) {
            [$old, $new] = [$before[$what] ?? null, $after[$what] ?? null];
            if ($old !== $new) {
                $changes[] = match (true) {
                    $old === null => "{$what} added at ".Money::format($new),
                    $new === null => "{$what} removed (was ".Money::format($old).')',
                    default => "{$what} ".Money::format($old).' → '.Money::format($new),
                };
            }
        }
        if ($changes) {
            ActivityLogger::log('price change', 'Products', "{$product->name} ({$product->sku}): ".implode('; ', $changes));
        }
    }

    // ---- CSV import ---------------------------------------------------------

    public function template(): Response
    {
        $rows = [
            self::CSV_COLUMNS,
            ['Coca-Cola 50cl', 'Chilled soft drink', 'Soft Drinks', 'Coca-Cola', '', '', '1200', '1500', '240', '24', 'Bottle', 'Red', '50cl', '', 'https://example.com/coke-red.jpg'],
            ['Coca-Cola 50cl', 'Chilled soft drink', 'Soft Drinks', 'Coca-Cola', '', '', '1200', '1500', '120', '24', 'Bottle', 'Blue', '50cl', '', 'https://example.com/coke-blue.jpg'],
            ['Peak Milk Tin', 'Evaporated milk', 'Groceries', 'Peak', '', '', '900', '1100', '60', '10', 'Piece', '', '', '31/12/2027', ''],
        ];

        return Xlsx::download('products-import-template.xlsx', $rows);
    }

    public function import(Request $request)
    {
        $request->validate(['file' => ['required', 'file', 'mimes:xlsx,csv,txt', 'max:5120']]);

        [$header, $records] = Csv::read($request->file('file')->getRealPath());
        if (! in_array('name', $header, true)) {
            return back()->withErrors(['file' => 'The file needs a “Name” column. Download the template and try again.']);
        }
        if ($records === []) {
            return back()->withErrors(['file' => 'The file had no readable rows. Download the template and try again.']);
        }
        if ($problems = $this->checkRows($records)) {
            return back()->withErrors(['file' => array_merge(['Nothing was imported. Fix these rows and upload again:'], array_slice($problems, 0, 20))]);
        }

        // Group rows that share a Product Name (case-insensitive) — these merge into one product.
        $groups = [];
        foreach ($records as $row) {
            $groups[mb_strtolower(trim($row['name']))][] = $row;
        }

        $productCount = 0;
        $variantCount = 0;

        DB::transaction(function () use ($groups, $request, &$productCount, &$variantCount) {
            foreach ($groups as $rows) {
                $first = $rows[0];
                $hasVariants = collect($rows)->contains(fn ($r) => trim($r['color'] ?? '') !== '' || trim($r['size'] ?? '') !== '');

                $product = Product::create([
                    'store_id' => $request->user()->store()?->id,
                    'category_id' => $this->categoryByName($first['category'] ?? null),
                    'brand_id' => $this->brandByName($first['brand'] ?? null),
                    'name' => trim($first['name']),
                    'sku' => $this->uniqueProductSku($first['sku'] ?? null, $first['name']),
                    'barcode' => $this->blankToNull($first['barcode'] ?? null),
                    'description' => $this->blankToNull($first['description'] ?? null),
                    'unit' => trim($first['unit'] ?? '') ?: 'Piece',
                    'expiry_date' => $this->parseDate($first['expiry date'] ?? null),
                    'image_url' => $this->imageUrl($first),
                    'status' => 'active',
                    'has_variants' => $hasVariants,
                    // simple-product values (overwritten below for variant products)
                    'cost' => Money::parse($first['cost'] ?? null),
                    'selling_price' => Money::parse($first['selling price'] ?? null),
                    'stock' => $this->num($first['stock'] ?? null),
                    'min_stock_level' => $this->num($first['min stock'] ?? null),
                ]);
                $productCount++;

                if ($hasVariants) {
                    foreach ($rows as $row) {
                        $product->variants()->create([
                            'color' => $this->blankToNull($row['color'] ?? null),
                            'size' => $this->blankToNull($row['size'] ?? null),
                            'sku' => $this->uniqueVariantSku($row['sku'] ?? null, $product->sku, $row),
                            'barcode' => $this->blankToNull($row['barcode'] ?? null),
                            'cost' => Money::parse($row['cost'] ?? null),
                            'selling_price' => Money::parse($row['selling price'] ?? null),
                            'stock' => $this->num($row['stock'] ?? null),
                            'image_url' => $this->imageUrl($row),
                        ]);
                        $variantCount++;
                    }
                    $this->rollupVariants($product);
                }
            }
        });

        ActivityLogger::log('create', 'Products', "Imported {$productCount} product(s), {$variantCount} variant(s) from Excel");

        return redirect()->route('products.index')
            ->with('success', "Imported {$productCount} product(s) and {$variantCount} variant(s).");
    }

    // ---- Helpers ------------------------------------------------------------

    private function formData(Product $product): array
    {
        return [
            'product' => $product,
            'lockStock' => $product->exists && ! request()->user()->hasPermission('stock_adjustments.approve'),
            'categories' => Category::where('type', 'product')->orderBy('name')->get(),
            'brands' => Brand::orderBy('name')->get(),
            'crateTypes' => CrateType::orderBy('name')->get(),
            'units' => config('wholesale.product_units'),
            'bulkUnits' => config('wholesale.bulk_units'),
        ];
    }

    private function validateSingle(Request $request, ?Product $editing): array
    {
        // The "+ Add new…" option posts the sentinel "__new__"; the real name is in *_new.
        foreach (['category_id', 'brand_id'] as $field) {
            if ($request->input($field) === '__new__') {
                $request->merge([$field => null]);
            }
        }

        $this->assertCompleteTiers($request);

        return $request->validate([
            'name' => ['required', 'string', 'max:191'],
            'sku' => ['nullable', 'string', 'max:100', Rule::unique('products', 'sku')
                ->where('business_id', $request->user()->business_id)->ignore($editing?->id)],
            'barcode' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string'],
            'unit' => ['nullable', 'string', 'max:50'],
            'purchase_pack_size' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'purchase_pack_unit' => ['nullable', 'string', 'max:50'],
            'cost' => ['nullable', Quantity::rule()],
            'selling_price' => ['nullable', Quantity::rule()],
            'stock' => ['nullable', Quantity::rule()],
            'min_stock_level' => ['nullable', Quantity::rule()],
            'bulk_unit.*' => ['nullable', 'string', 'max:50'],
            'units_per_bulk.*' => ['nullable', 'integer', 'min:1'],
            'bulk_price.*' => ['nullable', Quantity::rule()],
            'variants.*.cost' => ['nullable', Quantity::rule()],
            'variants.*.selling_price' => ['nullable', Quantity::rule()],
            'variants.*.stock' => ['nullable', Quantity::rule()],
            'expiry_date' => ['nullable', 'date'],
            'image' => ['nullable', 'file', 'mimes:jpg,jpeg,png,gif,webp', 'max:5120'],
            'remove_image' => ['nullable', 'boolean'],
            'status' => ['required', 'in:active,inactive'],
            'category_id' => ['nullable', 'integer', $this->ownCategory($request)],
            'category_new' => ['nullable', 'string', 'max:150'],
            'brand_id' => ['nullable', 'integer', Rule::exists('brands', 'id')->where('business_id', $request->user()->business_id)],
            'brand_new' => ['nullable', 'string', 'max:150'],
            'crate_type_id' => ['nullable', 'integer', Rule::exists('crate_types', 'id')->where('business_id', $request->user()->business_id)],
        ], [
            'image.uploaded' => 'The picture could not be uploaded. It may be larger than the server allows.',
            'image.mimes' => 'The picture must be a JPEG, PNG, GIF or WebP file.',
            'image.max' => 'The picture must be 5MB or smaller.',
        ]);
    }

    private function ownCategory(Request $request)
    {
        return Rule::exists('categories', 'id')->where('business_id', $request->user()->business_id)->where('type', 'product');
    }

    /** A bulk tier with only some fields filled is an error, never silently dropped. */
    private function assertCompleteTiers(Request $request): void
    {
        foreach ((array) $request->input('bulk_unit', []) as $i => $unit) {
            $per = trim((string) $request->input("units_per_bulk.$i"));
            $price = trim((string) $request->input("bulk_price.$i"));
            if (($per !== '' || $price !== '') && (trim((string) $unit) === '' || $per === '' || $price === '')) {
                throw ValidationException::withMessages([
                    'bulk_unit' => 'Bulk price row '.($i + 1).' needs a bulk unit, units per bulk and a price.',
                ]);
            }
        }
    }

    /** Build the writable attributes for a single product (variant products keep their rolled-up money/stock). */
    private function attributesFrom(Request $request, array $v, ?Product $editing = null): array
    {
        $attrs = [
            'store_id' => $editing?->store_id ?? $request->user()->store()?->id,
            'category_id' => $this->resolveCategory($request),
            'crate_type_id' => $v['crate_type_id'] ?? null,
            'name' => $v['name'],
            'sku' => ($v['sku'] ?? '') ?: ($editing->sku ?? Product::generateSku($v['name'])),
            'barcode' => $v['barcode'] ?? null,
            'description' => $v['description'] ?? null,
            'unit' => ($v['unit'] ?? '') ?: 'Piece',
            'min_stock_level' => Quantity::normalize($request->input('min_stock_level')) ?? 0,
            'allow_bulk_sale' => $request->boolean('allow_bulk_sale'),
            'expiry_date' => $v['expiry_date'] ?? null,
            'status' => $v['status'],
        ];

        // Only when the form sent them, so another screen saving the product leaves how it is bought alone.
        if ($request->has('purchase_pack_size')) {
            $attrs['purchase_pack_size'] = max(1, (int) $request->input('purchase_pack_size'));
            $attrs['purchase_pack_unit'] = trim((string) $request->input('purchase_pack_unit')) ?: null;
        }

        // The form no longer shows a brand, so one already saved is left alone.
        if ($request->hasAny(['brand_id', 'brand_new'])) {
            $attrs['brand_id'] = $this->resolveBrand($request);
        }

        // No new file and no "remove" keeps the picture the product already has.
        if ($file = $request->file('image')) {
            $attrs['image_url'] = $this->storeImage($file, $request->user()->business_id);
        } elseif ($request->boolean('remove_image')) {
            $attrs['image_url'] = null;
        }

        // Cost / price / stock live on the variants for a variant product.
        if (! ($editing?->has_variants)) {
            $attrs['cost'] = Money::parse($request->input('cost'));
            $attrs['selling_price'] = $this->priceFollowingCost($attrs['cost'], $request->input('selling_price'), $editing?->cost, $editing?->selling_price);
            if (! $editing || $this->maySetStock($request)) {
                $attrs['stock'] = Quantity::normalize($request->input('stock')) ?? 0;
            }
        }

        return $attrs;
    }

    private function resolveCategory(Request $request): ?int
    {
        if ($request->filled('category_new')) {
            return Category::firstOrCreate(['name' => trim($request->input('category_new')), 'type' => 'product'])->id;
        }

        return $request->filled('category_id') ? $request->integer('category_id') : null;
    }

    private function resolveBrand(Request $request): ?int
    {
        if ($request->filled('brand_new')) {
            return Brand::firstOrCreate(['name' => trim($request->input('brand_new'))])->id;
        }

        return $request->filled('brand_id') ? $request->integer('brand_id') : null;
    }

    private function syncBulkPrices(Request $request, Product $product): void
    {
        $product->bulkPrices()->delete();

        $units = $request->input('bulk_unit', []);
        $per = $request->input('units_per_bulk', []);
        $price = $request->input('bulk_price', []);

        foreach ($units as $i => $unit) {
            $unit = trim((string) $unit);
            $count = (int) ($per[$i] ?? 0);
            if ($unit === '' || $count < 1) {
                continue;
            }
            $product->bulkPrices()->create([
                'bulk_unit' => $unit,
                'units_per_bulk' => $count,
                'price' => Money::parse($price[$i] ?? null),
            ]);
        }
    }

    /** Typing a new figure over the stock is an adjustment, so only those who approve adjustments may. */
    protected function maySetStock(Request $request): bool
    {
        return $request->user()->hasPermission('stock_adjustments.approve');
    }

    private function syncVariants(Request $request, Product $product): void
    {
        foreach ($request->input('variants', []) as $id => $data) {
            $variant = $product->variants()->whereKey($id)->first();
            if (! $variant) {
                continue;
            }
            $cost = Money::parse($data['cost'] ?? null);
            $variant->update([
                'cost' => $cost,
                'selling_price' => $this->priceFollowingCost($cost, $data['selling_price'] ?? null, $variant->cost, $variant->selling_price),
                'barcode' => trim((string) ($data['barcode'] ?? '')) ?: null,
            ] + ($this->maySetStock($request) ? ['stock' => Quantity::normalize($data['stock'] ?? null) ?? 0] : []));
        }
        $this->rollupVariants($product);
    }

    /**
     * The selling price follows the cost price: a new cost carries the price with it, unless the price
     * was changed by hand in the same save. A price left empty is set to the cost.
     */
    private function priceFollowingCost(int $cost, mixed $typedPrice, ?int $oldCost, ?int $oldPrice): int
    {
        $price = Money::parse($typedPrice);
        if ($price === 0 || ($oldCost !== null && $cost !== $oldCost && $price === $oldPrice)) {
            return $cost;
        }

        return $price;
    }

    /** Denormalise variant totals onto the product so the list query stays simple. */
    private function rollupVariants(Product $product): void
    {
        $variants = $product->variants()->get();
        $product->update([
            'stock' => $variants->sum(fn ($v) => (float) $v->stock),
            'cost' => (int) ($variants->min('cost') ?? 0),
            'selling_price' => (int) ($variants->min('selling_price') ?? 0),
        ]);
    }

    private function categoryByName(?string $name): ?int
    {
        $name = trim((string) $name);

        return $name === '' ? null : Category::firstOrCreate(['name' => $name, 'type' => 'product'])->id;
    }

    private function brandByName(?string $name): ?int
    {
        $name = trim((string) $name);

        return $name === '' ? null : Brand::firstOrCreate(['name' => $name])->id;
    }

    private function uniqueProductSku(?string $sku, string $name): string
    {
        $sku = trim((string) $sku);
        if ($sku === '' || Product::where('sku', $sku)->withTrashed()->exists()) {
            return Product::generateSku($name);
        }

        return $sku;
    }

    private function uniqueVariantSku(?string $sku, string $productSku, array $row): string
    {
        $sku = trim((string) $sku);
        if ($sku !== '' && ! ProductVariant::where('sku', $sku)->exists()) {
            return $sku;
        }
        $suffix = collect([$row['color'] ?? null, $row['size'] ?? null])
            ->filter()->map(fn ($x) => strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $x)))->implode('-');
        $base = $productSku.($suffix !== '' ? '-'.$suffix : '');
        $candidate = $base;
        $i = 1;
        while (ProductVariant::where('sku', $candidate)->exists()) {
            $candidate = $base.'-'.(++$i);
        }

        return $candidate;
    }

    /** @return string[] one message per problem; empty when the file is safe to import. */
    private function checkRows(array $records): array
    {
        $problems = [];
        $seen = [];
        foreach ($records as $row) {
            $at = "Row {$row['_line']}:";
            $name = trim((string) $row['name']);
            if ($name === '') {
                $problems[] = "$at Name is empty.";

                continue;
            }
            if (mb_strlen($name) > 191) {
                $problems[] = "$at Name is longer than 191 characters.";
            }
            foreach (['cost' => 'Cost', 'selling price' => 'Selling Price', 'stock' => 'Stock', 'min stock' => 'Min Stock'] as $key => $label) {
                $value = trim((string) ($row[$key] ?? ''));
                if ($value !== '' && Quantity::normalize($value) === null) {
                    $problems[] = "$at $label “{$value}” is not a valid number.";
                }
            }
            if (trim((string) ($row['expiry date'] ?? '')) !== '' && $this->parseDate($row['expiry date']) === null) {
                $problems[] = "$at Expiry Date “{$row['expiry date']}” is not a valid date.";
            }
            $key = mb_strtolower($name.'|'.trim((string) ($row['color'] ?? '')).'|'.trim((string) ($row['size'] ?? '')));
            if (isset($seen[$key])) {
                $problems[] = "$at repeats the Name, Color and Size of row {$seen[$key]}.";
            }
            $seen[$key] ??= $row['_line'];
        }

        return $problems;
    }

    private function parseDate(?string $value): ?string
    {
        return Csv::date($value, app(Settings::class)->get(auth()->user()->business_id, 'date_format') === 'MM/DD/YYYY');
    }

    private function num(?string $value): string
    {
        return Quantity::normalize($value) ?? '0';
    }

    /** Saved straight into public/ so no storage link is needed on the server. */
    protected function storeImage(UploadedFile $file, int $businessId): string
    {
        $folder = "uploads/products/{$businessId}";
        $name = Str::random(40).'.'.$file->extension();
        $file->move(public_path($folder), $name);

        return "/{$folder}/{$name}";
    }

    /** The "Images" column takes direct URLs; the first one becomes the picture. */
    private function imageUrl(array $row): ?string
    {
        $cell = trim((string) ($row['images'] ?? $row['image url'] ?? ''));

        return $cell === '' ? null : preg_split('/[\s|]+/', $cell)[0];
    }

    private function blankToNull(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
