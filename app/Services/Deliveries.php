<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Drivers and Deliveries (spec Section 14). A delivery moves no stock and no money: the sale did that.
 * Every change is written to the Activity Log under the sale number, which is also its history.
 */
class Deliveries
{
    public function __construct(private Settings $settings) {}

    public function today(int $businessId): string
    {
        return Carbon::now($this->settings->get($businessId, 'timezone'))->toDateString();
    }

    /** @param  array{driver_id?: ?int, delivery_date?: ?string, address?: ?string, note?: ?string}  $data */
    public function create(User $user, Sale $sale, array $data): Delivery
    {
        if ($sale->status !== 'completed' || $sale->source === 'import') {
            $this->fail('sale_id', 'Only a completed sale made here can be delivered.');
        }
        if ($existing = Delivery::where('sale_id', $sale->id)->first()) {
            return $existing; // one delivery per sale
        }
        $driver = $this->driver($data['driver_id'] ?? null);

        try {
            return DB::transaction(function () use ($user, $sale, $data, $driver) {
                $delivery = Delivery::create([
                    'sale_id' => $sale->id,
                    'customer_id' => $sale->customer_id,
                    'user_id' => $user->id,
                    'delivery_date' => ($data['delivery_date'] ?? null) ?: $this->today($user->business_id),
                    'address' => $data['address'] ?? null,
                    'note' => $data['note'] ?? null,
                    'driver_id' => $driver?->id,
                    'status' => $driver ? 'assigned' : 'pending',
                ]);
                $this->log($user, $sale, 'create', 'Delivery created'.($driver ? " and assigned to {$driver->label()}" : ''));

                return $delivery;
            });
        } catch (UniqueConstraintViolationException $e) {
            return Delivery::where('sale_id', $sale->id)->first() ?? throw $e;
        }
    }

    /** Choose, change or (before it leaves) remove the driver. */
    public function assign(User $user, Delivery $delivery, ?int $driverId): void
    {
        $this->change($delivery, function (Delivery $delivery) use ($user, $driverId) {
            if ($delivery->driver_id === $driverId) {
                return;
            }
            if ($delivery->isDelivered()) {
                abort_unless($user->hasPermission('deliveries.reassign_delivered'), 403, 'This order is delivered. Only the owner or a manager can change its driver.');
            }
            $driver = $this->driver($driverId);
            if (! $driver && in_array($delivery->status, ['out', 'delivered'], true)) {
                $this->fail('driver_id', 'This delivery has already left. Choose which driver has it.');
            }
            $before = $delivery->isDelivered() ? $delivery->driver_name : $delivery->driver?->name;

            $delivery->driver_id = $driver?->id;
            if ($delivery->isDelivered()) {
                $delivery->fill(['driver_name' => $driver->name, 'vehicle' => $driver->vehicle]);
                // What is still unpaid moves with the delivery.
                $delivery->sale->credit()->update(['driver_id' => $driver->id]);
            } elseif ($delivery->status !== 'out') {
                $delivery->status = $driver ? 'assigned' : 'pending';
            }
            $delivery->save();

            $this->log($user, $delivery->sale, 'update', match (true) {
                $before === null => "Driver set to {$driver->label()}",
                $driver === null => "Driver {$before} removed",
                default => "Driver changed from {$before} to {$driver->label()}".($delivery->isDelivered() ? ' after delivery' : ''),
            });
        });
    }

    /** One step forward only: assigned → out → delivered. */
    public function advance(User $user, Delivery $delivery, string $to): void
    {
        $this->change($delivery, function (Delivery $delivery) use ($user, $to) {
            if ($delivery->status === $to) {
                return; // pressed twice
            }
            $from = ['out' => 'assigned', 'delivered' => 'out'][$to] ?? null;
            // With no drivers kept, an order goes out without one being chosen.
            if ($to === 'out' && $delivery->status === 'pending' && ! Driver::where('is_active', true)->exists()) {
                $from = 'pending';
            }
            if ($delivery->status !== $from) {
                $this->fail('status', $delivery->status === 'pending'
                    ? 'Choose a driver first.'
                    : 'This delivery is '.strtolower(Delivery::STATUSES[$delivery->status]).', so it cannot be marked '.strtolower(Delivery::STATUSES[$to] ?? $to).'.');
            }
            $delivery->status = $to;
            if ($to === 'out') {
                $delivery->out_at = now();
            } else {
                $this->finish($delivery, $delivery->driver);
            }
            $delivery->save();
            $this->log($user, $delivery->sale, 'update', 'Marked '.strtolower(Delivery::STATUSES[$to]));
        });
    }

    /** Mark the drinks handed over. What the customer has not paid is now on the driver. */
    public function finish(Delivery $delivery, ?Driver $driver): void
    {
        $delivery->fill(['status' => 'delivered', 'delivered_at' => now(),
            'driver_name' => $driver?->name, 'vehicle' => $driver?->vehicle]);

        $credit = $delivery->sale->credit()->first();
        if ($driver && $credit && $credit->outstanding() > 0) {
            $credit->update(['driver_id' => $driver->id]);
        }
    }

    /** Date, address and note, until it is delivered. */
    public function update(User $user, Delivery $delivery, array $data): void
    {
        $this->change($delivery, function (Delivery $delivery) use ($user, $data) {
            if ($delivery->isDelivered()) {
                $this->fail('delivery_date', 'This order is delivered, so its details are kept as they were.');
            }
            $delivery->fill($data);
            if ($delivery->isDirty()) {
                $delivery->save();
                $delivery->sale->invoice?->deliveryNote?->update(['delivery_address' => $delivery->address]);
                $this->log($user, $delivery->sale, 'update', 'Delivery details edited');
            }
        });
    }

    /** @return Collection<int, ActivityLog> newest first */
    public function history(Delivery $delivery): Collection
    {
        return ActivityLog::with('user')->where('module', 'Deliveries')
            ->where('description', 'like', $delivery->sale->number.': %')->orderByDesc('id')->get();
    }

    private function change(Delivery $delivery, \Closure $apply): void
    {
        DB::transaction(function () use ($delivery, $apply) {
            $locked = Delivery::with(['sale.invoice.deliveryNote', 'driver'])->whereKey($delivery->id)->lockForUpdate()->firstOrFail();
            if ($locked->isCancelled()) {
                $this->fail('status', "The sale is {$locked->sale->status}, so this delivery is closed.");
            }
            $apply($locked);
        });
        $delivery->refresh()->unsetRelations();
    }

    private function driver(?int $id): ?Driver
    {
        if (! $id) {
            return null;
        }
        $driver = Driver::find($id);
        if (! $driver || ! $driver->is_active) {
            $this->fail('driver_id', 'Choose an active driver.');
        }

        return $driver;
    }

    private function log(User $user, Sale $sale, string $action, string $what): void
    {
        $invoice = $sale->invoice()->first()?->number;
        ActivityLogger::log($action, 'Deliveries', "{$sale->number}: {$what}".($invoice ? " ({$invoice})" : ''), $user);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
