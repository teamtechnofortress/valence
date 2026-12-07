<?php

namespace App\Services;

use App\Models\Credit;
use App\Models\CreditPayment;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\SaleReturn;
use App\Models\User;
use App\Support\Money;
use App\Support\Quantity;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * What each salesman took out, brought back, paid in and still owes. Salesmen do not use the app:
 * the store keeper records deliveries and returns, and the cashier records the money they bring.
 */
class SalesmanAccounts
{
    public function __construct(private Settings $settings, private Credits $credits) {}

    /** Unpaid orders a salesman can bring money for: on their account, or still on the way. */
    public function unpaid(Driver $driver): Collection
    {
        return Credit::with(['customer', 'sale.invoice', 'sale.delivery'])->owing()
            ->where(fn ($q) => $q->where('driver_id', $driver->id)
                ->orWhere(fn ($q) => $q->whereNull('driver_id')->whereHas('sale.delivery', fn ($d) => $d->where('driver_id', $driver->id))))
            ->orderBy('started_on')->orderBy('id')->get();
    }

    /** What was not paid at delivery and is still not paid. */
    public function onAccount(Driver $driver): int
    {
        return (int) Credit::owing()->where('driver_id', $driver->id)->get()->sum(fn (Credit $c) => $c->outstanding());
    }

    public function waiting(Driver $driver): Collection
    {
        return Delivery::with(['customer', 'sale.invoice'])->where('driver_id', $driver->id)->where('status', '!=', 'delivered')
            ->whereHas('sale', fn ($q) => $q->where('status', 'completed'))->orderBy('delivery_date')->orderBy('id')->get();
    }

    /** One business day. */
    public function day(Driver $driver, string $date): array
    {
        $day = Carbon::parse($date, $this->settings->get($driver->business_id, 'timezone'));
        $span = [$day->copy()->startOfDay()->utc(), $day->copy()->endOfDay()->utc()];

        $delivered = Delivery::with(['customer', 'sale.invoice', 'sale.credit'])->where('driver_id', $driver->id)
            ->whereBetween('delivered_at', $span)->orderBy('delivered_at')->get();
        $returns = SaleReturn::with(['items', 'customer'])->where('status', '!=', 'swapped')
            ->whereHas('sale.delivery', fn ($q) => $q->where('driver_id', $driver->id))
            ->whereBetween('returned_at', $span)->orderBy('id')->get();
        $payments = CreditPayment::with(['credit.customer', 'credit.sale', 'user'])->where('driver_id', $driver->id)
            ->whereBetween('paid_at', $span)->orderBy('id')->get();

        return [
            'delivered' => $delivered,
            'returns' => $returns,
            'payments' => $payments,
            'supplied' => (int) $delivered->sum(fn (Delivery $d) => $d->sale->netTotal()),
            'returned' => (int) $returns->sum('value'),
            'received' => (int) $payments->sum('amount'),
            'methods' => $payments->groupBy('method')->map(fn ($rows) => (int) $rows->sum('amount')),
        ];
    }

    /**
     * Money the cashier counted from a salesman, order by order.
     *
     * @param  array<int|string, array<string, mixed>>  $money  [debt id => [payment method => amount]]
     * @return int kobo received
     */
    public function receive(User $user, Driver $driver, array $money, string $token, ?string $code): int
    {
        // The same form submitted twice is the same money.
        if (CreditPayment::withTrashed()->where('client_token', "{$token}-0")->exists()) {
            return 0;
        }

        $unpaid = $this->unpaid($driver)->keyBy('id');
        $rows = [];
        foreach ($money as $id => $amounts) {
            foreach ((array) $amounts as $method => $raw) {
                if (! is_scalar($raw) || trim((string) $raw) === '') {
                    continue;
                }
                $number = Quantity::normalize($raw) ?? $this->fail('money', 'Every amount must be a number.');
                if (($amount = Money::parse($number)) <= 0) {
                    continue;
                }
                $credit = $unpaid[$id] ?? $this->fail('money', "One of these orders is no longer waiting for money from {$driver->name}. Check the list again.");
                $rows[] = ['credit' => $credit, 'method' => (string) $method, 'amount' => $amount];
            }
        }
        if (! $rows) {
            $this->fail('money', 'Enter the money received.');
        }
        $this->credits->fromSalesman($user, $driver, $rows, $token, $code);

        return array_sum(array_column($rows, 'amount'));
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
