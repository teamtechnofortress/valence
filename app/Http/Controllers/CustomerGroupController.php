<?php

namespace App\Http\Controllers;

use App\Models\CustomerGroup;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Customer Groups — /customers/groups (spec Section 11). */
class CustomerGroupController extends Controller
{
    public function index()
    {
        return view('customers.groups', ['groups' => CustomerGroup::withCount('customers')->orderBy('name')->get()]);
    }

    public function store(Request $request)
    {
        $group = CustomerGroup::create($this->validated($request, null));
        ActivityLogger::log('create', 'Customers', "Added customer group {$group->name}");

        return back()->with('success', "Group “{$group->name}” added.");
    }

    public function update(Request $request, CustomerGroup $group)
    {
        $group->update($this->validated($request, $group));
        ActivityLogger::log('update', 'Customers', "Renamed customer group to {$group->name}");

        return back()->with('success', 'Group updated.');
    }

    public function destroy(CustomerGroup $group)
    {
        if ($group->customers()->exists()) {
            return back()->withErrors(['group' => 'Cannot delete a group that still has customers. Move them first.']);
        }
        $name = $group->name;
        $group->delete();
        ActivityLogger::log('delete', 'Customers', "Deleted customer group {$name}");

        return back()->with('success', 'Group removed.');
    }

    private function validated(Request $request, ?CustomerGroup $editing): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:150', Rule::unique('customer_groups', 'name')
                ->where('business_id', $request->user()->business_id)
                ->ignore($editing?->id)],
        ]);
    }
}
