<?php

namespace App\Http\Controllers;

use App\Services\ActivityLogger;
use App\Services\InvoiceAccounts;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Invoices → Payment Accounts. Changing these changes where people send money, so it needs settings.edit. */
class InvoiceAccountController extends Controller
{
    public function __construct(private InvoiceAccounts $accounts) {}

    public function edit(Request $request)
    {
        return view('invoices.accounts', ['accounts' => $this->accounts->all($request->user()->business_id)]);
    }

    public function update(Request $request)
    {
        $request->validate([
            'accounts' => ['required', 'array'],
            'accounts.*.name' => ['nullable', 'string', 'max:100'],
            'accounts.*.number' => ['nullable', 'string', 'max:20'],
            'accounts.*.bank' => ['nullable', 'string', 'max:100'],
        ]);

        $before = $this->accounts->all($request->user()->business_id);
        $after = $errors = [];
        // The form sends the accounts in the order they are listed.
        foreach (array_keys($before) as $i => $label) {
            $row = array_map(fn ($v) => trim((string) $v), [
                'name' => $request->input("accounts.$i.name"),
                'number' => $request->input("accounts.$i.number"),
                'bank' => $request->input("accounts.$i.bank"),
            ]);
            $row['number'] = str_replace([' ', '-'], '', $row['number']);
            $given = count(array_filter($row, fn ($v) => $v !== ''));

            if ($given > 0 && $given < 3) {
                $errors["accounts.$i.number"] = "$label: fill in the name, account number and bank name, or leave all three empty.";
            } elseif ($given && ! preg_match('/^\d{10}$/', $row['number'])) {
                $errors["accounts.$i.number"] = "$label: the account number must be 10 digits.";
            }
            $after[$label] = $row;
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $this->accounts->save($request->user()->business_id, $after);
        $changed = array_keys(array_filter($after, fn ($row, $label) => $row != $before[$label], ARRAY_FILTER_USE_BOTH));
        if ($changed) {
            ActivityLogger::log('update', 'Invoices', 'Changed payment account details: '.implode(', ', $changed));
        }

        return back()->with('success', 'Payment accounts saved. Invoices show them from now.');
    }
}
