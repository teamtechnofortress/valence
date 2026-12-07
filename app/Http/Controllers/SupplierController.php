<?php

namespace App\Http\Controllers;

use App\Models\Supplier;
use App\Rules\NigerianPhone;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Suppliers — /suppliers (spec Section 10). */
class SupplierController extends Controller
{
    public function index(Request $request)
    {
        $q = is_string($request->query('q')) ? trim($request->query('q')) : '';

        return view('suppliers.index', [
            'q' => $q,
            'suppliers' => Supplier::search($q)->orderBy('name')->orderBy('id')->paginate(25)->withQueryString(),
        ]);
    }

    public function create()
    {
        return view('suppliers.form', ['supplier' => new Supplier]);
    }

    public function store(Request $request)
    {
        $supplier = Supplier::create($this->validated($request, null));
        ActivityLogger::log('create', 'Suppliers', "Added supplier {$supplier->name}");

        return redirect()->route('suppliers.show', $supplier)->with('success', "{$supplier->name} added.");
    }

    public function show(Supplier $supplier)
    {
        return view('suppliers.show', ['supplier' => $supplier]);
    }

    public function edit(Supplier $supplier)
    {
        return view('suppliers.form', ['supplier' => $supplier]);
    }

    public function update(Request $request, Supplier $supplier)
    {
        $supplier->update($this->validated($request, $supplier));
        ActivityLogger::log('update', 'Suppliers', "Updated supplier {$supplier->name}");

        return redirect()->route('suppliers.show', $supplier)->with('success', 'Supplier saved.');
    }

    public function destroy(Supplier $supplier)
    {
        $supplier->delete();
        ActivityLogger::log('delete', 'Suppliers', "Removed supplier {$supplier->name}");

        return redirect()->route('suppliers.index')->with('success', "{$supplier->name} removed.");
    }

    private function validated(Request $request, ?Supplier $editing): array
    {
        $v = $request->validate([
            // Two suppliers with one name could not be told apart when picking.
            'name' => ['required', 'string', 'max:150', Rule::unique('suppliers', 'name')
                ->where('business_id', $request->user()->business_id)->whereNull('deleted_at')->ignore($editing?->id)],
            'contact_person' => ['nullable', 'string', 'max:150'],
            'phone' => ['nullable', new NigerianPhone],
            'email' => ['nullable', 'email', 'max:150'],
            'address' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], ['name.unique' => 'A supplier with that name is already on the list.']);

        return [
            'name' => trim($v['name']),
            'contact_person' => $v['contact_person'] ?? null,
            'phone' => NigerianPhone::normalize($v['phone'] ?? null),
            'email' => $v['email'] ?? null,
            'address' => $v['address'] ?? null,
            'notes' => $v['notes'] ?? null,
        ];
    }
}
