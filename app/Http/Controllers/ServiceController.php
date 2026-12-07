<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Service;
use App\Services\ActivityLogger;
use App\Support\Money;
use App\Support\Quantity;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Services — /services (spec Section 9). Sellable in POS; never decrement stock. */
class ServiceController extends Controller
{
    public function index(Request $request)
    {
        $services = Service::with('category')
            ->search($request->input('q'))
            ->when($request->input('status') === 'active', fn ($q) => $q->where('status', 'active'))
            ->when($request->input('status') === 'inactive', fn ($q) => $q->where('status', 'inactive'))
            ->when($request->filled('category'), fn ($q) => $q->where('category_id', $request->integer('category')))
            ->orderBy('name')->get();

        return view('services.index', [
            'services' => $services,
            'categories' => $this->serviceCategories(),
        ]);
    }

    public function create()
    {
        return view('services.form', ['service' => new Service(['status' => 'active']), 'categories' => $this->serviceCategories()]);
    }

    public function store(Request $request)
    {
        $service = Service::create($this->validated($request));
        ActivityLogger::log('create', 'Services', "Added service {$service->name}");

        return redirect()->route('services.index')->with('success', "{$service->name} added.");
    }

    public function edit(Service $service)
    {
        return view('services.form', ['service' => $service, 'categories' => $this->serviceCategories()]);
    }

    public function update(Request $request, Service $service)
    {
        $old = (int) $service->price;
        $service->update($this->validated($request));
        ActivityLogger::log('update', 'Services', "Updated service {$service->name}");
        if ($old !== (int) $service->price) {
            ActivityLogger::log('price change', 'Services', "{$service->name}: price ".Money::format($old).' → '.Money::format($service->price));
        }

        return redirect()->route('services.index')->with('success', 'Service updated.');
    }

    public function destroy(Service $service)
    {
        $name = $service->name;
        $service->delete();
        ActivityLogger::log('delete', 'Services', "Deleted service {$name}");

        return redirect()->route('services.index')->with('success', 'Service removed.');
    }

    private function serviceCategories()
    {
        return Category::where('type', 'service')->orderBy('name')->get();
    }

    private function validated(Request $request): array
    {
        $v = $request->validate([
            'name' => ['required', 'string', 'max:191'],
            'description' => ['nullable', 'string'],
            'price' => ['nullable', Quantity::rule()],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')
                ->where('business_id', $request->user()->business_id)->where('type', 'service')],
            'status' => ['required', 'in:active,inactive'],
        ]);

        return [
            'name' => $v['name'],
            'description' => $v['description'] ?? null,
            'price' => Money::parse($request->input('price')),
            'category_id' => $v['category_id'] ?? null,
            'status' => $v['status'],
        ];
    }
}
