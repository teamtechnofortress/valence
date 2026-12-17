<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\CustomerController as WebCustomerController;
use App\Http\Resources\CustomerResource;
use App\Models\Credit;
use App\Models\Customer;
use App\Services\Crates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Customers (the client's salesmen) on the phone. */
class CustomerController extends WebCustomerController
{
    public function list(Request $request): JsonResponse
    {
        $customers = Customer::query()->search($request->string('q')->value())
            ->when(array_key_exists($request->string('type')->value(), Customer::TYPES), fn ($query) => $query->where('type', $request->string('type')->value()))
            ->when($request->user()->hasPermission('credits.view'), fn ($query) => $query
                ->withSum(['credits as outstanding' => fn ($credits) => $credits->owing()], DB::raw(Credit::OUTSTANDING_SQL)))
            ->orderBy('name')->orderBy('id')->paginate(25);

        return CustomerResource::collection($customers)->response();
    }

    public function detail(Request $request, Customer $customer): JsonResponse
    {
        $credits = $request->user()->hasPermission('credits.view')
            ? $customer->credits()->with('sale')->owing()->orderByDesc('id')->get() : collect();
        $customer->outstanding = $credits->sum(fn (Credit $credit) => $credit->outstanding());

        return (new CustomerResource($customer))->additional([
            'debts' => $credits->map(fn (Credit $credit) => [
                'label' => $credit->sale?->number ?? 'Written-down debt',
                'due' => $credit->due_date ? fmt_date($credit->due_date->toDateString().' 12:00') : null,
                'amount' => money($credit->outstanding()),
            ])->values(),
            'crates' => $request->user()->hasPermission('crates.view')
                ? app(Crates::class)->forCustomer($customer->id)->map(fn ($row) => ['type' => $row->crateType->name, 'balance' => (int) $row->balance]) : [],
        ])->response();
    }

    public function add(Request $request): JsonResponse
    {
        $customer = $this->createFrom($request)->refresh();

        return (new CustomerResource($customer))->response()->setStatusCode(201);
    }
}
