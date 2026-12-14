<?php

namespace App\Http\Controllers;

use App\Models\CustomerField;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Settings → Customer Custom Fields (spec Section 16). A field's type is fixed once created. */
class CustomerFieldController extends Controller
{
    public function store(Request $request)
    {
        $type = $request->validate(['type' => ['required', Rule::in(array_keys(CustomerField::TYPES))]])['type'];
        $field = CustomerField::create(['type' => $type] + $this->validated($request, $type, null));
        ActivityLogger::log('create', 'Settings', "Added customer field {$field->label}");

        return back()->with('success', "Field “{$field->label}” added.");
    }

    public function update(Request $request, CustomerField $field)
    {
        $field->update($this->validated($request, $field->type, $field));
        ActivityLogger::log('update', 'Settings', "Updated customer field {$field->label}");

        return back()->with('success', 'Field updated.');
    }

    public function destroy(CustomerField $field)
    {
        $label = $field->label;
        $field->delete();
        ActivityLogger::log('delete', 'Settings', "Removed customer field {$label}");

        return back()->with('success', 'Field removed.');
    }

    private function validated(Request $request, string $type, ?CustomerField $editing): array
    {
        $v = $request->validate([
            // Labels double as Excel column names, so they may not repeat a built-in column.
            'label' => ['required', 'string', 'max:80', 'not_regex:/^\s*(name|type|phone|email|address|group|status)\s*$/i',
                Rule::unique('customer_fields', 'label')->where('business_id', $request->user()->business_id)->ignore($editing?->id)],
            'options' => ['nullable', 'string', 'max:1000'],
        ], ['label.not_regex' => 'That name is already a standard customer detail.']);

        $options = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) ($v['options'] ?? ''))))));
        if ($type === 'dropdown' && ! $options) {
            throw ValidationException::withMessages(['options' => 'List the dropdown choices, separated by commas.']);
        }

        return [
            'label' => trim($v['label']),
            'options' => $type === 'dropdown' ? $options : null,
            'is_required' => $request->boolean('is_required'),
            'show_on_list' => $request->boolean('show_on_list'),
            'print_on_receipt' => $request->boolean('print_on_receipt'),
        ];
    }
}
