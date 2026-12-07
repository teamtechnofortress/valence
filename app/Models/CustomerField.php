<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use App\Rules\NigerianPhone;
use App\Support\Csv;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** An extra field the business wants on every customer record (spec Section 16). */
class CustomerField extends Model
{
    use BelongsToBusiness;

    public const TYPES = [
        'text' => 'Short text',
        'textarea' => 'Long text',
        'number' => 'Number',
        'date' => 'Date',
        'dropdown' => 'Dropdown',
        'yesno' => 'Yes / No',
        'phone' => 'Phone',
        'email' => 'Email',
    ];

    protected $guarded = [];

    protected $casts = [
        'options' => 'array', 'is_required' => 'boolean', 'show_on_list' => 'boolean', 'print_on_receipt' => 'boolean',
    ];

    public function rules(): array
    {
        return array_merge([$this->is_required ? 'required' : 'nullable'], match ($this->type) {
            'textarea' => ['string', 'max:2000'],
            'number' => ['numeric'],
            'date' => ['date_format:Y-m-d'],
            'dropdown' => [Rule::in($this->options ?? [])],
            'yesno' => [Rule::in(['Yes', 'No'])],
            'phone' => [new NigerianPhone],
            'email' => ['email', 'max:191'],
            default => ['string', 'max:255'],
        });
    }

    /** Make an imported cell look like what the form would have sent. */
    public function fromImport(?string $cell): ?string
    {
        $value = Csv::unsafe($cell);
        if ($value === '') {
            return null;
        }

        return match ($this->type) {
            'date' => Csv::date($value) ?? $value,
            'yesno' => ucfirst(mb_strtolower($value)),
            'dropdown' => collect($this->options)->first(fn ($o) => mb_strtolower($o) === mb_strtolower($value)) ?? $value,
            default => $value,
        };
    }

    public function clean(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        return $this->type === 'phone' ? NigerianPhone::normalize($value) : trim($value);
    }

    public function display(?string $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        return $this->type === 'date' ? fmt_date($value.' 12:00') : $value;
    }
}
