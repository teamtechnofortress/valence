<?php

namespace App\Http\Controllers;

use App\Models\CrateType;
use App\Services\ActivityLogger;
use App\Support\Money;
use App\Support\Quantity;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Settings → Crates & Stock Count: the crate types (spec Sections 14 and 16). */
class CrateTypeController extends Controller
{
    public function store(Request $request)
    {
        $type = CrateType::create($this->validated($request, null));
        ActivityLogger::log('create', 'Settings', "Added crate type {$type->name} (deposit ".Money::format($type->deposit_value).')');

        return back()->with('success', "{$type->name} added.");
    }

    public function update(Request $request, CrateType $type)
    {
        $type->update($this->validated($request, $type));
        ActivityLogger::log('update', 'Settings', "Updated crate type {$type->name} (deposit ".Money::format($type->deposit_value).')');

        return back()->with('success', 'Crate type saved.');
    }

    /** Only a type nothing points to; otherwise the history would lose its name. */
    public function destroy(CrateType $type)
    {
        if ($type->entries()->exists() || $type->products()->exists()) {
            return back()->with('error', "{$type->name} is used by products or crate records, so it cannot be removed.");
        }
        $type->delete();
        ActivityLogger::log('delete', 'Settings', "Removed crate type {$type->name}");

        return back()->with('success', 'Crate type removed.');
    }

    private function validated(Request $request, ?CrateType $editing): array
    {
        $v = $request->validate([
            'name' => ['required', 'string', 'max:120',
                Rule::unique('crate_types', 'name')->where('business_id', $request->user()->business_id)->ignore($editing?->id)],
            'deposit' => ['nullable', Quantity::rule()],
        ], ['name.unique' => 'A crate type with that name is already on the list.']);

        return ['name' => trim($v['name']), 'deposit_value' => Money::parse($v['deposit'] ?? null)];
    }
}
