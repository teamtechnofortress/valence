<?php

namespace App\Http\Controllers;

use App\Models\Purchase;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The supplier's own invoice, kept with its purchase. The files are private (never under public/):
 * they open only for someone signed in who may view purchases. Only the owner removes one.
 */
class PurchaseFileController extends Controller
{
    public const MOST = 10;

    /** @return array<string, array> */
    public static function rules(): array
    {
        return [
            'invoice_files' => ['nullable', 'array', 'max:'.self::MOST],
            'invoice_files.*' => ['file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
        ];
    }

    public static function messages(): array
    {
        return [
            'invoice_files.*.mimes' => 'The invoice must be a photo (JPG, PNG, WebP) or a PDF.',
            'invoice_files.*.max' => 'Each invoice file must be smaller than 10 MB.',
            'invoice_files.*.uploaded' => 'The file did not upload. It is probably too big.',
            'invoice_files.max' => 'A purchase can hold at most '.self::MOST.' files.',
        ];
    }

    /** @param  array<int, \Illuminate\Http\UploadedFile>  $uploads */
    public static function attach(Request $request, Purchase $purchase, array $uploads): void
    {
        if (! $uploads) {
            return;
        }
        DB::transaction(function () use ($request, $purchase, $uploads) {
            $purchase = Purchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            $files = $purchase->files ?? [];
            if (count($files) + count($uploads) > self::MOST) {
                throw ValidationException::withMessages(['invoice_files' => self::messages()['invoice_files.max']]);
            }
            foreach ($uploads as $upload) {
                $id = Str::random(40).'.'.$upload->extension();
                $upload->storeAs(self::folder($purchase), $id, 'local');
                $files[] = ['id' => $id, 'name' => Str::limit($upload->getClientOriginalName(), 120, ''), 'by' => $request->user()->name, 'at' => now()->toIso8601String()];
            }
            $purchase->update(['files' => $files]);
            ActivityLogger::log('update', 'Purchases', "Added the supplier's invoice to {$purchase->number}", $request->user());
        });
    }

    public function store(Request $request, Purchase $purchase)
    {
        $request->validate(['invoice_files' => ['required', 'array']] + self::rules(),
            ['invoice_files.required' => 'Choose a photo or PDF first.'] + self::messages());
        self::attach($request, $purchase, $request->file('invoice_files'));

        return redirect()->route('purchases.show', $purchase)->with('success', "Supplier's invoice saved.");
    }

    public function show(Purchase $purchase, string $file)
    {
        $found = $this->find($purchase, $file);
        $path = self::folder($purchase).'/'.$found['id'];
        abort_unless(Storage::disk('local')->exists($path), 404);

        return response()->file(Storage::disk('local')->path($path), [
            'Content-Disposition' => 'inline; filename="'.$purchase->number.'-invoice.'.pathinfo($found['id'], PATHINFO_EXTENSION).'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function destroy(Request $request, Purchase $purchase, string $file)
    {
        abort_unless($request->user()->isOwner(), 403, 'Only the owner can remove an invoice file.');
        $found = $this->find($purchase, $file);
        $purchase->update(['files' => array_values(array_filter($purchase->files, fn ($f) => $f['id'] !== $found['id']))]);
        Storage::disk('local')->delete(self::folder($purchase).'/'.$found['id']);
        ActivityLogger::log('delete', 'Purchases', "Removed a supplier's invoice file from {$purchase->number}", $request->user());

        return redirect()->route('purchases.show', $purchase)->with('success', 'File removed.');
    }

    private function find(Purchase $purchase, string $id): array
    {
        return collect($purchase->files)->firstWhere('id', $id) ?? abort(404);
    }

    private static function folder(Purchase $purchase): string
    {
        return "purchase-invoices/{$purchase->business_id}/{$purchase->id}";
    }
}
