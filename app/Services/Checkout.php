<?php

namespace App\Services;

use App\Models\BulkPrice;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Register;
use App\Models\Sale;
use App\Models\Service;
use App\Models\TaxRate;
use App\Models\User;
use App\Support\Money;
use App\Support\Quantity;
use App\Support\TaxCalculator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Completes a sale (spec Sections 7 and 21). Every rule is enforced here, on the server:
 * prices come from the database, and the browser's figures are only checked, never trusted.
 * Completing a sale is the only thing that moves stock.
 */
class Checkout
{
    public const SPLIT = 'Split Payment';

    public const CREDIT = 'Credit Sale';

    /** Money we already hold for the buyer, left over from a return. Not a tender: no cash moves. */
    public const STORE_CREDIT = 'Store Credit';

    public function __construct(private Settings $settings, private AuthorizationCodes $codes, private Crates $crates, private WholesaleDiscount $wholesale) {}

    /** Tenders a cashier can take money with (Split and Credit are modes, not tenders). */
    public function tenders(int $businessId): array
    {
        return array_values(array_diff($this->methods($businessId), [self::SPLIT, self::CREDIT]));
    }

    /** For paying suppliers and expenses, which may also be by cheque (client's rule). */
    public function payOutMethods(int $businessId): array
    {
        return array_values(array_unique([...$this->tenders($businessId), 'Cheque']));
    }

    /** Everything offered in the payment selector. */
    public function methods(int $businessId): array
    {
        return array_values(array_diff(array_unique(array_merge(
            $this->settings->get($businessId, 'enabled_payment_methods') ?? [],
            $this->settings->get($businessId, 'custom_payment_methods') ?? [],
        )), [self::STORE_CREDIT])); // a custom method may not pose as store credit
    }

    public function taxFor(int $businessId): array
    {
        $tax = TaxRate::where('is_default', true)->where('is_active', true)->where('scope', 'business')->first();

        return [
            'name' => $tax?->name,
            'rate' => $tax ? (string) $tax->rate : '0',
            'mode' => $this->settings->get($businessId, 'tax_mode'),
        ];
    }

    /** What these items would cost today, without selling anything (draft invoices). */
    public function quote(User $user, array $items, mixed $percent = null, ?int $customerId = null, string $type = 'percent'): array
    {
        $lines = array_map(fn ($item) => $this->line($user, $item), array_values($items));
        $subtotal = array_sum(array_column($lines, 'line_total'));
        $discount = $this->discount($user, $subtotal, $type, $percent, $lines, $customerId ? Customer::find($customerId) : null);
        $tax = $this->taxFor($user->business_id);
        $sum = TaxCalculator::compute($subtotal - $discount, $tax['rate'], $tax['mode']);

        return ['lines' => $lines, 'subtotal' => $subtotal, 'discount' => $discount, 'tax' => $sum['tax'], 'total' => $sum['total'],
            'tax_name' => $tax['name'], 'tax_rate' => $tax['rate'], 'tax_mode' => $tax['mode']];
    }

    /** @param  \Closure(Sale): void|null  $then  runs in the same transaction, so it saves with the sale or not at all */
    /**
     * @param  array{prices: list<int>, discount: int, tax: array{name: ?string, rate: string, mode: string}}|null  $agreed
     *                                                                                                                       prices already agreed with the customer on an invoice. Never taken from the browser.
     */
    public function complete(User $user, array $input, ?\Closure $then = null, ?array $agreed = null): Sale
    {
        $bid = $user->business_id;

        // The same cart submitted twice is the same sale.
        if ($existing = Sale::where('client_token', $input['token'])->first()) {
            return $existing;
        }

        $soldAt = $this->soldAt($user, $input['sale_date'] ?? null);
        $lines = array_map(fn ($item) => $this->line($user, $item), array_values($input['items']));
        if ($agreed) {
            foreach ($lines as $i => &$line) {
                $line['unit_price'] = $agreed['prices'][$i];
                $line['line_total'] = intdiv($line['unit_price'] * (int) round((float) $line['quantity'] * 1000) + 500, 1000);
            }
            unset($line);
        }

        $subtotal = array_sum(array_column($lines, 'line_total'));
        $customer = empty($input['customer_id']) ? null : Customer::find($input['customer_id']);
        if (! empty($input['customer_id']) && ! $customer) {
            $this->fail('customer_id', 'That salesman was not found.');
        }
        // An agreed invoice was checked for discount and cost when it was made.
        if ($agreed) {
            $discount = $agreed['discount'];
            $tax = $agreed['tax'];
        } else {
            $discount = $this->discount($user, $subtotal, $input['discount_type'] ?? 'amount', $input['discount_value'] ?? null, $lines, $customer);
            $this->guardBelowCost($bid, $lines, $subtotal, $discount);
            $tax = $this->taxFor($bid);
        }
        $sum = TaxCalculator::compute($subtotal - $discount, $tax['rate'], $tax['mode']);
        $total = $sum['total'];

        if (isset($input['expected_total']) && (int) $input['expected_total'] !== $total) {
            $this->fail('total', 'Prices or tax changed since this cart was built. The total is now '.Money::format($total).'. Reload the till and check the cart.');
        }

        $applied = 0;
        if (! empty($input['use_store_credit'])) {
            if (! $customer) {
                $this->fail('customer_id', 'Store credit belongs to a registered salesman. Choose one.');
            }
            $applied = min($customer->store_credit, $total);
        }

        // Only what store credit does not cover has to be paid or owed.
        $pay = $this->payments($bid, $input, $total - $applied);

        $dueDate = null;
        if ($pay['owed'] > 0) {
            $dueDate = $this->creditTerms($user, $customer, $input, $soldAt, $agreed !== null);
        }

        try {
            return DB::transaction(function () use ($user, $bid, $input, $soldAt, $lines, $subtotal, $discount, $sum, $total, $tax, $customer, $pay, $dueDate, $applied, $then) {
                // Taken in the database, so two tills cannot spend the same credit.
                if ($applied > 0 && ! Customer::whereKey($customer->id)->where('store_credit', '>=', $applied)->decrement('store_credit', $applied)) {
                    $this->fail('customer_id', "{$customer->name}'s store credit has changed. Reload the till.");
                }
                $storeId = $user->store()?->id;

                $sale = Sale::create([
                    'store_id' => $storeId,
                    'customer_id' => $customer?->id,
                    'user_id' => $user->id,
                    'client_token' => $input['token'],
                    'sold_at' => $soldAt['at'],
                    'is_backdated' => $soldAt['backdated'],
                    'subtotal' => $subtotal,
                    'discount' => $discount,
                    'tax' => $sum['tax'],
                    'tax_name' => $tax['name'],
                    'tax_rate' => $tax['rate'],
                    'tax_mode' => $tax['mode'],
                    'total' => $total,
                    'amount_paid' => $total - $pay['owed'],
                    'amount_tendered' => $pay['tendered'],
                    'change_given' => $pay['change'],
                    'payment_status' => $pay['owed'] === 0 ? 'paid' : ($pay['owed'] < $total ? 'partial' : 'unpaid'),
                    'note' => $input['note'] ?? null,
                    'accountant_note' => ($input['accountant_note'] ?? null) ?: null,
                ]);
                $sale->update(['number' => 'SALE-'.str_pad((string) $sale->id, 6, '0', STR_PAD_LEFT)]);

                foreach ($lines as $line) {
                    $this->takeStock($bid, $line);
                    $item = $sale->items()->create(array_diff_key($line, ['product' => 1, 'variant' => 1]));
                    $this->crates->goOut($user, $sale, $item, $line['product']);
                }

                $paid = $applied > 0 ? [['method' => self::STORE_CREDIT, 'amount' => $applied], ...$pay['payments']] : $pay['payments'];
                foreach ($paid as $payment) {
                    $sale->payments()->create($payment + ['user_id' => $user->id]);
                }

                if ($this->settings->get($bid, 'cash_register') && $pay['payments']) {
                    $register = Register::openFor($user, $storeId);
                    foreach ($pay['payments'] as $payment) {
                        $sale->registerEntries()->create($payment + ['register_id' => $register->id, 'user_id' => $user->id]);
                    }
                }

                if ($pay['owed'] > 0) {
                    $sale->credit()->create([
                        'customer_id' => $customer->id,
                        'amount_owed' => $pay['owed'],
                        'due_date' => $dueDate,
                        'started_on' => $soldAt['at']->copy()->setTimezone($this->settings->get($bid, 'timezone'))->toDateString(),
                    ]);
                }

                $this->log($user, $sale, $lines);
                if ($then) {
                    $then($sale);
                }

                return $sale;
            });
        } catch (UniqueConstraintViolationException $e) {
            return Sale::where('client_token', $input['token'])->first() ?? throw $e;
        }
    }

    /** @return array{at: Carbon, backdated: bool} */
    private function soldAt(User $user, ?string $date): array
    {
        $zone = $this->settings->get($user->business_id, 'timezone');
        $now = Carbon::now($zone);

        if (! $date || $date === $now->toDateString()) {
            return ['at' => Carbon::now(), 'backdated' => false];
        }

        abort_unless($user->hasPermission('sales.backdate'), 403, 'Your role does not have permission to back-date sales.');
        abort_unless($this->settings->get($user->business_id, 'backdated_sales'), 403, 'Back-dated sales are switched off in Settings.');

        if ($date > $now->toDateString()) {
            $this->fail('sale_date', 'A sale cannot be dated in the future.');
        }

        return [
            'at' => Carbon::parse($date.' '.$now->format('H:i:s'), $zone)->utc(),
            'backdated' => true,
        ];
    }

    private function line(User $user, array $item): array
    {
        $bid = $user->business_id;
        $qtyText = Quantity::normalize($item['qty'] ?? null);
        if ($qtyText === null || ! preg_match('/^\d{1,7}(\.\d{1,3})?$/', $qtyText) || (float) $qtyText <= 0) {
            $this->fail('items', 'Every quantity must be above zero, with at most 3 decimal places.');
        }
        $milli = (int) round((float) $qtyText * 1000);
        if ($milli % 1000 !== 0 && ! $this->settings->get($bid, 'decimal_quantity')) {
            $this->fail('items', 'Decimal quantities are switched off in Settings.');
        }

        $product = $variant = $service = $tier = null;

        if (($item['type'] ?? '') === 'service') {
            $service = Service::where('status', 'active')->find($item['id'] ?? 0) ?? $this->fail('items', 'A service in the cart is no longer available.');
            $name = $service->name;
            $list = $service->price;
            $cost = 0;
        } else {
            $product = Product::where('status', 'active')->find($item['id'] ?? 0) ?? $this->fail('items', 'A product in the cart is no longer available.');
            $name = $product->name;
            if ($product->has_variants) {
                $variant = ProductVariant::where('product_id', $product->id)->find($item['variant_id'] ?? 0)
                    ?? $this->fail('items', "Choose a colour or size for {$product->name}.");
                $name .= ' ('.$variant->label().')';
            }
            $list = $variant?->selling_price ?? $product->selling_price;
            $cost = $variant?->cost ?? $product->cost;

            if (! empty($item['bulk_id'])) {
                if (! $product->allow_bulk_sale || ! $this->settings->get($bid, 'bulk_sale')) {
                    $this->fail('items', "Bulk selling is not allowed for {$product->name}.");
                }
                $tier = BulkPrice::where('product_id', $product->id)->find($item['bulk_id'])
                    ?? $this->fail('items', "That bulk price for {$product->name} no longer exists.");
                $list = $tier->price;
                $cost *= $tier->units_per_bulk;
            }
        }

        $price = $list;
        if (isset($item['price']) && trim((string) $item['price']) !== '') {
            $typed = Quantity::normalize($item['price']) ?? $this->fail('items', "The price for {$name} is not a valid amount.");
            $price = Money::parse($typed);
        }
        if ($price !== $list) {
            abort_unless($user->hasPermission('sales.alter_price'), 403, 'Your role does not have permission to alter the selling price.');
            abort_unless($this->settings->get($bid, 'price_override'), 403, 'Price override is switched off in Settings.');
        }
        if ($price <= 0) {
            $this->fail('items', "{$name} has no selling price.");
        }

        $per = $tier?->units_per_bulk ?? 1;

        return [
            'product' => $product,
            'variant' => $variant,
            'product_id' => $product?->id,
            'product_variant_id' => $variant?->id,
            'service_id' => $service?->id,
            'name' => $name,
            'quantity' => $qtyText,
            'bulk_unit' => $tier?->bulk_unit,
            'units_per_bulk' => $per,
            'base_units' => $product ? number_format($milli * $per / 1000, 3, '.', '') : '0',
            'list_price' => $list,
            'unit_price' => $price,
            'unit_cost' => $cost,
            'line_total' => intdiv($price * $milli + 500, 1000),
        ];
    }

    /** The wholesale limit (or, until one is set, the role's) is checked here, whatever the browser sent. */
    private function discount(User $user, int $subtotal, string $type, mixed $value, array $lines, ?Customer $customer): int
    {
        if (trim((string) $value) === '') {
            return 0;
        }
        $number = Quantity::normalize($value) ?? $this->fail('discount_value', 'The discount is not a valid number.');
        // "percent" is read in hundredths, rounding down so 10% never becomes slightly more than 10%.
        $discount = $type === 'percent'
            ? intdiv($subtotal * (int) round((float) $number * 100), 10_000)
            : Money::parse($number);

        if ($discount === 0) {
            return 0;
        }

        $cases = $this->wholesale->cases($lines);
        $wholesale = $this->wholesale->limit($user->business_id, $customer, $cases);
        $limit = $wholesale ?? $this->settings->maxDiscountFor($user->business_id, $user->role_id);
        if ($discount > $subtotal || $discount * 10_000 > $subtotal * (int) round($limit * 100)) {
            $shown = rtrim(rtrim(number_format($limit, 2, '.', ''), '0'), '.');
            ActivityLogger::log('discount blocked', 'Sales', 'Tried a discount of '.Money::format($discount).' on '.Money::format($subtotal)." (limit {$shown}%)", $user, 'failed');
            $this->fail('discount_value', match (true) {
                $wholesale === null => "Your role ({$user->role->name}) may give a discount of at most {$shown}%.",
                $customer?->price_group === 'retail' => "{$customer->name} is a retail customer and pays the company price.",
                default => 'This order of '.(float) $cases." crates or packs may have a discount of at most {$shown}%.",
            });
        }

        return $discount;
    }

    private function guardBelowCost(int $bid, array $lines, int $subtotal, int $discount): void
    {
        if ($this->settings->get($bid, 'sell_below_cost')) {
            return;
        }
        foreach ($lines as $line) {
            // unit price after this line's share of the cart discount
            if ($line['unit_price'] * ($subtotal - $discount) < $line['unit_cost'] * $subtotal) {
                $this->fail('items', "{$line['name']} would sell below cost, which is switched off in Settings.");
            }
        }
    }

    /** @return array{payments: array, owed: int, tendered: int, change: int} */
    private function payments(int $bid, array $input, int $total): array
    {
        $mode = (string) ($input['method'] ?? '');
        $onCredit = ! empty($input['on_credit']) || $mode === self::CREDIT;
        $tenders = $this->tenders($bid);

        if (! in_array($mode, $this->methods($bid), true) && ! ($onCredit && $mode === self::CREDIT)) {
            $this->fail('method', 'Choose an enabled payment method.');
        }
        if ($onCredit && ! in_array(self::CREDIT, $this->methods($bid), true)) {
            $this->fail('method', 'Credit sales are not an enabled payment method.');
        }

        $rows = [];
        if ($mode === self::SPLIT) {
            foreach ((array) ($input['payments'] ?? []) as $row) {
                if (trim((string) ($row['amount'] ?? '')) !== '') {
                    $rows[] = [(string) ($row['method'] ?? ''), $row['amount']];
                }
            }
        } else {
            $tender = $mode === self::CREDIT ? (string) ($input['deposit_method'] ?? 'Cash') : $mode;
            $amount = trim((string) ($input['amount_paid'] ?? ''));
            if ($amount === '') {
                $amount = $onCredit ? '0' : Money::toInput($total); // blank: exact money, or nothing down
            }
            $rows[] = [$tender, $amount];
        }

        $payments = [];
        $tendered = $cash = 0;
        foreach ($rows as [$method, $raw]) {
            $number = Quantity::normalize($raw) ?? $this->fail('payments', 'Every amount paid must be a valid number.');
            $amount = Money::parse($number);
            if ($amount === 0) {
                continue;
            }
            if (! in_array($method, $tenders, true)) {
                $this->fail('payments', 'Choose an enabled payment method for each amount.');
            }
            $payments[] = ['method' => $method, 'amount' => $amount];
            $tendered += $amount;
            $cash += $method === 'Cash' ? $amount : 0;
        }

        $change = max(0, $tendered - $total);
        if ($change > $cash) {
            $this->fail('payments', 'Only cash can be paid above the total. Reduce the other amounts.');
        }

        // Change comes out of the cash, so what is recorded adds up to the sale.
        $left = $change;
        foreach ($payments as &$payment) {
            if ($payment['method'] === 'Cash' && $left > 0) {
                $take = min($left, $payment['amount']);
                $payment['amount'] -= $take;
                $left -= $take;
            }
        }
        unset($payment);
        $payments = array_values(array_filter($payments, fn ($p) => $p['amount'] > 0));

        $owed = max(0, $total - $tendered);
        if ($owed > 0 && ! $onCredit) {
            $this->fail('payments', 'Amount paid is '.Money::format($owed).' short. Take the balance or mark the sale as owing.');
        }

        return ['payments' => $payments, 'owed' => $owed, 'tendered' => $tendered, 'change' => $change];
    }

    private function creditTerms(User $user, ?Customer $customer, array $input, array $soldAt, bool $invoiced = false): string
    {
        if (! $customer) {
            $this->fail('customer_id', 'A credit sale needs a registered salesman, not Walk-in Customer.');
        }
        if ($customer->status === 'blocked') {
            $this->fail('customer_id', "{$customer->name} is blocked and cannot buy on credit.");
        }

        $zone = $this->settings->get($user->business_id, 'timezone');
        $day = $soldAt['at']->copy()->setTimezone($zone)->startOfDay();
        $due = ! empty($input['due_date'])
            ? $input['due_date']
            : $day->copy()->addDays((int) $this->settings->get($user->business_id, 'credit_term_days'))->toDateString();
        if ($due < $day->toDateString()) {
            $this->fail('due_date', 'The due date cannot be before the sale date.');
        }

        // An invoice is paid without a code, whether in full or in part.
        if (! $invoiced && $this->codes->required($user, 'credit_sale') && ! $this->codes->verify($user, 'credit_sale', (string) ($input['auth_code'] ?? ''))) {
            $this->fail('auth_code', 'Enter a valid authorization code for this credit sale.');
        }

        return $due;
    }

    /** Take base units off the shelf. A crate is simply units_per_bulk base units — nothing is "broken". */
    private function takeStock(int $bid, array $line): void
    {
        if (! $line['product']) {
            return; // services never touch stock
        }
        $units = (float) $line['base_units'];
        $negativeAllowed = (bool) $this->settings->get($bid, 'negative_stock');

        foreach (array_filter([$line['variant'], $line['product']]) as $row) {
            // Subtract in the database first, then check: two tills cannot both sell the last crate.
            $row->newQuery()->whereKey($row->getKey())->update(['stock' => DB::raw('ROUND(stock - '.sprintf('%.3F', $units).', 3)')]);

            $left = (float) $row->newQuery()->whereKey($row->getKey())->value('stock');
            // A variant product's own figure is the total; the variant is what must be on the shelf.
            $isShelf = ! $line['variant'] || $row instanceof ProductVariant;
            if ($isShelf && $left < 0 && ! $negativeAllowed) {
                $have = rtrim(rtrim(number_format($left + $units, 3, '.', ''), '0'), '.');
                $this->fail('items', "Not enough stock for {$line['name']}: {$have} {$line['product']->unit} left.");
            }
        }
    }

    private function log(User $user, Sale $sale, array $lines): void
    {
        $extra = $sale->is_backdated ? ' (back-dated)' : '';
        ActivityLogger::log('create', 'Sales', "Completed {$sale->number} for ".Money::format($sale->total).$extra, $user);

        foreach ($lines as $line) {
            if ($line['unit_price'] !== $line['list_price']) {
                ActivityLogger::log('price change', 'Sales', "{$sale->number}: {$line['name']} sold at ".Money::format($line['unit_price']).' instead of '.Money::format($line['list_price']), $user);
            }
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
