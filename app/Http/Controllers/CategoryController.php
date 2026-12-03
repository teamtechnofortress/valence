<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Categories — /categories/manage (spec Section 9). Type is Product or Service. */
class CategoryController extends Controller
{
    public function index(Request $request)
    {
        $categories = Category::withCount(['products', 'services'])
            ->when($request->filled('q'), fn ($q) => $q->where('name', 'like', '%'.$request->input('q').'%'))
            ->orderBy('name')->get();

        return view('categories.manage', ['categories' => $categories]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request, null);
        $category = Category::create($data);
        ActivityLogger::log('create', 'Categories', "Added category {$category->name}");

        return back()->with('success', "Category “{$category->name}” added.");
    }

    public function update(Request $request, Category $category)
    {
        $category->update($this->validated($request, $category));
        ActivityLogger::log('update', 'Categories', "Updated category {$category->name}");

        return back()->with('success', 'Category updated.');
    }

    public function destroy(Category $category)
    {
        if ($category->products()->exists() || $category->services()->exists()) {
            return back()->withErrors(['category' => 'Cannot delete a category that still has products or services.']);
        }
        $name = $category->name;
        $category->delete();
        ActivityLogger::log('delete', 'Categories', "Deleted category {$name}");

        return back()->with('success', 'Category removed.');
    }

    private function validated(Request $request, ?Category $editing): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:150', Rule::unique('categories', 'name')
                ->where('business_id', $request->user()->business_id)
                ->where('type', $request->input('type', 'product'))
                ->ignore($editing?->id)],
            'type' => ['required', 'in:product,service'],
        ]);
    }
}
