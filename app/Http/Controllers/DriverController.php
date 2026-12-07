<?php

namespace App\Http\Controllers;

use App\Models\Driver;
use App\Rules\NigerianPhone;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Settings → Drivers (spec Sections 14 and 16). */
class DriverController extends Controller
{
    public function store(Request $request)
    {
        $driver = Driver::create($this->validated($request, null) + ['is_active' => true]);
        ActivityLogger::log('create', 'Deliveries', "Added driver {$driver->label()}");

        return back()->with('success', "{$driver->name} added.");
    }

    public function update(Request $request, Driver $driver)
    {
        $driver->update($this->validated($request, $driver) + ['is_active' => $request->boolean('is_active')]);
        ActivityLogger::log('update', 'Deliveries', "Updated driver {$driver->label()}".($driver->is_active ? '' : ' (inactive)'));

        return back()->with('success', 'Driver saved.');
    }

    /** Only a driver who never had a delivery; the others are made inactive instead. */
    public function destroy(Driver $driver)
    {
        if ($driver->deliveries()->exists()) {
            return back()->with('error', "{$driver->name} has deliveries on record. Untick Active instead.");
        }
        $driver->delete();
        ActivityLogger::log('delete', 'Deliveries', "Removed driver {$driver->name}");

        return back()->with('success', 'Driver removed.');
    }

    private function validated(Request $request, ?Driver $editing): array
    {
        $v = $request->validate([
            'name' => ['required', 'string', 'max:120',
                Rule::unique('drivers', 'name')->where('business_id', $request->user()->business_id)->ignore($editing?->id)],
            'phone' => ['nullable', new NigerianPhone],
            'vehicle' => ['nullable', 'string', 'max:120'],
        ], ['name.unique' => 'A driver with that name is already on the list.']);

        return ['name' => trim($v['name']), 'phone' => NigerianPhone::normalize($v['phone'] ?? null), 'vehicle' => $v['vehicle'] ?? null];
    }
}
